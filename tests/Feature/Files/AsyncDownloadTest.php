<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Drivers\FakeTelegramStorageDriver;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use App\Domains\Telegram\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsyncDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_is_prepared_in_the_background_and_only_the_owner_can_retrieve_it(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        $file = File::factory()->uploaded()->create([
            'user_id' => $connection->user_id, 'telegram_account_id' => $connection->telegram_account_id,
            'telegram_connection_id' => $connection->id, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg',
        ]);
        $file->update(['size' => strlen('fake-telegram-content-'.$file->id)]);
        $this->app->bind(StorageManager::class, fn () => new class extends StorageManager
        {
            public function __construct() {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return new FakeTelegramStorageDriver;
            }
        });
        Queue::fake([TelegramOperationJob::class]);

        $response = $this->actingAs($connection->user)->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted();

        $operationId = $response->json('operation_id');
        Queue::assertPushed(TelegramOperationJob::class, fn ($job): bool => $job->operationId === $operationId);
        $this->getJson('/files/'.$file->id.'/download?operation_id='.$operationId)->assertConflict();
        (new TelegramOperationJob($operationId))->handle(app(TelegramOperationProcessor::class));
        $download = $this->get('/files/'.$file->id.'/download?operation_id='.$operationId)->assertOk();
        $this->assertSame('fake-telegram-content-'.$file->id, $download->streamedContent());
        $preview = $this->get('/files/'.$file->id.'/download?operation_id='.$operationId.'&inline=1')->assertOk();
        $this->assertSame('fake-telegram-content-'.$file->id, $preview->streamedContent());
        $this->assertDatabaseMissing('media_playback_events', ['file_id' => $file->id]);
        $this->actingAs(User::factory()->create())
            ->getJson('/files/'.$file->id.'/download?operation_id='.$operationId)->assertForbidden();
    }

    #[DataProvider('preparedDownloadFixtures')]
    public function test_preparation_validates_download_size_and_known_checksum(string $returned, int $size, ?string $checksum, bool $valid): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        $file = File::factory()->uploaded()->create([
            'user_id' => $connection->user_id, 'telegram_account_id' => $connection->telegram_account_id,
            'telegram_connection_id' => $connection->id, 'size' => $size, 'checksum' => $checksum,
        ]);
        $driver = new FakeTelegramStorageDriver;
        $driver->contents[$file->telegram_message_id] = $returned;
        $this->app->bind(StorageManager::class, fn () => new class($driver) extends StorageManager
        {
            public function __construct(private readonly FakeTelegramStorageDriver $driver) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $this->driver;
            }
        });
        Queue::fake([TelegramOperationJob::class]);
        config(['telegram.worker.max_attempts' => 2]);

        $id = $this->actingAs($connection->user)->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted()->json('operation_id');
        (new TelegramOperationJob($id))->handle(app(TelegramOperationProcessor::class));
        $operation = FileOperation::findOrFail($id);

        if ($valid) {
            $this->assertSame('completed', $operation->status->value);
            $this->assertSame($returned, $this->get('/files/'.$file->id.'/download?operation_id='.$id)->assertOk()->streamedContent());
            $this->assertSame($size, $operation->reserved_temp_bytes);
            $this->assertSame($checksum, $file->refresh()->checksum);
            Queue::assertPushed(TelegramOperationJob::class, 1);

            return;
        }

        $this->assertSame('retrying', $operation->status->value);
        $this->assertSame($size, $operation->reserved_temp_bytes);
        $this->assertSame([], Storage::disk('local')->files('telegram-download'));
        $this->travelTo($operation->available_at);
        (new TelegramOperationJob($id))->handle(app(TelegramOperationProcessor::class));
        $operation->refresh();
        $this->assertSame('failed', $operation->status->value);
        $this->assertSame(2, $operation->attempts);
        $this->assertSame(0, $operation->reserved_temp_bytes);
        $this->assertArrayNotHasKey('downloaded_path', $operation->metadata);
        $this->assertSame([], Storage::disk('local')->files('telegram-download'));
        $this->assertSame($checksum, $file->refresh()->checksum);
        $this->get('/files/'.$file->id.'/download?operation_id='.$id)->assertConflict();
        Queue::assertPushed(TelegramOperationJob::class, 2);
    }

    public static function preparedDownloadFixtures(): array
    {
        $hash = hash('sha256', 'content');

        return [
            'known digest' => ['content', 7, $hash, true],
            'import without digest' => ['content', 7, null, true],
            'empty file' => ['', 0, hash('sha256', ''), true],
            'truncated' => ['conten', 7, $hash, false],
            'oversized' => ['contents', 7, null, false],
            'same-size corruption' => ['corrupt', 7, $hash, false],
            'invalid digest metadata' => ['content', 7, 'not-a-digest', false],
            'unknown import size stored as zero' => ['content', 0, null, false],
        ];
    }

    public function test_legacy_cache_is_verified_and_promoted_before_reuse_and_corruption_frees_its_reservation(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 7, 'checksum' => hash('sha256', 'content')]);
        $path = 'telegram-download/legacy-cache';
        Storage::disk('local')->put($path, 'content');
        $operation = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'reserved_temp_bytes' => 7, 'metadata' => ['downloaded_path' => $path, 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
        Queue::fake([TelegramOperationJob::class]);
        config(['telegram.storage.max_temp_user_bytes' => 7]);

        $this->actingAs($file->user)->get('/files/'.$file->id.'/download')->assertOk();
        $proof = $operation->refresh()->metadata['integrity_manifest'];
        $this->assertSame('upload', $proof['origin']);
        $this->assertSame([hash('sha256', 'content')], $proof['blocks']);
        $this->assertSame(hash('sha256', 'content'), $proof['sha256']);

        Storage::disk('local')->put($path, 'corrupt');
        $this->get('/files/'.$file->id.'/download')->assertGone();
        $new = $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted()->json('operation_id');
        $this->assertNotSame($operation->id, $new);
        $this->assertSame(0, $operation->refresh()->reserved_temp_bytes);
        $this->assertNull($operation->metadata['downloaded_path']);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(7, FileOperation::findOrFail($new)->reserved_temp_bytes);
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $new);
    }

    public function test_import_requires_a_fresh_remote_observation_and_detects_same_size_changes_after_cache_expiry(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        $file = File::factory()->uploaded()->create([
            'user_id' => $connection->user_id, 'telegram_account_id' => $connection->telegram_account_id,
            'telegram_connection_id' => $connection->id, 'size' => 7, 'checksum' => null,
        ]);
        Storage::disk('local')->put('telegram-download/unverified-import', 'corrupt');
        $old = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'reserved_temp_bytes' => 7, 'metadata' => ['downloaded_path' => 'telegram-download/unverified-import', 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
        $driver = new FakeTelegramStorageDriver;
        $driver->contents[$file->telegram_message_id] = 'content';
        $this->app->bind(StorageManager::class, fn () => new class($driver) extends StorageManager
        {
            public function __construct(private readonly FakeTelegramStorageDriver $driver) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $this->driver;
            }
        });
        Queue::fake([TelegramOperationJob::class]);
        config(['telegram.storage.max_temp_user_bytes' => 7]);
        $this->actingAs($file->user)->get('/files/'.$file->id.'/download')->assertGone();
        $id = $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted()->json('operation_id');
        $this->assertNotSame($old->id, $id);
        (new TelegramOperationJob($id))->handle(app(TelegramOperationProcessor::class));
        $operation = FileOperation::findOrFail($id);
        $this->assertSame('completed', $operation->status->value);
        $this->assertSame('observed', $operation->metadata['integrity_manifest']['origin']);
        $this->assertSame(hash('sha256', 'content'), $operation->metadata['integrity_manifest']['sha256']);
        $this->assertNull($file->refresh()->checksum);
        $this->assertSame('content', $this->get('/files/'.$file->id.'/download')->assertOk()->streamedContent());

        $this->travel(16)->minutes();
        $this->artisan('telegram:cleanup-uploads')->assertSuccessful();
        $this->assertNull($operation->refresh()->metadata['downloaded_path']);
        $this->assertSame(0, $operation->reserved_temp_bytes);
        $this->assertSame(hash('sha256', 'content'), $operation->metadata['integrity_manifest']['sha256']);
        $driver->contents[$file->telegram_message_id] = 'corrupt';
        $next = $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted()->json('operation_id');
        (new TelegramOperationJob($next))->handle(app(TelegramOperationProcessor::class));
        $retry = FileOperation::findOrFail($next);
        $this->assertSame('retrying', $retry->status->value);
        $this->assertArrayNotHasKey('downloaded_path', $retry->metadata);
        $this->assertSame([], Storage::disk('local')->files('telegram-download'));
        $this->get('/files/'.$file->id.'/download')->assertConflict();

        $driver->contents[$file->telegram_message_id] = 'content';
        $this->travelTo($retry->available_at);
        (new TelegramOperationJob($next))->handle(app(TelegramOperationProcessor::class));
        $this->assertSame('completed', $retry->refresh()->status->value);
        $this->assertSame(2, $retry->attempts);
        $this->assertSame('content', $this->get('/files/'.$file->id.'/download')->assertOk()->streamedContent());
        $this->assertNull($file->refresh()->checksum);
        Queue::assertPushed(TelegramOperationJob::class, 3);
    }

    public function test_safe_text_preview_is_inline_and_active_content_stays_an_attachment(): void
    {
        $file = File::factory()->uploaded()->create(['mime_type' => 'text/plain', 'name' => 'note.txt', 'size' => strlen('<script>not executed</script>'), 'checksum' => hash('sha256', '<script>not executed</script>')]);
        Storage::disk('local')->put('telegram-download/preview', '<script>not executed</script>');
        $operation = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => 'telegram-download/preview', 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);

        $preview = $this->actingAs($file->user)->get('/files/'.$file->id.'/download?operation_id='.$operation->id.'&inline=1')->assertOk();

        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $preview->assertHeader('X-Content-Type-Options', 'nosniff');
        $preview->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
        $file->update(['mime_type' => 'text/html']);
        $unsafe = $this->get('/files/'.$file->id.'/download?operation_id='.$operation->id.'&inline=1')->assertOk();
        $this->assertStringStartsWith('attachment;', $unsafe->headers->get('Content-Disposition'));
    }

    public function test_prepared_media_supports_ranges_and_rejects_expired_or_foreign_requests(): void
    {
        $file = File::factory()->uploaded()->create(['mime_type' => 'video/mp4', 'size' => 10, 'checksum' => hash('sha256', '0123456789')]);
        Storage::disk('local')->put('telegram-download/range', '0123456789');
        $operation = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => 'telegram-download/range', 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
        $url = '/files/'.$file->id.'/download?operation_id='.$operation->id.'&inline=1';
        $this->actingAs($file->user);

        foreach ([['bytes=0-2', '012', 'bytes 0-2/10'], ['bytes=4-6', '456', 'bytes 4-6/10'], ['bytes=-2', '89', 'bytes 8-9/10']] as [$range, $content, $contentRange]) {
            $response = $this->withHeader('Range', $range)->get($url)->assertStatus(206);
            $response->assertHeader('Content-Range', $contentRange);
            $this->assertSame($content, $response->streamedContent());
        }
        $this->withHeader('Range', 'bytes=50-70')->get($url)->assertStatus(416);
        $this->actingAs(User::factory()->create())->withHeader('Range', 'bytes=0-2')->getJson($url)->assertForbidden();
        $this->travel(16)->minutes();
        $this->actingAs($file->user)->getJson($url)->assertGone();
    }
}
