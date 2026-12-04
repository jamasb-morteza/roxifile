<?php

namespace Tests\Feature\Telegram;

use Amp\CancelledException;
use Amp\TimeoutException;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RoxiStorageRoundtripTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([123456, 'private'])]
    #[TestWith([-1000000123456, 'channel'])]
    public function test_uploaded_bytes_can_be_downloaded_through_the_live_runtime_adapter(int $chatId, string $chatType): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'method' => 'invite', 'chat_id' => $chatId, 'chat_type' => $chatType]);
        $bytes = 'roundtrip payload';
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('uploadFromCallable')->once()->andReturnUsing(
            function (callable $read, int $size, string $mime, string $name, callable $cb, bool $seekable) use ($bytes): array {
                $this->assertSame($bytes, $read(0, $size));
                $cb(50.0);

                return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name, 'md5_checksum' => md5($bytes)];
            },
        );
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::on(
            fn (array $args): bool => $args['peer'] === $connection->chat_id && $args['media']['attributes'][0]['file_name'] === 'payload.txt',
        ))->once()->andReturn(['_' => 'updates', 'updates' => [
            ['_' => 'updateMessageID', 'id' => 901],
            ['_' => $chatType === 'channel' ? 'updateNewChannelMessage' : 'updateNewMessage', 'message' => ['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]],
        ]]);
        $runtime->shouldReceive('methodCallAsyncRead')->with($chatType === 'channel' ? 'channels.getMessages' : 'messages.getMessages', $chatType === 'channel' ? ['channel' => $chatId, 'id' => [901]] : ['id' => [901]])
            ->once()->andReturn(['messages' => [['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]]]);
        $runtime->shouldReceive('downloadToFile')->once()->andReturnUsing(
            static function (array $media, string $path) use ($bytes): void {
                file_put_contents($path, $bytes);
            },
        );

        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('payload.txt', $bytes),
            'connection_id' => $connection->id,
        ])->assertAccepted();

        $file = File::findOrFail($response->json('file_id'));
        $this->assertSame($connection->id, $file->telegram_connection_id);
        $this->assertSame($connection->telegram_account_id, $file->telegram_account_id);
        $this->assertSame(901, $file->telegram_message_id);
        $this->assertSame($chatId, $file->telegram_chat_id);
        $this->assertSame(hash('sha256', $bytes), $file->checksum);
        $manifest = app(PreparedDownloadIntegrity::class)->manifest($file);
        $this->assertSame('upload', $manifest['origin']);
        $this->assertSame([hash('sha256', $bytes)], $manifest['blocks']);
        $this->assertSame(1, FileOperation::query()->where('file_id', $file->id)->count());
        $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted();
        $download = $this->get('/files/'.$file->id.'/download')->assertOk();
        $this->assertSame($bytes, $download->streamedContent());
        $measurement = app(TransferMeasurement::class)->snapshot();
        $this->assertSame(strlen($bytes), $measurement['bytes']['upload']);
        $this->assertSame(strlen($bytes), $measurement['bytes']['download']);
    }

    #[TestWith([3])]
    #[TestWith([5])]
    public function test_staged_ciphertext_survives_transient_proxy_failures_with_bounded_queue_retries(int $failures): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['telegram.worker.max_attempts' => 5, 'telegram.storage.upload_retry_mode' => 'encrypted']);
        Queue::fake([TelegramOperationJob::class]);
        [$user, $connection, $bytes] = $this->retryFixture();
        $runtime = $this->partialMock(RoxiRuntime::class);
        $attempt = 0;
        $runtime->shouldReceive('uploadFromCallable')->times(min(5, $failures + 1))->andReturnUsing(
            function (callable $read, int $size, string $mime, string $name, callable $cb) use (&$attempt, $bytes, $failures): array {
                $attempt++;
                // Every retry gets a fresh source, including bytes consumed before a failed RPC.
                $this->assertSame(substr($bytes, 0, 64), $read(0, 64));
                $this->assertSame(substr($bytes, 64), $read(64, $size - 64));
                if ($attempt <= $failures) {
                    throw $attempt % 2 === 0
                        ? new CancelledException(new TimeoutException('Telegram transfer timed out'))
                        : new \RuntimeException('Could not connect to DC -4.0!');
                }
                $cb(100);

                return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name];
            },
        );
        if ($failures === 5) {
            $runtime->shouldNotReceive('methodCallAsyncRead');
        } else {
            $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::on(
                fn (array $arguments): bool => $arguments['random_id'] === FileOperation::query()->sole()->metadata['random_id'],
            ))->once()->andReturn(['_' => 'updateShortSentMessage', 'id' => 901]);
        }

        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('retry-source.bin', $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1',
        ])->assertAccepted()->assertJsonPath('status', 'pending');
        $operation = FileOperation::query()->findOrFail($response->json('operation_id'));
        $path = $operation->metadata['temp_path'];
        $this->assertSame('staged', $operation->metadata['upload_source']);
        $this->assertSame(strlen($bytes), $operation->reserved_temp_bytes);
        $this->assertSame($bytes, Storage::disk('local')->get($path));
        $this->assertSame('private', Storage::disk('local')->getVisibility($path));
        $randomId = $operation->metadata['random_id'];
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $operation->id);

        for ($i = 1; $i <= min(5, $failures + 1); $i++) {
            (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
            $operation->refresh();
            $this->assertSame($i, $operation->attempts);
            $this->assertSame($randomId, $operation->metadata['random_id']);
            if ($i < 5 && $i <= $failures) {
                $this->assertSame('retrying', $operation->status->value);
                $this->assertSame(5 * 2 ** ($i - 1), (int) now()->diffInSeconds($operation->available_at));
                $this->assertSame(strlen($bytes), $operation->reserved_temp_bytes);
                $this->assertNull($operation->file->telegram_message_id);
                Storage::disk('local')->assertExists($path);
                // Immediate duplicate delivery must not bypass the delay.
                (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
                $this->assertSame($i, $attempt);
                $this->travelTo($operation->available_at);
            }
        }

        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
        Queue::assertPushed(TelegramOperationJob::class, $failures === 5 ? 5 : $failures + 1);
        if ($failures === 5) {
            $this->assertSame('failed', $operation->status->value);
            $this->assertSame('failed', $operation->file->status->value);
            $this->assertNull($operation->file->telegram_message_id);
            $this->assertSame(strlen($bytes), $operation->reserved_temp_bytes);
            Storage::disk('local')->assertExists($path);
            $this->travel(61)->minutes();
            $this->artisan('telegram:cleanup-uploads')->assertSuccessful();
            $this->assertSame(0, $operation->fresh()->reserved_temp_bytes);
        } else {
            $this->assertSame('completed', $operation->status->value);
            $this->assertSame(901, $operation->file->telegram_message_id);
            $this->assertSame(0, $operation->reserved_temp_bytes);
        }
        Storage::disk('local')->assertMissing($path);
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        $this->assertSame(min(5, $failures + 1), $attempt);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_real_redis_worker_retries_upload_and_download_after_backoff(): void
    {
        if (! extension_loaded('redis') || ! ($binary = (new ExecutableFinder)->find('redis-server'))) {
            $this->markTestSkipped('Isolated Redis integration requires redis-server and phpredis.');
        }

        $root = sys_get_temp_dir().'/roxi-redis-'.bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $socket = $root.'/redis.sock';
        $server = new Process([
            $binary, '--port', '0', '--unixsocket', $socket, '--unixsocketperm', '700',
            '--save', '', '--appendonly', 'no', '--dir', $root,
        ]);
        try {
            $server->start();
            for ($i = 0; $i < 100 && ! file_exists($socket) && $server->isRunning(); $i++) {
                usleep(20_000);
            }
            $this->assertFileExists($socket);
            config([
                // Expected simulated faults must not write to PHPUnit's child stderr.
                'logging.default' => 'null',
                'queue.connections.redis.driver' => 'redis',
                'queue.connections.redis.connection' => 'isolated_transfer_qa',
                'queue.connections.redis.retry_after' => 120,
            ]);
            $this->app->instance('redis', new RedisManager($this->app, 'phpredis', [
                'options' => ['prefix' => 'isolated-transfer-qa-'],
                'isolated_transfer_qa' => ['host' => $socket, 'port' => 0, 'database' => 0],
                'horizon' => ['host' => $socket, 'port' => 0, 'database' => 0],
            ]));
            $queue = Queue::connection('redis');
            $this->assertInstanceOf(RedisQueue::class, $queue);
            $consumer = app(TelegramQueueConsumer::class);
            $deliver = function () use ($consumer, $queue): void {
                // Storage jobs also enqueue progress broadcasts on telegram.
                // Drain ready jobs without advancing the delayed transfer.
                for ($cycle = 0; $cycle < 20; $cycle++) {
                    $consumer->tick();
                    for ($i = 0; $i < 100 && ! $consumer->isDrained(); $i++) {
                        \Amp\delay(0.01);
                    }
                    $this->assertTrue($consumer->isDrained());
                    if ($queue->pendingSize('telegram') === 0) {
                        return;
                    }
                }
                $this->fail('Ready Telegram queue did not drain.');
            };

            $this->travelTo(now()->startOfSecond());
            [$user, $connection, $bytes] = $this->retryFixture();
            $runtime = $this->partialMock(RoxiRuntime::class);
            $uploads = 0;
            $downloads = 0;
            $runtime->shouldReceive('uploadFromCallable')->twice()->andReturnUsing(
                function (callable $read, int $size, string $mime, string $name) use ($bytes, &$uploads): array {
                    $this->assertSame($bytes, $read(0, $size));
                    if (++$uploads === 1) {
                        throw new \RuntimeException('Connection reset by peer');
                    }

                    return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name];
                }
            );
            $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::type('array'))->once()
                ->andReturn(['_' => 'updateShortSentMessage', 'id' => 901]);
            $runtime->shouldReceive('methodCallAsyncRead')->with('messages.getMessages', ['id' => [901]])->twice()
                ->andReturn(['messages' => [['id' => 901, 'media' => ['_' => 'messageMediaDocument']]]]);
            $runtime->shouldReceive('downloadToFile')->twice()->andReturnUsing(
                static function (array $media, string $path) use ($bytes, &$downloads): void {
                    if (++$downloads === 1) {
                        file_put_contents($path, substr($bytes, 0, 40));
                        throw new \RuntimeException('Connection reset by peer');
                    }
                    file_put_contents($path, $bytes);
                }
            );

            $response = $this->actingAs($user)->post('/files/upload', [
                'file' => UploadedFile::fake()->createWithContent('retry-source.bin', $bytes),
                'connection_id' => $connection->id, 'encrypted' => '1',
            ])->assertAccepted();
            $upload = FileOperation::findOrFail($response->json('operation_id'));
            $path = $upload->metadata['temp_path'];
            $randomId = $upload->metadata['random_id'];
            $this->assertSame(1, $queue->size('telegram'));
            $deliver();
            $upload->refresh();
            $this->assertSame('retrying', $upload->status->value);
            $this->assertSame(1, $upload->attempts);
            $this->assertSame(1, $queue->delayedSize('telegram'));
            $this->assertSame(0, $queue->reservedSize('telegram'));
            Storage::disk('local')->assertExists($path);
            $deliver();
            $this->assertSame(1, $uploads);
            $this->travelTo($upload->available_at);
            $deliver();
            $upload->refresh();
            $this->assertSame('completed', $upload->status->value);
            $this->assertSame(2, $upload->attempts);
            $this->assertSame($randomId, $upload->metadata['random_id']);
            $this->assertSame(901, $upload->file->telegram_message_id);
            $this->assertSame(0, $queue->size('telegram'));
            Storage::disk('local')->assertMissing($path);

            $this->postJson('/files/'.$upload->file_id.'/prepare-download')->assertAccepted();
            $download = FileOperation::query()->where('operation', 'download')->sole();
            $deliver();
            $download->refresh();
            $this->assertSame('retrying', $download->status->value);
            $this->assertEmpty($download->metadata['downloaded_path'] ?? null);
            $this->assertSame(1, $queue->size('telegram'));
            $deliver();
            $this->assertSame(1, $downloads);
            $this->travelTo($download->available_at);
            $deliver();
            $download->refresh();
            $this->assertSame('completed', $download->status->value);
            $this->assertSame(2, $download->attempts);
            $this->assertSame($bytes, Storage::disk('local')->get($download->metadata['downloaded_path']));
            $this->assertSame(0, $queue->size('telegram'));
        } finally {
            $server->stop();
            (new Filesystem)->deleteDirectory($root);
        }
    }

    public function test_staged_upload_rejects_tampered_source_without_contacting_telegram(): void
    {
        Queue::fake([TelegramOperationJob::class]);
        [$user, $connection, $bytes] = $this->retryFixture();
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldNotReceive('uploadFromCallable');
        $runtime->shouldNotReceive('methodCallAsyncRead');
        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('retry-source.bin', $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1',
        ])->assertAccepted();
        $operation = FileOperation::findOrFail($response->json('operation_id'));
        Storage::disk('local')->put($operation->metadata['temp_path'], substr_replace($bytes, chr(ord($bytes[64]) ^ 1), 64, 1));
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        $this->assertSame('failed', $operation->fresh()->status->value);
        Queue::assertPushed(TelegramOperationJob::class, 1);
    }

    public function test_unconfirmed_publication_is_never_retried_even_with_retained_ciphertext(): void
    {
        Queue::fake([TelegramOperationJob::class]);
        [$user, $connection, $bytes] = $this->retryFixture();
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('uploadFromCallable')->once()->andReturn(['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => 'retry-source.bin']);
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::type('array'))->once()->andReturn(['_' => 'updates', 'updates' => []]);
        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('retry-source.bin', $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1',
        ])->assertAccepted();
        $operation = FileOperation::findOrFail($response->json('operation_id'));
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        $operation->refresh();
        $this->assertSame('needs_review', $operation->status->value);
        $this->assertNotEmpty($operation->metadata['send_started_at']);
        $this->assertEmpty($operation->metadata['upload_result'] ?? null);
        $this->assertNull($operation->file->telegram_message_id);
        $this->postJson('/file-operations/'.$operation->id.'/retry')->assertUnprocessable();
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        Queue::assertPushed(TelegramOperationJob::class, 1);
    }

    public function test_staged_upload_reserves_quota_before_writing_ciphertext(): void
    {
        [$user, $connection, $bytes] = $this->retryFixture();
        config(['telegram.storage.max_temp_user_bytes' => strlen($bytes) - 1]);
        Queue::fake([TelegramOperationJob::class]);
        $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('retry-source.bin', $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1',
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('telegram-upload'));
        Queue::assertNothingPushed();
    }

    private function retryFixture(): array
    {
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'user_id' => $user->id, 'method' => 'invite', 'chat_id' => 123456,
            'chat_type' => 'private', 'encryption_mode' => 'contents',
        ]);
        // Valid public envelope, synthetic opaque bytes; this tests transport, not AEAD.
        $bytes = 'ROXIF001'.random_bytes(32).pack('JJNN', 73, $connection->id, 1048576, 0).random_bytes(89);

        return [$user, $connection, $bytes];
    }

    #[TestWith(['valid', 0])]
    #[TestWith(['valid', 73])]
    #[TestWith(['valid', 1048593])]
    #[TestWith(['truncated'])]
    #[TestWith(['changed_header'])]
    #[TestWith(['changed_body'])]
    public function test_protected_ciphertext_roundtrip_validates_worker_download_before_completion(string $variant, int $size = 1048593): void
    {
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'user_id' => $user->id, 'method' => 'invite', 'chat_id' => 123456, 'chat_type' => 'private',
            'encryption_mode' => 'contents_and_metadata',
        ]);
        // Test-only client fixture: empty, short and multi-chunk AES-GCM ROXIF001.
        $plaintext = substr(str_repeat('synthetic-qa-payload-', 53000), 0, $size);
        $chunks = $plaintext === '' ? [''] : str_split($plaintext, 1048576);
        $master = random_bytes(32);
        $salt = random_bytes(32);
        $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
        $key = hash_hkdf('sha256', $master, 32, "roxifile:vault:1:{$user->id}:{$connection->id}:contents:1", $salt);
        $bytes = $header;
        foreach ($chunks as $index => $chunk) {
            $ciphertext = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), $tag, $header.pack('N', $index));
            $this->assertIsString($ciphertext);
            $bytes .= $ciphertext.$tag;
        }
        $name = (string) Str::uuid();
        $metadata = ['name' => 'private-qa.txt', 'mime' => 'text/plain', 'description' => 'private test description', 'tags' => ['private-tag']];
        $metadataSalt = random_bytes(32);
        $metadataIv = random_bytes(12);
        $label = "roxifile:vault:1:{$user->id}:{$connection->id}:metadata:1:{$name}";
        $metadataKey = hash_hkdf('sha256', $master, 32, $label, $metadataSalt);
        $encryptedMetadata = openssl_encrypt(json_encode($metadata, JSON_THROW_ON_ERROR), 'aes-256-gcm', $metadataKey, OPENSSL_RAW_DATA, $metadataIv, $metadataTag, $label);
        $this->assertIsString($encryptedMetadata);
        $meta = ['version' => 1, 'salt' => base64_encode($metadataSalt), 'iv' => base64_encode($metadataIv), 'ciphertext' => base64_encode($encryptedMetadata.$metadataTag)];
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('uploadFromCallable')->once()->andReturnUsing(function (callable $read, int $size, string $mime, string $filename, callable $cb) use ($bytes, $name): array {
            $this->assertSame('application/octet-stream', $mime);
            $this->assertSame($name, $filename);
            $this->assertSame(strlen($bytes), $size);
            $received = '';
            while (strlen($received) < $size) {
                $received .= $read(strlen($received), min(65536, $size - strlen($received)));
            }
            $this->assertSame($bytes, $received);
            $cb(100.0);

            return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name, 'md5_checksum' => md5($bytes)];
        });
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::on(function (array $args) use ($name): bool {
            $this->assertSame($name, $args['media']['attributes'][0]['file_name']);
            $this->assertSame('application/octet-stream', $args['media']['mime_type']);
            $this->assertStringNotContainsString('synthetic-qa-payload', $args['message']);
            foreach (['private-qa.txt', 'private test description', 'private-tag'] as $secret) {
                $this->assertStringNotContainsString($secret, $args['message']);
            }

            return $args['peer'] === 123456;
        }))->once()->andReturn(['_' => 'updateShortSentMessage', 'id' => 901]);
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.getMessages', ['id' => [901]])
            ->once()->andReturn(['messages' => [['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]]]);
        $runtime->shouldReceive('downloadToFile')->once()->andReturnUsing(static function (array $media, string $path) use ($bytes, $variant): void {
            $returned = match ($variant) {
                'truncated' => substr($bytes, 0, -1),
                'changed_header' => substr_replace($bytes, chr(ord($bytes[8]) ^ 1), 8, 1),
                'changed_body' => substr_replace($bytes, chr(ord($bytes[64]) ^ 1), 64, 1),
                default => $bytes,
            };
            file_put_contents($path, $returned);
        });

        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1', 'protected_metadata' => $meta,
        ])->assertAccepted()->assertJsonPath('status', 'completed');
        $file = File::findOrFail($response->json('file_id'));
        $this->assertSame(hash('sha256', $bytes), $file->checksum);
        $this->assertSame(base64_encode($header), $file->encryption_header);
        $this->assertSame($meta, $file->metadata['protected_metadata']);
        $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted();
        $download = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')->latest('id')->firstOrFail();
        if ($variant !== 'valid') {
            $this->assertSame('failed', $download->status->value);
            $this->assertStringContainsString('Encrypted download integrity verification failed.', $download->error);
            $this->assertArrayNotHasKey('downloaded_path', $download->metadata);
            $this->assertSame([], Storage::disk('local')->allFiles('telegram-download'));
            $this->get('/files/'.$file->id.'/download')->assertConflict();

            return;
        }

        $this->assertSame('completed', $download->status->value);
        $received = $this->get('/files/'.$file->id.'/download')->assertOk()->streamedContent();
        $this->assertSame($bytes, $received);
        $offset = 64;
        $opened = '';
        foreach ($chunks as $index => $chunk) {
            $length = strlen($chunk);
            $decoded = openssl_decrypt(substr($received, $offset, $length), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), substr($received, $offset + $length, 16), $header.pack('N', $index));
            $this->assertIsString($decoded);
            $opened .= $decoded;
            $offset += $length + 16;
        }
        $this->assertSame(strlen($received), $offset);
        $this->assertSame($plaintext, $opened);
        $stored = base64_decode($file->metadata['protected_metadata']['ciphertext'], true);
        $decodedMetadata = openssl_decrypt(substr($stored, 0, -16), 'aes-256-gcm', $metadataKey, OPENSSL_RAW_DATA, $metadataIv, substr($stored, -16), $label);
        $this->assertIsString($decodedMetadata);
        $this->assertSame($metadata, json_decode($decodedMetadata, true, flags: JSON_THROW_ON_ERROR));
    }
}
