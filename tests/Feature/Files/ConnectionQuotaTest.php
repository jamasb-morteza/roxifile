<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramImportRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ConnectionQuotaTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([TelegramOperationJob::class]);
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->actingAs($this->owner);
        config(['telegram.storage.max_user_bytes' => 1000, 'resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true, 'telegram.storage.upload_retry_mode' => 'all']);
    }

    private function quota(?int $limit, int $revision = 0, int $warning = 80): TestResponse
    {
        return $this->putJson('/storage-dashboard/connections/'.$this->connection->id.'/quota', ['limit_bytes' => $limit, 'warning_percent' => $warning, 'revision' => $revision], ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($this->owner)['account']]);
    }

    private function stored(array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_connection_id' => $this->connection->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_chat_id' => $this->connection->chat_id, 'size' => 5, 'name' => 'stored.txt', ...$attributes,
        ]);
    }

    private function tus(int $length): TestResponse
    {
        return $this->call('POST', '/files/tus', [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_LENGTH' => (string) $length,
            'HTTP_UPLOAD_METADATA' => 'connection_id '.base64_encode((string) $this->connection->id).',filename '.base64_encode('fixture.bin'), 'CONTENT_LENGTH' => '0',
        ], '');
    }

    public function test_owner_can_set_clear_and_lower_quota_with_stale_revision_and_scope_protection(): void
    {
        $url = '/storage-dashboard/connections/'.$this->connection->id.'/quota';
        $scope = app(OfflineScope::class)->forUser($this->owner)['account'];
        $this->putJson($url, ['limit_bytes' => 5, 'warning_percent' => 70, 'revision' => 0])->assertForbidden();
        $this->putJson($url, ['limit_bytes' => 5, 'warning_percent' => 70, 'revision' => 0], ['X-Roxifile-Offline-Scope' => str_repeat('0', 64)])->assertConflict();
        $this->quota(0)->assertUnprocessable();
        $this->quota(1, 0, 101)->assertUnprocessable();
        $this->quota(50, 0, 65)->assertNoContent();
        $this->quota(100)->assertConflict();
        $file = $this->stored(['size' => 70]);
        $this->quota(10, 1, 90)->assertNoContent();
        $this->getJson('/storage-dashboard')->assertOk()->assertJsonPath('storage.connection_quotas.data.0.used_bytes', 70)->assertJsonPath('storage.connection_quotas.data.0.remaining_bytes', 0)->assertJsonPath('storage.connection_quotas.data.0.warning_percent', 90);
        $this->assertNotSoftDeleted($file);
        $this->quota(null, 2)->assertNoContent();
        $this->getJson('/storage-dashboard')->assertJsonPath('storage.connection_quotas.data.0.limit_bytes', null)->assertJsonPath('storage.connection_quotas.data.0.effective_remaining_bytes', 930);
        $other = User::factory()->create();
        $this->actingAs($other)->putJson($url, ['limit_bytes' => 1, 'warning_percent' => 80, 'revision' => 3], ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($other)['account']])->assertForbidden();
        $this->putJson($url, ['limit_bytes' => 1, 'warning_percent' => 80, 'revision' => 3], ['X-Roxifile-Offline-Scope' => $scope])->assertConflict();
        $this->assertNull($this->connection->fresh()->storage_limit_bytes);
    }

    public function test_upload_and_tus_share_destination_capacity_while_another_chat_remains_available(): void
    {
        $this->quota(15)->assertNoContent();
        $this->stored(['size' => 5, 'deleted_at' => now()]);
        $this->tus(6)->assertCreated();
        $this->postJson('/files/upload', ['connection_id' => $this->connection->id, 'file' => UploadedFile::fake()->createWithContent('large.txt', '12345')])->assertUnprocessable();
        $this->postJson('/files/upload', ['connection_id' => $this->connection->id, 'file' => UploadedFile::fake()->createWithContent('fits.txt', '1234')])->assertAccepted();
        $this->tus(1)->assertConflict();
        $this->assertSame(15, app(StorageAccounting::class)->totals($this->owner, $this->connection->id)['used_bytes']);
        $other = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id]);
        $this->postJson('/files/upload', ['connection_id' => $other->id, 'file' => UploadedFile::fake()->createWithContent('other.txt', '12345')])->assertAccepted();
        $this->assertSame(20, app(StorageAccounting::class)->totals($this->owner)['used_bytes']);
        Queue::assertPushed(TelegramOperationJob::class, 2);
    }

    public function test_import_reservations_and_publication_receipts_are_counted_once_and_copy_retry_cannot_bypass(): void
    {
        $file = $this->stored();
        $this->quota(14)->assertNoContent();
        TelegramImportRequest::factory()->create(['user_id' => $this->owner->id, 'telegram_connection_id' => $this->connection->id, 'telegram_account_id' => $this->connection->telegram_account_id, 'size' => 5, 'state' => 'uncertain']);
        $receipt = ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id, 'length' => 5, 'state' => 'received']);
        $receipt->forceFill(['publication_file_id' => $file->id])->save();
        $this->assertSame(10, app(StorageAccounting::class)->totals($this->owner, $this->connection->id)['used_bytes']);
        $this->postJson('/files/'.$file->id.'/copy', ['name' => 'blocked.txt'])->assertUnprocessable();
        $failed = $this->stored(['status' => 'failed']);
        Storage::disk('local')->put('telegram-upload/quota-retry', '12345');
        $operation = FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $failed->id, 'telegram_connection_id' => $this->connection->id, 'operation' => 'upload', 'status' => 'failed', 'metadata' => ['temp_path' => 'telegram-upload/quota-retry']]);
        $this->postJson('/file-operations/'.$operation->id.'/retry')->assertUnprocessable();
        $this->assertSame('failed', $operation->fresh()->status->value);
        $this->quota(15, 1)->assertNoContent();
        $this->postJson('/file-operations/'.$operation->id.'/retry')->assertAccepted();
        $this->assertSame(15, app(StorageAccounting::class)->totals($this->owner, $this->connection->id)['used_bytes']);
    }
}
