<?php

namespace Tests\Live;

use App\Domains\Files\Actions\ForwardResumableUploadPart;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Drivers\PersonalTelegramStorageDriver;
use App\Domains\Telegram\Drivers\RoxiTelegramStorageDriver;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Services\TelegramMetadataProjection;
use App\Domains\Telegram\StorageManager;
use danog\MadelineProto\API;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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
            $runtimes[0]->loseNextRetirementProbeResponse = true;
            $this->postJson('/storage-copies/'.$row['id'].'/review', ['verification_id' => $verification, 'retry_inconclusive' => true], $headers)->assertNoContent();
            $this->assertSame('retrying', $purge->fresh()->status->value);
            $this->assertSame(1, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
            $this->assertSame(2 * $source->size, (int) File::withTrashed()->where('user_id', $owner->id)->sum('size'));
            $this->assertSame(1, $runtimes[0]->deleteCalls);
            $this->assertSame(1, $runtimes[0]->retirementProbes);
            $this->travel(121)->seconds();
            $this->artisan('telegram:recover-operations')->assertSuccessful();
            $this->assertSame('completed', $purge->fresh()->status->value);
            $this->assertSame(2, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
            $this->assertSame(1, $runtimes[0]->deleteCalls);
            $this->assertSame(2, $runtimes[0]->retirementProbes);
            fwrite(STDOUT, "LIVE_STORAGE_SCHEDULED_REVIEW_PASS: real delete once, lost reply and first probe reply injected, scheduler recovered exact remote absence.\n");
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
        $encrypted = $header;
        foreach (str_split($plaintext, 1048576) as $index => $chunk) {
            $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), $tag, $header.pack('N', $index));
            $this->assertIsString($cipher);
            $encrypted .= $cipher.$tag;
        }
        $payload = ['connection_id' => $connection->id, 'encrypted' => true, 'file' => UploadedFile::fake()->createWithContent($name, $encrypted)];
        if ($connection->encryption_mode === 'contents_and_metadata') {
            $metaSalt = random_bytes(32);
            $iv = random_bytes(12);
            $metaLabel = $label.':metadata:1:'.$name;
            $metaKey = hash_hkdf('sha256', $master, 32, $metaLabel, $metaSalt);
            $meta = openssl_encrypt(json_encode(['name' => 'qa-private.txt', 'mime' => 'text/plain', 'description' => 'QA fixture', 'tags' => []], JSON_THROW_ON_ERROR), 'aes-256-gcm', $metaKey, OPENSSL_RAW_DATA, $iv, $metaTag, $metaLabel);
            $this->assertIsString($meta);
            $payload['protected_metadata'] = ['version' => 1, 'salt' => base64_encode($metaSalt), 'iv' => base64_encode($iv), 'ciphertext' => base64_encode($meta.$metaTag)];
        }

        return [$payload, $encrypted];
    }

    private function openFixture(User $owner, TelegramConnection $connection, string $bytes, string $master): string|false
    {
        $header = substr($bytes, 0, 64);
        $key = hash_hkdf('sha256', $master, 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", substr($header, 8, 32));

        $size = unpack('J', substr($header, 40, 8))[1];
        $plain = '';
        $offset = 64;
        for ($index = 0; strlen($plain) < $size; $index++) {
            $length = min(1048576, $size - strlen($plain));
            $chunk = openssl_decrypt(substr($bytes, $offset, $length), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), substr($bytes, $offset + $length, 16), $header.pack('N', $index));
            if ($chunk === false) {
                return false;
            }
            $plain .= $chunk;
            $offset += $length + 16;
        }

        return $offset === strlen($bytes) ? $plain : false;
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

    #[TestWith(['contents_and_metadata'], 'protected-metadata')]
    #[TestWith(['contents'], 'contents-only')]
    public function test_live_native_tus_encrypted_migration_resumes_and_publishes_one_exact_message(string $mode): void
    {
        if (getenv('ROXI_TEST_STORAGE_COPY_LIVE') !== '1' || getenv('ROXI_TEST_NATIVE_MIGRATION_LIVE') !== '1') {
            $this->markTestSkipped('Explicit private PostgreSQL native migration launcher required.');
        }
        PostgresHttpIsolation::verifyApplication(app());
        $home = getenv('ROXI_LIVE_QA_HOME');
        $hash = getenv('ROXI_QA_PROTECTED_USERNAME_HASH');
        $this->assertIsString($home);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
        $fromRoot = QaMtprotoSession::profileRoot($home, 'default');
        $toRoot = QaMtprotoSession::profileRoot($home, 'dc2');
        foreach ([$fromRoot, $toRoot] as $root) {
            QaMtprotoSession::assertPrivateDirectory($root);
            $this->assertFileDoesNotExist($root.'/pending.json');
        }
        $fromConfig = json_decode(file_get_contents($fromRoot.'/config.json'), true, flags: JSON_THROW_ON_ERROR);
        $toConfig = json_decode(file_get_contents($toRoot.'/config.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($fromConfig['account_id'], $toConfig['account_id']);
        $this->assertSame([], array_intersect($fromConfig['chats'], $toConfig['chats']));
        config(['telegram.storage.upload_retry_mode' => 'all', 'telegram.worker.max_attempts' => 1,
            'resumable-upload.enabled' => true, 'resumable-upload.allow_encrypted' => true, 'resumable-upload.forward_enabled' => true,
            'resumable-upload.publication_enabled' => true, 'resumable-upload.parallel_parts' => 1, 'resumable-upload.part_timeout_seconds' => 90,
            'resumable-upload.personal_proxy_handoff_enabled' => false, 'telegram.transfer_media_dc_mode' => 'auto']);
        $sourceSession = new QaMtprotoSession($fromRoot);
        $targetSession = new QaMtprotoSession($toRoot);
        $runtime = null;
        $journal = new QaLivePublicationJournal($toRoot);
        $uploadId = null;
        try {
            $sourceSession->connect(false, $hash, fixtureBytes: 1048689);
            $chats = $sourceSession->destinations();
            $runtime = new QaMtprotoRuntime($sourceSession, $chats, $fromRoot.'/pending.json', realpath(Storage::disk('local')->path('telegram-download')));
            $targetSession->connect(false, $hash, fixtureBytes: 1048689);
            $targetApi = $targetSession->personalApi();
            $owner = User::factory()->create();
            $fromAccount = TelegramAccount::factory()->forUser($owner)->create();
            $toAccount = TelegramAccount::factory()->forUser($owner)->create(['status' => 'connected']);
            $sourceConnection = TelegramConnection::factory()->group()->create(['user_id' => $owner->id, 'telegram_account_id' => $fromAccount->id,
                'chat_id' => $chats['sender'], 'chat_type' => 'channel', 'encryption_mode' => $mode]);
            $destination = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'telegram_account_id' => $toAccount->id,
                'method' => 'personal', 'chat_id' => $toConfig['account_id'], 'encryption_mode' => $mode]);
            $targetDriver = new class(app(PersonalTelegramRuntimeManager::class), app(TelegramMetadataProjection::class), $targetSession, $journal, $destination->id) extends PersonalTelegramStorageDriver
            {
                public function __construct(PersonalTelegramRuntimeManager $manager, TelegramMetadataProjection $projection, private QaMtprotoSession $qa, private QaLivePublicationJournal $journal, private int $destinationId)
                {
                    parent::__construct($manager, $projection);
                }

                public function download(File $file, string $destinationPath): void
                {
                    $row = ResumableUpload::query()->where('publication_file_id', $file->id)->sole();
                    if ($file->telegram_connection_id !== $this->destinationId || $row->publication_message_id !== $file->telegram_message_id
                        || realpath(dirname($destinationPath)) !== realpath(Storage::disk('local')->path('telegram-download')) || file_exists($destinationPath) || is_link($destinationPath)) {
                        throw new \RuntimeException('Unexpected QA native readback.');
                    }
                    $this->journal->verifyReadback($this->qa, $row, $destinationPath);
                }
            };
            $drivers = [$sourceConnection->id => new RoxiTelegramStorageDriver($runtime), $destination->id => $targetDriver];
            $this->app->bind(StorageManager::class, fn () => new class($drivers) extends StorageManager
            {
                public function __construct(private array $drivers) {}

                public function for(TelegramConnection $connection): TelegramStorageDriver
                {
                    return $this->drivers[$connection->id] ?? throw new \RuntimeException('Unexpected QA destination');
                }
            });
            // Dedicated, single-process QA adapter: production IPC RPC implementation,
            // no mocked acknowledgements and no production session-manager ownership claim.
            $transport = new class(app(RoxiRuntime::class), app(PersonalTelegramRuntimeManager::class), $targetApi, $destination->id, $toConfig['account_id'], $journal) extends MadelineProtoPartTransport
            {
                public int $sends = 0;

                public function __construct(RoxiRuntime $runtime, PersonalTelegramRuntimeManager $manager, private API $api, private int $destinationId, private int $self, private QaLivePublicationJournal $journal)
                {
                    parent::__construct($runtime, $manager);
                }

                private function assertDestination(TelegramConnection $connection): void
                {
                    if ($connection->id !== $this->destinationId || $connection->chat_id !== $this->self || $connection->method->value !== 'personal') {
                        throw new \RuntimeException('Unexpected native QA route.');
                    }
                }

                public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
                {
                    $this->assertDestination($connection);

                    return $this->sendViaApi($this->api, $prepare, $deadline, $this->self, connection: $connection);
                }

                public function publication(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
                {
                    $this->assertDestination($connection);

                    return $this->sendViaApi($this->api, function ($self, $dc, $route, $rpc) use ($operation) {
                        return $operation($self, $dc, $route, function ($method, $args, $target) use ($rpc) {
                            if (in_array($method, ['messages.uploadMedia', 'messages.sendMedia', 'messages.search', 'messages.getHistory'], true)
                                && ($args['peer']['_'] ?? null) !== 'inputPeerSelf') {
                                throw new \RuntimeException('Unexpected QA peer.');
                            }
                            if ($method === 'messages.sendMedia') {
                                if ($this->sends !== 0) {
                                    throw new \RuntimeException('Duplicate native QA send.');
                                }
                                $this->journal->prepare(ResumableUpload::query()->sole(), $args);
                                $this->sends++;
                            }
                            $response = $rpc($method, $args, $target);
                            if ($method === 'messages.sendMedia') {
                                $this->journal->capture(ResumableUpload::query()->sole(), $response);
                            }

                            return $response;
                        });
                    }, $deadline, $this->self, publication: true, connection: $connection);
                }
            };
            $this->app->instance(MadelineProtoPartTransport::class, $transport);
            $headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($owner)['account']];
            $this->actingAs($owner);
            $plain = str_repeat('Q', 1048576).random_bytes(17);
            $sourceKey = random_bytes(32);
            [$payload, $sourceBytes] = $this->protectedFixture($owner, $sourceConnection, $plain, $sourceKey, (string) Str::uuid());
            $source = File::findOrFail($this->postJson('/files/upload', $payload, $headers)->assertAccepted()->json('file_id'));
            $this->assertSame('uploaded', $source->status->value);
            if ($mode === 'contents') {
                $source->update(['description' => 'Dedicated QA ordinary metadata']);
            }
            fwrite(STDOUT, "LIVE_NATIVE_MIGRATION_SOURCE_UPLOADED\n");
            $legacy = getenv('ROXI_TEST_NATIVE_LEGACY_MIGRATION_LIVE') === '1';
            $batch = (string) Str::uuid();
            $plan = '/encrypted-copy-plans/'.$batch;
            if ($legacy) {
                // Simulate legacy database state only; the journaled remote fixture
                // remains exact and independently authenticated by the QA client.
                $source->update(['checksum' => $mode === 'contents' ? 'legacy-invalid' : null]);
            }
            $candidate = $this->postJson('/encrypted-copy-plans', ['batch' => $batch, 'accept_observed' => $legacy,
                'entries' => [['source_id' => $source->id, 'connection_id' => $destination->id]]], $headers)->assertCreated()->json('entries.0.tus_candidate');
            if ($legacy) {
                $sourceRead = FileOperation::findOrFail($this->postJson($plan.'/0/observe', [], $headers)->assertAccepted()->json('operation_id'));
                $this->getJson('/files/'.$source->id.'/download?operation_id='.$sourceRead->id, $headers)->assertConflict();
                $response = $this->get($plan.'/0/observed-bytes?operation_id='.$sourceRead->id, $headers)->assertOk()
                    ->assertHeader('X-Roxi-Observed-Sha256', hash('sha256', $sourceBytes));
                $this->assertSame($sourceBytes, file_get_contents($response->baseResponse->getFile()->getPathname()));
                $this->getJson($plan, $headers)->assertJsonPath('entries.0.observed_source_digest', hash('sha256', $sourceBytes));
                fwrite(STDOUT, "LIVE_LEGACY_OBSERVATION_PINNED [$mode]\n");
            } else {
                $sourceRead = FileOperation::findOrFail($this->postJson('/files/'.$source->id.'/prepare-download', [], $headers)->assertAccepted()->json('operation_id'));
            }
            $this->assertSame('completed', $sourceRead->status->value);
            $downloaded = Storage::disk('local')->get($sourceRead->metadata['downloaded_path']);
            $this->assertSame($sourceBytes, $downloaded);
            $opened = $this->openFixture($owner, $sourceConnection, $downloaded, $sourceKey);
            $this->assertSame($plain, $opened);
            $destinationKey = random_bytes(32);
            $name = 'opaque-'.str_repeat('a', 32);
            [$payload, $bytes] = $this->protectedFixture($owner, $destination, $opened, $destinationKey, $name);
            $this->assertSame(1048689, strlen($bytes));
            $registration = ['length' => strlen($bytes), 'connection_id' => $destination->id, 'filename' => $name,
                'encryption_header' => base64_encode(substr($bytes, 0, 64)), 'expected_sha256' => hash('sha256', $bytes), 'protected_metadata' => $payload['protected_metadata'] ?? null, 'plaintext_mime' => $mode === 'contents' ? 'application/octet-stream' : null];
            $tusHeaders = [...$headers, 'Tus-Resumable' => '1.0.0'];
            $uploadId = $this->postJson($plan.'/0/tus', $registration, $tusHeaders)->assertCreated()->json('entries.0.tus_id');
            $this->assertSame($candidate, $uploadId);
            $url = '/files/tus/'.$uploadId;
            $patch = function (int $offset, string $chunk) use ($url) {
                return $this->call('PATCH', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => (string) $offset,
                    'HTTP_UPLOAD_CHECKSUM' => 'sha256 '.base64_encode(hash('sha256', $chunk, true)),
                    'CONTENT_TYPE' => 'application/offset+octet-stream', 'CONTENT_LENGTH' => (string) strlen($chunk)], $chunk);
            };
            $part = PipelinedUploadSpool::PART_BYTES;
            $patch(0, substr($bytes, 0, $part))->assertNoContent()->assertHeader('Upload-Offset', (string) $part);
            $worker = app(ForwardResumableUploadPart::class);
            $claim = $worker->claim();
            $this->assertNotNull($claim);
            $worker->forward($claim);
            $this->assertSame($part, ResumableUpload::findOrFail($uploadId)->telegram_acked_bytes, 'First native ACK missing.');
            fwrite(STDOUT, "LIVE_NATIVE_MIGRATION_FIRST_ACK: $part bytes\n");
            // Discard the first client receipt and start a fresh request with HEAD.
            $this->postJson($plan.'/0/tus', $registration, $tusHeaders)->assertCreated()->assertJsonPath('entries.0.tus_offset', $part);
            $this->call('HEAD', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0'])->assertNoContent()->assertHeader('Upload-Offset', (string) $part)->assertHeader('Roxi-Telegram-Offset', (string) $part);
            $patch(0, substr($bytes, 0, $part))->assertConflict();
            $patch($part, substr($bytes, $part))->assertNoContent()->assertHeader('Upload-Offset', (string) strlen($bytes));
            for ($i = 0; $i < 4; $i++) {
                $claim = $worker->claim();
                $this->assertNotNull($claim);
                $worker->forward($claim);
                if (ResumableUpload::findOrFail($uploadId)->telegram_state === 'published') {
                    break;
                }
            }
            $row = ResumableUpload::findOrFail($uploadId);
            $this->assertSame('published', $row->telegram_state, 'Native publication did not confirm.');
            $this->assertSame(1, $transport->sends);
            $this->assertSame(strlen($bytes), $row->telegram_acked_bytes);
            $this->assertDatabaseCount('files', 2);
            $target = File::findOrFail($row->publication_file_id);
            $receipt = $this->getJson($plan, $headers)->assertOk()->json('entries.0');
            $this->assertSame($target->id, $receipt['file_id']);
            $this->assertSame(hash('sha256', $bytes), $target->checksum);
            $this->assertNotSame($source->checksum, $target->checksum);
            fwrite(STDOUT, "LIVE_NATIVE_MIGRATION_PUBLISHED: one sendMedia and durable receipt\n");
            $read = FileOperation::findOrFail($this->postJson('/files/'.$target->id.'/prepare-download', [], $headers)->assertAccepted()->json('operation_id'));
            $this->assertSame('completed', $read->status->value, 'Native readback failed.');
            $downloaded = Storage::disk('local')->get($read->metadata['downloaded_path']);
            $this->assertSame($bytes, $downloaded);
            $this->assertSame($plain, $this->openFixture($owner, $destination, $downloaded, $destinationKey));
            $this->assertFalse($this->openFixture($owner, $destination, $downloaded, $sourceKey));
            if ($mode === 'contents_and_metadata') {
                $metadata = $target->metadata['protected_metadata'];
                $label = "roxifile:vault:1:{$owner->id}:{$destination->id}:metadata:1:$name";
                $key = hash_hkdf('sha256', $destinationKey, 32, $label, base64_decode($metadata['salt']));
                $cipher = base64_decode($metadata['ciphertext']);
                $decoded = openssl_decrypt(substr($cipher, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($metadata['iv']), substr($cipher, -16), $label);
                $this->assertSame('qa-private.txt', json_decode($decoded, true, flags: JSON_THROW_ON_ERROR)['name']);
            } else {
                $this->assertSame('Dedicated QA ordinary metadata', $target->description);
                $this->assertSame('application/octet-stream', $target->metadata['plaintext_mime']);
                $this->assertArrayNotHasKey('protected_metadata', $target->metadata);
            }
            $this->postJson($plan.'/0/verify', ['verification_id' => $read->id], $headers)->assertOk()->assertJsonPath('finished', true);
            // Verify and delete only the exact journaled synthetic QA destination.
            $journal->verifyAndDelete($targetSession, $row, Storage::disk('local')->path('telegram-download/native-qa-cleanup'));
            $this->call('DELETE', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0'])->assertNoContent();
            $this->assertDatabaseCount('resumable_uploads', 0);
            $this->getJson($plan, $headers)->assertOk()->assertJsonPath('entries.0.operation_id', $receipt['operation_id'])->assertJsonPath('finished', true);
            if ($legacy) {
                $this->assertSame($mode === 'contents' ? 'legacy-invalid' : null, $source->fresh()->checksum);
                $this->getJson($plan, $headers)->assertJsonPath('entries.0.observed_source_digest', hash('sha256', $sourceBytes));
            }
            $this->assertNotSoftDeleted($source);
            fwrite(STDOUT, "LIVE_NATIVE_MIGRATION_PASS [$mode]: exact real ACK, resumed offset, unique publication, authenticated content/metadata and retained plan receipt.\n");
        } finally {
            $cleanupError = null;
            if (is_file($toRoot.'/pending.json')) {
                try {
                    $row = $uploadId === null ? null : ResumableUpload::find($uploadId);
                    if ($row === null || $row->telegram_state !== 'published') {
                        throw new \RuntimeException('Native QA publication requires manual journal review.');
                    }
                    $journal->verifyAndDelete($targetSession, $row, Storage::disk('local')->path('telegram-download/native-qa-final-cleanup'));
                } catch (\Throwable $error) {
                    $cleanupError = $error;
                }
            }
            try {
                $runtime?->cleanup();
            } catch (\Throwable $error) {
                $cleanupError ??= $error;
            } finally {
                $targetSession->restoreTransport();
                $sourceSession->restoreTransport();
            }
            if ($cleanupError !== null) {
                throw new \RuntimeException('Dedicated native migration cleanup requires review.', previous: $cleanupError);
            }
        }
    }
}
