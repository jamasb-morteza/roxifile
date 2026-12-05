<?php

namespace Tests\Live;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Drivers\RoxiTelegramStorageDriver;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concurrency\PostgresHttpIsolation;
use Tests\TestCase;

class StorageCopyLiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_cross_account_copy_with_two_dedicated_live_sessions(): void
    {
        if (getenv('ROXI_TEST_STORAGE_COPY_LIVE') !== '1') {
            $this->markTestSkipped('Explicit private PostgreSQL live storage copy launcher required.');
        }
        PostgresHttpIsolation::verifyApplication(app());
        $home = getenv('ROXI_LIVE_QA_HOME');
        $hash = getenv('ROXI_QA_PROTECTED_USERNAME_HASH');
        $this->assertIsString($home);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
        $roots = [QaMtprotoSession::profileRoot($home, 'default'), QaMtprotoSession::profileRoot($home, 'dc2')];
        $configs = [];
        foreach ($roots as $root) {
            QaMtprotoSession::assertPrivateDirectory($root);
            $this->assertFileDoesNotExist($root.'/pending.json');
            $configs[] = json_decode(file_get_contents($root.'/config.json'), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->assertNotSame($configs[0]['account_id'], $configs[1]['account_id']);
        $this->assertSame([], array_intersect($configs[0]['chats'], $configs[1]['chats']));
        config(['telegram.storage.upload_retry_mode' => 'all', 'telegram.worker.max_attempts' => 1]);
        $runtimes = [];
        $sessions = [];
        $drivers = [];
        $connections = [];
        $owner = User::factory()->create();
        try {
            foreach ($roots as $index => $root) {
                $session = new QaMtprotoSession($root);
                $sessions[] = $session;
                $session->connect(false, $hash, fixtureBytes: strlen(QaMtprotoRuntime::WORKSPACE_BYTES));
                $chats = $session->destinations();
                $runtime = new QaMtprotoRuntime($session, $chats, $root.'/pending.json', realpath(Storage::disk('local')->path('telegram-download')));
                $runtimes[] = $runtime;
                $account = TelegramAccount::factory()->forUser($owner)->create();
                $connection = TelegramConnection::factory()->group()->create([
                    'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                    'chat_id' => $chats[$index === 0 ? 'sender' : 'recipient'], 'chat_type' => 'channel',
                    'encryption_mode' => 'none',
                ]);
                $connections[] = $connection;
                $drivers[$connection->id] = new RoxiTelegramStorageDriver($runtime);
            }
            $this->app->bind(StorageManager::class, fn () => new class($drivers) extends StorageManager
            {
                public function __construct(private array $drivers) {}

                public function for(TelegramConnection $connection): TelegramStorageDriver
                {
                    return $this->drivers[$connection->id] ?? throw new \RuntimeException('Unexpected QA destination');
                }
            });
            $headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($owner)['account']];
            $this->actingAs($owner);
            $name = QaMtprotoRuntime::WORKSPACE_NAME;
            $bytes = QaMtprotoRuntime::WORKSPACE_BYTES;
            $from = $this->postJson('/files/upload', ['connection_id' => $connections[0]->id, 'file' => UploadedFile::fake()->createWithContent($name, $bytes)], $headers)->assertAccepted();
            $source = File::findOrFail($from->json('file_id'));
            $this->assertSame('uploaded', $source->status->value, 'Live source upload failed.');
            $source->update(['checksum' => null]);
            $folder = Directory::factory()->forUser($owner)->create();
            $row = $this->postJson('/storage-copies', [
                'connection_id' => $connections[1]->id, 'directory_id' => $folder->id, 'request_id' => (string) Str::uuid(),
                'entries' => [['source_id' => $source->id, 'name' => $name]], 'accept_observed' => true,
            ], $headers)->assertAccepted()->json('copies.0');
            $this->assertSame('completed', $row['status'], 'Live cross-account copy did not complete.');
            $target = File::findOrFail($row['file_id']);
            $this->assertNotSame($source->telegram_account_id, $target->telegram_account_id);
            $this->assertNotSame($source->telegram_chat_id, $target->telegram_chat_id);
            $this->assertSame(hash('sha256', $bytes), $target->checksum);
            $verification = $this->postJson('/storage-copies/'.$row['id'].'/verify', [], $headers)->assertAccepted()->json('operation_id');
            $operation = FileOperation::findOrFail($verification);
            $this->assertSame('completed', $operation->status->value, 'Live destination readback failed.');
            $this->assertSame($bytes, Storage::disk('local')->get($operation->metadata['downloaded_path']));
            $this->assertNotSoftDeleted($source);
            $runtimes[0]->loseNextDeleteResponse = true;
            $this->postJson('/storage-copies/'.$row['id'].'/retire', [
                'verification_id' => $verification, 'confirmed' => true,
                'permanent' => true, 'permanent_confirmed' => true, 'accept_observed_retirement' => true,
            ], $headers)->assertNoContent();
            $purgeId = FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id'];
            $purge = FileOperation::findOrFail($purgeId);
            $this->assertSame('needs_review', $purge->status->value);
            $this->assertNotNull($purge->metadata['storage_retirement']['source_readback_at']);
            $this->assertSame(hash('sha256', $bytes), $runtimes[0]->downloadedDigest($source->telegram_chat_id));
            $this->assertSoftDeleted($source);
            $this->assertSame(2 * $source->size, (int) File::withTrashed()->where('user_id', $owner->id)->sum('size'));
            $this->postJson('/storage-copies/'.$row['id'].'/review', ['verification_id' => $verification], $headers)->assertNoContent();
            $this->assertSame('completed', $purge->fresh()->status->value);
            $this->assertSame('absent', $purge->fresh()->metadata['storage_retirement']['observation']);
            fwrite(STDOUT, "LIVE_STORAGE_REVIEW_PASS: independent source readback, real deletion, injected lost response and explicit remote absence.\n");
            $this->assertDatabaseMissing('files', ['id' => $source->id]);
            $this->assertNotSoftDeleted($target);
            $this->assertSame($target->size, (int) File::withTrashed()->where('user_id', $owner->id)->sum('size'));
            $this->assertSame(hash('sha256', $bytes), $runtimes[1]->downloadedDigest($target->telegram_chat_id));
            fwrite(STDOUT, "LIVE_STORAGE_RETIREMENT_PASS: dedicated source message deletion confirmed, retained destination and logical quota verified.\n");
            fwrite(STDOUT, "LIVE_STORAGE_COPY_PASS: two distinct dedicated Telegram identities, exact cross-account copy and destination readback.\n");
        } finally {
            $cleanupError = null;
            foreach (array_reverse($runtimes) as $runtime) {
                try {
                    $runtime->cleanup();
                } catch (\Throwable $error) {
                    $cleanupError ??= $error;
                }
            }
            foreach (array_reverse($sessions) as $session) {
                $session->restoreTransport();
            }
            if ($cleanupError !== null) {
                throw new \RuntimeException('Dedicated live QA cleanup requires review.', previous: $cleanupError);
            }
        }
    }

    /** Test-only client-side AES-GCM fixture. Production actions never receive these keys. */
    private function protectedFixture(User $owner, TelegramConnection $connection, string $plaintext, string $master, string $name): array
    {
        $salt = random_bytes(32);
        $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
        $label = "roxifile:vault:1:{$owner->id}:{$connection->id}";
        $key = hash_hkdf('sha256', $master, 32, $label.':contents:1', $salt);
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 12), $tag, $header.pack('N', 0));
        $this->assertIsString($cipher);
        $payload = ['connection_id' => $connection->id, 'encrypted' => true, 'file' => UploadedFile::fake()->createWithContent($name, $header.$cipher.$tag)];
        if ($connection->encryption_mode === 'contents_and_metadata') {
            $metaSalt = random_bytes(32);
            $iv = random_bytes(12);
            $metaLabel = $label.':metadata:1:'.$name;
            $metaKey = hash_hkdf('sha256', $master, 32, $metaLabel, $metaSalt);
            $meta = openssl_encrypt(json_encode(['name' => 'qa-private.txt', 'mime' => 'text/plain', 'description' => 'QA fixture', 'tags' => []], JSON_THROW_ON_ERROR), 'aes-256-gcm', $metaKey, OPENSSL_RAW_DATA, $iv, $metaTag, $metaLabel);
            $this->assertIsString($meta);
            $payload['protected_metadata'] = ['version' => 1, 'salt' => base64_encode($metaSalt), 'iv' => base64_encode($iv), 'ciphertext' => base64_encode($meta.$metaTag)];
        }

        return [$payload, $header.$cipher.$tag];
    }

    private function openFixture(User $owner, TelegramConnection $connection, string $bytes, string $master): string|false
    {
        $header = substr($bytes, 0, 64);
        $key = hash_hkdf('sha256', $master, 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", substr($header, 8, 32));

        return openssl_decrypt(substr($bytes, 64, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 12), substr($bytes, -16), $header.pack('N', 0));
    }

    public function test_live_encrypted_group_uses_persisted_receipts_and_exact_authenticated_readback(): void
    {
        if (getenv('ROXI_TEST_STORAGE_COPY_LIVE') !== '1') {
            $this->markTestSkipped('Explicit private PostgreSQL live storage copy launcher required.');
        }
        PostgresHttpIsolation::verifyApplication(app());
        $home = getenv('ROXI_LIVE_QA_HOME');
        $hash = getenv('ROXI_QA_PROTECTED_USERNAME_HASH');
        $this->assertIsString($home);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
        $roots = [QaMtprotoSession::profileRoot($home, 'default'), QaMtprotoSession::profileRoot($home, 'dc2')];
        $configs = [];
        foreach ($roots as $root) {
            QaMtprotoSession::assertPrivateDirectory($root);
            $this->assertFileDoesNotExist($root.'/pending.json');
            $configs[] = json_decode(file_get_contents($root.'/config.json'), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->assertNotSame($configs[0]['account_id'], $configs[1]['account_id']);
        $this->assertSame([], array_intersect($configs[0]['chats'], $configs[1]['chats']));
        config(['telegram.storage.upload_retry_mode' => 'all', 'telegram.worker.max_attempts' => 1]);
        $runtimes = [];
        $sessions = [];
        $drivers = [];
        $connections = [];
        $owner = User::factory()->create();
        $plain = QaMtprotoRuntime::WORKSPACE_BYTES;
        try {
            foreach ($roots as $index => $root) {
                $session = new QaMtprotoSession($root);
                $sessions[] = $session;
                $session->connect(false, $hash, fixtureBytes: strlen($plain) + 80);
                $chats = $session->destinations();
                $runtime = new QaMtprotoRuntime($session, $chats, $root.'/pending.json', realpath(Storage::disk('local')->path('telegram-download')));
                $runtimes[] = $runtime;
                $account = TelegramAccount::factory()->forUser($owner)->create();
                foreach (['sender' => 'contents', 'recipient' => 'contents_and_metadata'] as $chat => $mode) {
                    $connection = TelegramConnection::factory()->group()->create(['user_id' => $owner->id, 'telegram_account_id' => $account->id,
                        'chat_id' => $chats[$chat], 'chat_type' => 'channel', 'encryption_mode' => $mode]);
                    $connections[$index][$mode] = $connection;
                    $drivers[$connection->id] = new RoxiTelegramStorageDriver($runtime);
                }
            }
            $this->app->bind(StorageManager::class, fn () => new class($drivers) extends StorageManager
            {
                public function __construct(private array $drivers) {}

                public function for(TelegramConnection $connection): TelegramStorageDriver
                {
                    return $this->drivers[$connection->id] ?? throw new \RuntimeException('Unexpected QA destination');
                }
            });
            $headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($owner)['account']];
            $this->actingAs($owner);
            $entries = [];
            $keys = [];
            $modes = ['contents', 'contents_and_metadata'];
            foreach ($modes as $mode) {
                $keys[$mode] = random_bytes(32);
                [$payload, $bytes] = $this->protectedFixture($owner, $connections[0][$mode], $plain, $keys[$mode], (string) Str::uuid());
                $source = File::findOrFail($this->postJson('/files/upload', $payload, $headers)->assertAccepted()->json('file_id'));
                $this->assertSame('uploaded', $source->status->value);
                $entries[] = ['source_id' => $source->id, 'connection_id' => $connections[1][$mode]->id];
            }
            $batch = (string) Str::uuid();
            $path = '/encrypted-copy-plans/'.$batch;
            $this->postJson('/encrypted-copy-plans', ['batch' => $batch, 'entries' => $entries], $headers)->assertCreated();
            foreach ($modes as $index => $mode) {
                $sourceId = $entries[$index]['source_id'];
                $sourceRead = $this->postJson('/files/'.$sourceId.'/prepare-download', [], $headers)->assertAccepted()->json('operation_id');
                $sourceOp = FileOperation::findOrFail($sourceRead);
                $this->assertSame('completed', $sourceOp->status->value);
                $sourceBytes = Storage::disk('local')->get($sourceOp->metadata['downloaded_path']);
                $opened = $this->openFixture($owner, $connections[0][$mode], $sourceBytes, $keys[$mode]);
                $this->assertSame($plain, $opened);
                $destinationKey = random_bytes(32);
                $name = (string) Str::uuid();
                [$payload, $bytes] = $this->protectedFixture($owner, $connections[1][$mode], $opened, $destinationKey, $name);
                $payload['ciphertext_digest'] = hash('sha256', $bytes);
                $receipt = $this->postJson($path.'/'.$index.'/upload', $payload, $headers)->assertAccepted()->json();
                $this->getJson($path, $headers)->assertOk()->assertJsonPath('entries.'.$index.'.operation_id', $receipt['operation_id']);
                // Simulate reopening after losing the upload response.
                $target = File::findOrFail($receipt['file_id']);
                $this->assertSame('uploaded', $target->status->value);
                $this->assertNotSame(File::findOrFail($sourceId)->checksum, $target->checksum);
                $read = $this->postJson('/files/'.$target->id.'/prepare-download', [], $headers)->assertAccepted()->json('operation_id');
                $readOp = FileOperation::findOrFail($read);
                $this->assertSame('completed', $readOp->status->value);
                $downloaded = Storage::disk('local')->get($readOp->metadata['downloaded_path']);
                $this->assertSame($bytes, $downloaded);
                $this->assertSame($plain, $this->openFixture($owner, $connections[1][$mode], $downloaded, $destinationKey));
                $this->postJson($path.'/'.$index.'/verify', ['verification_id' => $read], $headers)->assertOk()->assertJsonPath('finished', $index === 1);
            }
            $this->assertDatabaseCount('files', 4);
            $this->getJson($path, $headers)->assertOk()->assertJsonPath('finished', true);
            fwrite(STDOUT, "LIVE_ENCRYPTED_PLAN_PASS: two protected modes, four exact QA messages, persisted receipts and authenticated AES-GCM readback.\n");
        } finally {
            $cleanupError = null;
            foreach (array_reverse($runtimes) as $runtime) {
                try {
                    $runtime->cleanup();
                } catch (\Throwable $error) {
                    $cleanupError ??= $error;
                }
            }
            foreach (array_reverse($sessions) as $session) {
                $session->restoreTransport();
            }
            if ($cleanupError !== null) {
                throw new \RuntimeException('Dedicated encrypted plan QA cleanup requires review.', previous: $cleanupError);
            }
        }
    }
}
