<?php

namespace Tests\Live;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Illuminate\Foundation\Application;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class EncryptedSharingIsolatedTest extends TestCase
{
    public function createApplication(): Application
    {
        $root = getenv('ROXI_SHARING_QA_ROOT');
        if (! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
            || realpath($root) !== $root || (fileperms($root) & 0777) !== 0700
            || getcwd() !== $root || getenv('APP_BASE_PATH') !== $root
            || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== ':memory:'
            || getenv('DB_URL') !== '' || is_file($root.'/.env') || ! is_file($root.'/.env.testing')) {
            throw new \RuntimeException('Run this test only using the isolated QA launcher.');
        }
        $app = parent::createApplication();
        if ($app->basePath() !== $root || $app->environmentPath() !== $root
            || $app->storagePath() !== $root.'/storage'
            || config('queue.default') !== 'sync' || config('cache.default') !== 'array'
            || config('session.driver') !== 'array' || ! in_array(config('broadcasting.default'), [null, 'null'], true)
            || config('telegram.app_id') || config('telegram.api_hash')
            || config('telegram.database.host') !== 'test-database-disabled'
            || config('telegram.worker.upload_bridge_url') !== 'http://127.0.0.1:1'
            || config('encrypted-sharing.test_candidate') !== false) {
            throw new \RuntimeException('QA environment is not isolated.');
        }

        return $app;
    }

    public static function fixtures(): array
    {
        return [
            'empty' => [0, false],
            'small' => [73, true],
            'multi-chunk-with-failure-retry-and-expiry' => [1048593, true],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_browser_and_laravel_share_and_reencrypt_a_synthetic_file_in_one_isolated_process(int $plaintextSize, bool $exerciseFaults): void
    {
        // The entire database lives in this process. Do not roll back irreversible
        // application migrations or open a persistent database for this harness.
        config(['encrypted-sharing.test_candidate' => true]);
        RequireEncryptedGrantCandidate::enforce();
        config(['encrypted-sharing.test_candidate' => false]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $state = getenv('ROXI_QA_SESSION_ROOT');
        $session = null;
        $chats = ['sender' => -1000000000101, 'recipient' => -1000000000102];
        $journal = storage_path('qa-pending.json');
        $interruptDownload = getenv('ROXI_QA_INTERRUPT_DOWNLOAD') === '1';
        if ($interruptDownload && (getenv('ROXI_QA_TRANSPORT') !== 'live' || $plaintextSize !== 1048593)) {
            throw new \RuntimeException('Interruption testing requires the live multi-chunk fixture.');
        }
        try {
            if (getenv('ROXI_QA_TRANSPORT') === 'live') {
                if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
                    throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
                }
                $session = new QaMtprotoSession($state);
                $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, interruptDownload: $interruptDownload);
                $chats = $session->destinations();
                $journal = $state.'/pending.json';
            }
            $runtime = new QaMtprotoRuntime($session ?? new QaSyntheticMtprotoClient, $chats, $journal, realpath(Storage::disk('local')->path('telegram-download')), $exerciseFaults);
            $this->app->instance(RoxiRuntime::class, $runtime);
            app(WorkerHealth::class)->register(true);
            app(WorkerHealth::class)->heartbeat(true, true);
            try {
                $this->runBrowserScenario($chats, $runtime, $session !== null, $plaintextSize, $exerciseFaults);
            } finally {
                $runtime->cleanup();
            }
            if ($interruptDownload) {
                $this->assertTrue($session->interruptionRecovered(), 'Real TCP interruption and recovery were not proven.');
            }
        } finally {
            $session?->restoreTransport();
        }
    }

    private function runBrowserScenario(array $chats, QaMtprotoRuntime $runtime, bool $live, int $plaintextSize, bool $exerciseFaults): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $users = compact('sender', 'recipient');
        $connections = [];
        $identities = [];
        $sessions = [];
        foreach ($users as $role => $user) {
            $connections[$role] = TelegramConnection::factory()->group()->create([
                'user_id' => $user->id, 'method' => 'invite', 'chat_username' => null,
                'chat_id' => $chats[$role], 'chat_type' => 'channel',
            ]);
            $identities[$role] = [...app(OfflineScope::class)->forUser($user), 'userId' => $user->id, 'connectionId' => $connections[$role]->id];
            $sessions[$role] = Str::random(40);
        }
        $this->authenticate($sender, $identities['sender']['account'], $sessions['sender']);
        $this->getJson('/encrypted-grants')->assertNotFound();
        config(['encrypted-sharing.test_candidate' => true, 'telegram.contents_encryption_enabled' => true]);
        RequireEncryptedGrantCandidate::enforce();
        $process = proc_open(['node', base_path('tests/Live/encrypted-sharing-browser.mjs')], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/qa-browser.log'), 'w'],
        ], $pipes, base_path(), [
            'PATH' => getenv('PATH'), 'HOME' => getenv('HOME'), 'TMPDIR' => getenv('TMPDIR'),
            'ROXI_SHARING_QA_ROOT' => base_path(), 'CHROME_BIN' => getenv('CHROME_BIN'),
        ]);
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 120);
        $finished = false;
        $expiryGrantId = null;
        $expiryChecked = false;
        $failedDownloadChecked = false;
        $replayChecked = false;
        try {
            $this->send($pipes[0], ['identities' => $identities, 'live' => $live, 'plaintextSize' => $plaintextSize, 'exerciseFaults' => $exerciseFaults]);
            for ($step = 0; $step < 200; $step++) {
                $line = fgets($pipes[1], 5 * 1024 * 1024);
                $this->assertNotFalse($line, 'Browser harness exited or timed out.');
                $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($message['type'] ?? null) === 'done') {
                    $this->assertSame(true, $message['passed'] ?? false, $message['error'] ?? 'Browser checks failed.');
                    $finished = true;
                    break;
                }
                $this->assertSame('request', $message['type'] ?? null);
                $role = $message['role'] ?? '';
                $this->assertArrayHasKey($role, $users);
                $this->assertSame($identities[$role]['account'], $message['scope'] ?? null);
                $method = $message['method'] ?? '';
                $path = $message['path'] ?? '';
                $this->assertContains($method, ['GET', 'POST', 'PUT', 'DELETE']);
                $this->assertMatchesRegularExpression('~^/(?:settings/sharing-devices/(?:challenge|confirm)|settings/trusted-recipients/(?:card|status)|telegram/connections/\d+/encryption|files/upload|files/\d+/(?:prepare-download|download)(?:\?operation_id=\d+)?|encrypted-grants(?:/source/\d+|/destinations|/library-copy|/received(?:\?page=\d+)?|/[a-f0-9-]{36}(?:/(?:challenge|access)/(?:prepare|status|key|download))?)?)$~D', $path);
                $this->authenticate($users[$role], $identities[$role]['account'], $sessions[$role]);
                // Advance only the isolated Laravel clock after a genuine
                // challenge was issued for the second, short-lived grant.
                $expireNow = $exerciseFaults && $expiryGrantId !== null
                    && $path === '/encrypted-grants/'.$expiryGrantId.'/access/key';
                if ($expireNow) {
                    $expires = DB::table('encrypted_file_grants')->where('id', $expiryGrantId)->value('expires_at');
                    $this->travelTo(Carbon::parse($expires)->addSecond());
                    // Password confirmation is not the reason for denial.
                    $this->authenticate($users[$role], $identities[$role]['account'], $sessions[$role]);
                    $this->assertDatabaseHas('encrypted_grant_challenges', ['id' => $message['body']['challenge_id']]);
                    $this->assertTrue(now()->lt(Carbon::parse(DB::table('encrypted_grant_challenges')->where('id', $message['body']['challenge_id'])->value('expires_at'))));
                }
                $body = $message['body'] ?? [];
                if (isset($body['file'])) {
                    $bytes = base64_decode($body['file']['bytes'], true);
                    $this->assertIsString($bytes);
                    $this->assertLessThanOrEqual(2 * 1024 * 1024, strlen($bytes));
                    $body['file'] = UploadedFile::fake()->createWithContent($body['file']['name'], $bytes);
                    $response = $this->post($path, $body, ['Accept' => 'application/json']);
                } else {
                    $response = $this->json($method, $path, $body);
                }
                if ($expireNow) {
                    $response->assertNotFound();
                    $this->assertDatabaseHas('encrypted_file_grants', ['id' => $expiryGrantId, 'download_count' => 0]);
                    $this->assertDatabaseHas('encrypted_grant_challenges', ['id' => $body['challenge_id']]);
                    $expiryChecked = true;
                    $this->travelBack();
                }
                if ($exerciseFaults && $path === '/encrypted-grants' && $method === 'POST' && $response->baseResponse->isSuccessful() && DB::table('encrypted_file_grants')->count() === 2) {
                    $expiryGrantId = $response->json('id');
                    $this->assertIsString($expiryGrantId);
                }
                if ($exerciseFaults && str_ends_with($path, '/access/prepare') && ! $failedDownloadChecked) {
                    $response->assertAccepted();
                    $failed = FileOperation::query()->where('operation', 'download')->latest('id')->firstOrFail();
                    $this->assertSame('failed', $failed->status->value);
                    $this->assertSame(0, $failed->reserved_temp_bytes);
                    $this->assertSame(1, $runtime->injectedFailures());
                    $this->assertEmpty(Storage::disk('local')->files('telegram-download'));
                    $this->assertSame(0, (int) DB::table('encrypted_file_grants')->value('download_count'));
                    $failedDownloadChecked = true;
                }
                if ($exerciseFaults && str_ends_with($path, '/access/download') && $response->getStatusCode() === 404) {
                    $this->assertDatabaseMissing('encrypted_grant_challenges', ['id' => $body['challenge_id']]);
                    $this->assertSame(0, (int) DB::table('encrypted_file_grants')->value('download_count'));
                    $replayChecked = true;
                }
                // The worker is synchronous in this isolated harness. A 202
                // acknowledgement alone does not establish a successful upload.
                if (in_array($path, ['/files/upload', '/encrypted-grants/library-copy'], true) && $response->getStatusCode() === 202) {
                    $operation = FileOperation::query()->findOrFail($response->json('operation_id'));
                    $this->assertSame('completed', $operation->status->value, 'QA upload did not complete: '.($operation->error ?? 'no worker error recorded'));
                    $this->assertSame('uploaded', $operation->file?->status->value);
                }
                $base = $response->baseResponse;
                $content = match (true) {
                    $base instanceof BinaryFileResponse => file_get_contents($base->getFile()->getPathname()),
                    $base instanceof StreamedResponse => $response->streamedContent(),
                    default => $base->getContent(),
                };
                $this->send($pipes[0], [
                    'status' => $response->getStatusCode(), 'contentType' => $response->headers->get('Content-Type', 'application/json'),
                    'body' => base64_encode((string) $content),
                ]);
            }
            $this->assertTrue($finished, 'Browser did not finish within the request budget.');
        } finally {
            $this->travelBack();
            fclose($pipes[0]);
            fclose($pipes[1]);
            for ($attempt = 0; $attempt < 50 && proc_get_status($process)['running']; $attempt++) {
                usleep(100_000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }

        $this->assertDatabaseCount('sharing_devices', 2);
        $this->assertDatabaseCount('sharing_contact_cards', 2);
        $this->assertDatabaseCount('files', 2);
        $this->assertDatabaseCount('encrypted_file_grants', $exerciseFaults ? 2 : 1);
        $this->assertDatabaseHas('encrypted_file_grants', ['download_count' => 1, 'signed_envelope' => '']);
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $source = File::where('user_id', $sender->id)->firstOrFail();
        $copy = File::where('user_id', $recipient->id)->firstOrFail();
        $this->assertSame('uploaded', $source->status->value);
        $this->assertSame('uploaded', $copy->status->value);
        $this->assertNotSame($source->checksum, $copy->checksum);
        $this->assertNotSame($source->encryption_header, $copy->encryption_header);
        $this->assertNotSame($source->original_name, $copy->original_name);
        foreach ([$source, $copy] as $file) {
            $this->assertSame('application/octet-stream', $file->mime_type);
            $this->assertNotNull($file->metadata['protected_metadata']);
            $this->assertSame($file->checksum, $runtime->downloadedDigest($file->telegram_chat_id));
            $this->assertStringNotContainsString('private-qa.txt', $file->original_name);
        }
        $this->assertSame(4, FileOperation::query()->where('status', 'completed')->count());
        $this->assertSame($exerciseFaults ? 5 : 4, FileOperation::query()->count());
        $this->assertSame($exerciseFaults ? 1 : 0, FileOperation::query()->where('status', 'failed')->count());
        $this->assertSame($exerciseFaults ? 1 : 0, $runtime->injectedFailures());
        if ($exerciseFaults) {
            $this->assertTrue($failedDownloadChecked);
            $this->assertTrue($replayChecked);
            $this->assertTrue($expiryChecked);
            $this->assertDatabaseHas('encrypted_file_grants', ['id' => $expiryGrantId, 'download_count' => 0, 'signed_envelope' => '']);
        }
        foreach ([$source, $copy] as $file) {
            $this->assertSame(64 + $plaintextSize + max(1, (int) ceil($plaintextSize / 1048576)) * 16, $file->size);
        }
        config(['encrypted-sharing.test_candidate' => false]);
        $this->getJson('/encrypted-grants')->assertNotFound();
    }

    private function authenticate(User $user, string $scope, string $sessionId): void
    {
        session()->setId($sessionId);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->withHeader('X-Roxifile-Sharing-Scope', $scope)
            ->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        session()->save();
    }

    private function send($pipe, array $message): void
    {
        $line = json_encode($message, JSON_THROW_ON_ERROR)."\n";
        $this->assertSame(strlen($line), fwrite($pipe, $line));
        fflush($pipe);
    }
}
