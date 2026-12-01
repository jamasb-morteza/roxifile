<?php

namespace Tests\Live;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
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
            'small-with-stream-reupload' => [73, true, true],
            'small-with-staged-retries' => [73, true, false, true],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_browser_and_laravel_share_and_reencrypt_a_synthetic_file_in_one_isolated_process(int $plaintextSize, bool $exerciseFaults, bool $syntheticReupload = false, bool $syntheticStagedRetry = false): void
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
        $interruptDirection = getenv('ROXI_QA_INTERRUPT_DIRECTION') ?: null;
        if (($syntheticReupload || $syntheticStagedRetry) && getenv('ROXI_QA_TRANSPORT') === 'live') {
            $this->markTestSkipped('Synthetic stream failure fixture is not a live transport case.');
        }
        $allowReupload = $syntheticReupload;
        // The real queue honors delayed jobs. This isolated sync harness
        // explicitly drives eligible deliveries, never bypassing their lease.
        if (getenv('ROXI_QA_TRANSPORT') === 'live') {
            config(['telegram.worker.max_attempts' => 3]);
        }
        if ($allowReupload) {
            config(['telegram.storage.upload_retry_mode' => 'stream']);
        }
        if ($interruptDirection !== null && (getenv('ROXI_QA_TRANSPORT') !== 'live' || $plaintextSize !== 1048593)) {
            throw new \RuntimeException('Interruption testing requires the live multi-chunk fixture.');
        }
        try {
            if (getenv('ROXI_QA_TRANSPORT') === 'live') {
                if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
                    throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
                }
                $session = new QaMtprotoSession($state);
                $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, interruptDirection: $interruptDirection);
                $chats = $session->destinations();
                $journal = $state.'/pending.json';
            }
            $runtime = new QaMtprotoRuntime($session ?? new QaSyntheticMtprotoClient($syntheticReupload || $syntheticStagedRetry, $syntheticStagedRetry), $chats, $journal, realpath(Storage::disk('local')->path('telegram-download')), $exerciseFaults);
            $this->app->instance(RoxiRuntime::class, $runtime);
            app(WorkerHealth::class)->register(true);
            app(WorkerHealth::class)->heartbeat(true, true);
            try {
                $this->runBrowserScenario($chats, $runtime, $session, $plaintextSize, $exerciseFaults, $allowReupload, $syntheticReupload, $syntheticStagedRetry);
            } finally {
                $runtime->cleanup();
            }
            if ($interruptDirection !== null) {
                $this->assertTrue($session->interruptionRecovered(), 'Real TCP interruption and recovery were not proven.');
            }
        } finally {
            $session?->restoreTransport();
        }
    }

    private function runBrowserScenario(array $chats, QaMtprotoRuntime $runtime, ?QaMtprotoSession $session, int $plaintextSize, bool $exerciseFaults, bool $allowReupload, bool $syntheticReupload, bool $syntheticStagedRetry): void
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
        $failedUploadId = null;
        $failedFileId = null;
        $failedChecksum = null;
        $retryDenied = false;
        try {
            $this->send($pipes[0], ['identities' => $identities, 'live' => $session !== null, 'plaintextSize' => $plaintextSize, 'exerciseFaults' => $exerciseFaults, 'allowReupload' => $allowReupload]);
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
                $this->assertMatchesRegularExpression('~^/(?:file-operations/\d+/retry|settings/sharing-devices/(?:challenge|confirm)|settings/trusted-recipients/(?:card|status)|telegram/connections/\d+/encryption|files/upload|files/\d+/(?:prepare-download|download)(?:\?operation_id=\d+)?|encrypted-grants(?:/source/\d+|/destinations|/library-copy|/received(?:\?page=\d+)?|/[a-f0-9-]{36}(?:/(?:challenge|access)/(?:prepare|status|key|download))?)?)$~D', $path);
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
                if (preg_match('~^/file-operations/(\d+)/retry$~D', $path, $retryMatch)) {
                    $this->assertTrue($allowReupload);
                    $this->assertSame('sender', $role);
                    $this->assertSame('POST', $method);
                    $this->assertSame($failedUploadId, (int) $retryMatch[1]);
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
                if ($response->getStatusCode() === 202 && ($session !== null || $syntheticStagedRetry)) {
                    $retryOperation = null;
                    if (in_array($path, ['/files/upload', '/encrypted-grants/library-copy'], true) || str_ends_with($path, '/prepare-download')) {
                        $retryOperation = FileOperation::query()->findOrFail($response->json('operation_id'));
                    } elseif (str_ends_with($path, '/access/prepare')) {
                        $grantId = explode('/', $path)[2];
                        $sourceId = DB::table('encrypted_file_grants')->where('id', $grantId)->value('file_id');
                        $retryOperation = FileOperation::query()->where('file_id', $sourceId)->where('operation', 'download')->latest('id')->firstOrFail();
                    }
                    if ($retryOperation !== null) {
                        $this->driveEligibleRetries($retryOperation);
                    }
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
                // Retry a stream only after a proven pre-send failure. The
                // upload bridge does not retain a source for operation retry.
                if (preg_match('~^/file-operations/(\d+)/retry$~D', $path, $retryMatch)) {
                    $this->assertTrue($allowReupload);
                    $this->assertSame('sender', $role);
                    $this->assertSame($failedUploadId, (int) $retryMatch[1]);
                    $response->assertUnprocessable();
                    $retryDenied = true;
                }
                if (in_array($path, ['/files/upload', '/encrypted-grants/library-copy'], true) && $response->getStatusCode() === 202) {
                    $operation = FileOperation::query()->findOrFail($response->json('operation_id'));
                    if ($allowReupload && $path === '/files/upload' && $failedUploadId === null && $operation->status->value === 'failed') {
                        $this->assertTrue($syntheticReupload || $session?->interruptionObserved(), 'No deliberate live cut observed; refusing retry of unrelated network failure.');
                        $this->assertSame('worker_bridge', $operation->metadata['upload_source']);
                        $this->assertEmpty($operation->metadata['send_started_at'] ?? null);
                        $this->assertEmpty($operation->metadata['upload_result'] ?? null);
                        $this->assertEmpty($operation->metadata['temp_path'] ?? null);
                        $this->assertSame(0, $operation->reserved_temp_bytes);
                        $this->assertSame('failed', $operation->file?->status->value);
                        $this->assertNull($operation->file?->telegram_message_id);
                        $this->assertDatabaseCount('files', 1);
                        $failedUploadId = $operation->id;
                        $failedFileId = $operation->file_id;
                        $failedChecksum = $operation->file->checksum;
                    } else {
                        $this->assertSame('completed', $operation->status->value, 'QA upload did not complete: '.($operation->error ?? 'no worker error recorded'));
                        $this->assertSame('uploaded', $operation->file?->status->value);
                        if ($path === '/files/upload' && $failedUploadId !== null) {
                            $this->assertTrue($retryDenied);
                            $this->assertNotSame($failedUploadId, $operation->id);
                            $this->assertNotSame($failedFileId, $operation->file_id);
                            $this->assertSame($failedChecksum, $operation->file->checksum);
                            $this->assertDatabaseCount('files', 2);
                            $this->assertSame(1, File::query()->where('status', 'uploaded')->count());
                        }
                    }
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
        $reuploaded = $failedUploadId !== null;
        $this->assertDatabaseCount('files', $reuploaded ? 3 : 2);
        $this->assertDatabaseCount('encrypted_file_grants', $exerciseFaults ? 2 : 1);
        $this->assertDatabaseHas('encrypted_file_grants', ['download_count' => 1, 'signed_envelope' => '']);
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $source = File::where('user_id', $sender->id)->where('status', 'uploaded')->sole();
        if ($reuploaded) {
            $this->assertTrue($retryDenied);
            $this->assertDatabaseHas('files', ['id' => $failedFileId, 'status' => 'failed', 'telegram_message_id' => null]);
            $this->assertDatabaseHas('file_operations', ['id' => $failedUploadId, 'status' => 'failed', 'reserved_temp_bytes' => 0]);
        }
        if ($syntheticReupload) {
            $this->assertTrue($reuploaded);
        }
        if ($syntheticStagedRetry) {
            $this->assertDatabaseHas('file_operations', ['file_id' => $source->id, 'operation' => 'upload', 'status' => 'completed', 'attempts' => 2, 'reserved_temp_bytes' => 0]);
            $this->assertDatabaseHas('file_operations', ['file_id' => $source->id, 'operation' => 'download', 'status' => 'failed', 'attempts' => 2, 'reserved_temp_bytes' => 0]);
            $this->assertEmpty(Storage::disk('local')->files('telegram-upload'));
        }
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
        $this->assertSame(($exerciseFaults ? 5 : 4) + (int) $reuploaded, FileOperation::query()->count());
        $this->assertSame(($exerciseFaults ? 1 : 0) + (int) $reuploaded, FileOperation::query()->where('status', 'failed')->count());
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

    /** Deliver only the same operation at its real scheduled retry time. */
    private function driveEligibleRetries(FileOperation $operation): void
    {
        $limit = (int) config('telegram.worker.max_attempts');
        for ($delivery = 1; $delivery < $limit && $operation->status->value === 'retrying'; $delivery++) {
            $this->assertNotNull($operation->available_at);
            $this->assertNull($operation->lease_token);
            $this->assertEmpty($operation->metadata['send_started_at'] ?? null);
            $this->assertEmpty($operation->metadata['upload_result'] ?? null);
            $attempts = $operation->attempts;
            $randomId = $operation->metadata['random_id'] ?? null;
            $file = $operation->file;
            $this->assertNotNull($file);
            $this->assertSame($file->size, $operation->reserved_temp_bytes);
            if ($operation->operation->value === 'upload') {
                $this->assertSame('staged', $operation->metadata['upload_source']);
                $this->assertNull($file->telegram_message_id);
                $path = $operation->metadata['temp_path'];
                $this->assertSame($file->checksum, hash_file('sha256', Storage::disk('local')->path($path)));
            } else {
                $this->assertSame('download', $operation->operation->value);
                $this->assertEmpty($operation->metadata['downloaded_path'] ?? null);
                $this->assertSame(0, (int) DB::table('encrypted_file_grants')->where('file_id', $file->id)->sum('download_count'));
            }
            $seconds = max(0, $operation->available_at->getTimestamp() - time());
            $this->assertLessThanOrEqual(60, $seconds, 'QA will not shorten a Telegram wait.');
            fwrite(STDERR, "QA operation {$operation->operation->value} retry ".($attempts + 1)." after {$seconds}s.\n");
            \Amp\delay($seconds + 0.1);
            (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
            $operation->refresh();
            $this->assertSame($attempts + 1, $operation->attempts);
            $this->assertSame($file->id, $operation->file_id);
            $this->assertSame($randomId, $operation->metadata['random_id'] ?? null);
        }
        $this->assertNotSame('retrying', $operation->status->value, 'QA retry budget exhausted without a terminal result.');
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
