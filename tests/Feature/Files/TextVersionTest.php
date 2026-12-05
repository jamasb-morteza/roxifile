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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TextVersionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    private FakeTelegramStorageDriver $driver;

    private File $base;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake([TelegramOperationJob::class]);
        config(['telegram.storage.upload_retry_mode' => 'encrypted']);
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->base = File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            'telegram_message_id' => 100, 'name' => 'notes.md', 'original_name' => 'notes.md', 'mime_type' => 'text/plain',
            'size' => 3, 'checksum' => hash('sha256', 'old'),
        ]);
        $this->driver = new FakeTelegramStorageDriver;
        $this->driver->contents[100] = 'old';
        $this->app->bind(StorageManager::class, function (): StorageManager {
            return new class($this->driver) extends StorageManager
            {
                public function __construct(private readonly FakeTelegramStorageDriver $fake) {}

                public function for(TelegramConnection $connection): TelegramStorageDriver
                {
                    return $this->fake;
                }
            };
        });
    }

    private function save(string $content, ?string $request = null, array $fields = []): TestResponse
    {
        return $this->post('/files/'.$this->base->id.'/text-edits', [
            'file' => UploadedFile::fake()->createWithContent('notes.md', $content),
            'request_id' => $request ?? (string) Str::uuid(), 'expected_revision' => 0,
            'expected_checksum' => $this->base->checksum, ...$fields,
        ], ['Accept' => 'application/json']);
    }

    private function publish(int $operation): TestResponse
    {
        return $this->postJson('/files/'.$this->base->id.'/text-edits/'.$operation.'/publish');
    }

    public function test_retry_reservation_then_completed_worker_upload_and_publish_preserve_original_bytes(): void
    {
        $this->actingAs($this->owner);
        $key = (string) Str::uuid();
        $content = "  # new\r\nمتن\r\n ";
        $receipt = $this->save($content, $key)->assertAccepted()->assertJsonPath('published', false)->json();
        $operation = FileOperation::query()->findOrFail($receipt['operation_id']);
        $this->assertSame('staged', $operation->metadata['upload_source']);
        $this->assertSame(strlen($content), $operation->reserved_temp_bytes);
        $this->assertSame($content, Storage::disk('local')->get($operation->metadata['temp_path']));
        $this->save($content, $key)->assertAccepted()->assertExactJson($receipt);
        $this->save('different content', $key)->assertConflict();
        $this->assertDatabaseCount('files', 2);
        $this->assertDatabaseCount('file_operations', 1);
        $this->publish($operation->id)->assertConflict();
        $this->assertDatabaseCount('file_version_groups', 0);
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        $operation->refresh();
        $this->assertSame('completed', $operation->status->value);
        $new = File::query()->findOrFail($receipt['file_id']);
        $this->assertSame(hash('sha256', $content), $new->checksum);
        $this->assertSame($content, $this->driver->contents[$new->telegram_message_id]);
        $this->publish($operation->id)->assertOk()->assertJsonPath('published', true);
        $this->publish($operation->id)->assertOk()->assertJsonPath('published', true);
        $this->save($content, $key)->assertAccepted()->assertJsonPath('published', true);
        $this->getJson('/files/'.$this->base->id.'/versions')->assertOk()->assertJsonPath('current_file_id', $new->id)->assertJsonCount(2, 'versions');
        $this->assertSame(100, $this->base->fresh()->telegram_message_id);
        $this->assertSame('old', $this->driver->contents[100]);
        $this->assertSame(hash('sha256', 'old'), $this->base->fresh()->checksum);
        $this->assertCount(1, array_filter($this->driver->calls, fn ($call) => $call['method'] === 'upload'));
    }

    public function test_stale_revision_during_upload_leaves_an_independent_file_without_overwrite(): void
    {
        $this->actingAs($this->owner);
        $receipt = $this->save('edited')->assertAccepted()->json();
        $competing = File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            'telegram_message_id' => 200,
        ]);
        $this->postJson('/files/'.$this->base->id.'/versions', [
            'file_id' => $competing->id, 'expected_revision' => 0, 'expected_current_file_id' => $this->base->id, 'operation' => 'append',
        ])->assertOk();
        (new TelegramOperationJob($receipt['operation_id']))->handle(app(TelegramOperationProcessor::class));
        $this->publish($receipt['operation_id'])->assertConflict();
        $this->save('other edit')->assertConflict();
        $this->getJson('/files/'.$this->base->id.'/versions')->assertOk()->assertJsonPath('current_file_id', $competing->id)->assertJsonCount(2, 'versions');
        $this->assertDatabaseHas('files', ['id' => $receipt['file_id'], 'status' => 'uploaded']);
        $this->assertDatabaseMissing('file_version_members', ['file_id' => $receipt['file_id']]);
    }

    public function test_owner_scope_utf8_checksum_and_plaintext_limits(): void
    {
        $this->save('new')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->save('new')->assertForbidden();
        $this->actingAs($this->owner);
        $this->save('new', fields: ['expected_checksum' => str_repeat('a', 64)])->assertConflict();
        $this->save('old')->assertUnprocessable();
        $this->save('binary'.chr(0))->assertUnprocessable();
        $this->save(chr(255))->assertUnprocessable();
        $this->save(str_repeat('x', 256 * 1024 + 1))->assertUnprocessable();
        $this->connection->update(['encryption_mode' => 'contents_and_metadata']);
        $this->save('new')->assertUnprocessable();
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 0);
    }

    public function test_version_limit_is_checked_before_allocating_an_upload(): void
    {
        $other = File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            'telegram_message_id' => 101,
        ]);
        $this->actingAs($this->owner)->postJson('/files/'.$this->base->id.'/versions', [
            'file_id' => $other->id, 'expected_revision' => 0, 'expected_current_file_id' => $this->base->id, 'operation' => 'append',
        ])->assertOk();
        $this->postJson('/files/'.$this->base->id.'/versions', [
            'file_id' => $this->base->id, 'expected_revision' => 1, 'expected_current_file_id' => $other->id, 'operation' => 'restore',
        ])->assertOk();
        DB::table('file_version_groups')->where('user_id', $this->owner->id)->update(['next_version' => 101]);
        $this->getJson('/files/'.$this->base->id.'/versions')->assertOk()->assertJsonPath('can_append', false);
        $this->save('new', fields: ['expected_revision' => 2])->assertUnprocessable();
        $this->assertDatabaseCount('files', 2);
        $this->assertDatabaseCount('file_operations', 0);
    }

    public function test_publish_rejects_an_unrelated_operation_and_a_foreign_owner(): void
    {
        $this->actingAs($this->owner);
        $receipt = $this->save('edited')->assertAccepted()->json();
        $other = FileOperation::factory()->create(['user_id' => $this->owner->id, 'operation' => 'upload', 'status' => 'completed']);
        $this->publish($other->id)->assertNotFound();
        $this->actingAs(User::factory()->create())->publish($receipt['operation_id'])->assertForbidden();
        $this->assertDatabaseCount('file_version_groups', 0);
    }
}
