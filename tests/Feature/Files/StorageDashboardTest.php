<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\EnsureStorageCapacity;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramImportRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StorageDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($this->owner)->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'telegram_account_id' => $account->id, 'encryption_mode' => 'none']);
    }

    private function file(array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            'size' => 100, 'file_type' => 'pdf', 'mime_type' => 'application/pdf', 'name' => 'report.pdf',
            ...$attributes,
        ]);
    }

    private function usage(): array
    {
        return $this->actingAs($this->owner)->getJson('/storage-dashboard')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('storage');
    }

    public function test_totals_match_admission_including_trash_pending_import_and_published_ingress(): void
    {
        config(['telegram.storage.max_user_bytes' => 1000, 'telegram.storage.max_temp_user_bytes' => 500, 'telegram.storage.max_active_operations' => 10]);
        $file = $this->file();
        $this->file(['size' => 200, 'deleted_at' => now()]);
        $this->file(['size' => 30, 'status' => 'pending']);
        $this->file(['size' => 999, 'status' => 'failed']);
        $this->file(['size' => 15, 'status' => 'deleting']);
        File::factory()->uploaded()->create(['size' => 99999]);
        foreach (['copying' => 40, 'uncertain' => 10, 'conflict' => 5, 'cancelling' => 5, 'completed' => 999] as $state => $size) {
            TelegramImportRequest::factory()->create(['user_id' => $this->owner->id, 'telegram_connection_id' => $this->connection->id, 'telegram_account_id' => $this->connection->telegram_account_id, 'state' => $state, 'size' => $size]);
        }
        ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id, 'length' => 70]);
        $published = ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id, 'length' => 100, 'state' => 'received']);
        $published->forceFill(['publication_file_id' => $file->id])->save();
        ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id, 'state' => 'cleaned', 'length' => 999]);
        FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed', 'reserved_temp_bytes' => 80]);
        FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $file->id, 'operation' => 'copy', 'status' => 'needs_review', 'reserved_temp_bytes' => 20]);
        $result = $this->usage();
        $this->assertSame(345, $result['quota']['file_bytes']);
        $this->assertSame(60, $result['quota']['import_bytes']);
        $this->assertSame(70, $result['quota']['unpublished_upload_bytes']);
        $this->assertSame(475, $result['quota']['used_bytes']);
        $this->assertSame(525, $result['quota']['remaining_bytes']);
        $this->assertSame(270, $result['quota']['temp_bytes']);
        $this->assertSame(230, $result['quota']['remaining_temp_bytes']);
        $this->assertSame(7, $result['quota']['active_operations']);
        $this->assertSame(['count' => 1, 'bytes' => 100], $result['stored']);
        $this->assertSame(['count' => 1, 'bytes' => 200], $result['trash']);
        $this->assertSame(['count' => 2, 'bytes' => 45], $result['other']);
        $this->assertSame(80, $result['temporary_operations'][0]['bytes']);
        foreach (['accounts', 'connections', 'folders', 'types'] as $group) {
            $this->assertSame(345, array_sum(array_column($result[$group]['rows'], 'bytes')) + $result[$group]['remaining_bytes']);
        }
        DB::transaction(fn () => app(EnsureStorageCapacity::class)->handle($this->owner, 525, 230));
        foreach ([[526, 0], [0, 231]] as [$additional, $temporary]) {
            try {
                DB::transaction(fn () => app(EnsureStorageCapacity::class)->handle($this->owner, $additional, $temporary));
                $this->fail('Quota admission unexpectedly succeeded.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($temporary ? 'temporary transfer space' : 'storage limit', $exception->getMessage());
            }
        }
        config(['telegram.storage.max_active_operations' => 7]);
        $this->expectExceptionMessage('Too many transfers are active');
        DB::transaction(fn () => app(EnsureStorageCapacity::class)->handle($this->owner));
    }

    public function test_owner_scope_and_protected_names_and_duplicate_estimate(): void
    {
        $hash = hash('sha256', 'duplicate');
        $this->file(['checksum' => $hash]);
        $this->file(['checksum' => $hash]);
        $this->file(['checksum' => $hash, 'deleted_at' => now()]);
        $this->file(['checksum' => $hash, 'name' => 'private-cipher-label', 'encryption_header' => 'cipher']);
        $foreign = TelegramConnection::factory()->connected()->create(['name' => 'FOREIGN-CHAT']);
        $folder = Directory::factory()->create(['name' => 'FOREIGN-DIR']);
        $this->file(['telegram_account_id' => $foreign->telegram_account_id, 'telegram_connection_id' => $foreign->id, 'directory_id' => $folder->id, 'name' => 'INCONSISTENT-RECORD', 'size' => 200]);
        $this->getJson('/storage-dashboard')->assertUnauthorized();
        $result = $this->usage();
        $this->assertSame(600, $result['quota']['used_bytes']);
        $this->assertSame(['groups' => 1, 'extra_files' => 1, 'potential_bytes' => 100], $result['duplicates']);
        $this->assertCount(2, $result['largest']);
        $payload = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['FOREIGN-CHAT', 'FOREIGN-DIR', 'private-cipher-label', 'INCONSISTENT-RECORD'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
        $this->actingAs(User::factory()->create())->getJson('/storage-dashboard')->assertOk()->assertJsonPath('storage.quota.used_bytes', 0);
        Queue::assertNothingPushed();
    }

    public function test_shared_system_account_and_revoked_connections_preserve_bytes_without_metadata_leakage(): void
    {
        $system = TelegramAccount::factory()->system()->create(['name' => 'PRIVATE SYSTEM LABEL']);
        $chat = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'telegram_account_id' => $system->id, 'name' => 'Shared destination']);
        $this->file(['telegram_account_id' => $system->id, 'telegram_connection_id' => $chat->id, 'size' => 80]);
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'telegram_account_id' => $system->id, 'encryption_mode' => 'contents_and_metadata']);
        $this->file(['telegram_account_id' => $system->id, 'telegram_connection_id' => $protected->id, 'name' => 'HIDDEN METADATA', 'size' => 90]);
        $this->file(['telegram_account_id' => $system->id, 'telegram_connection_id' => $chat->id, 'size' => 70]);
        $chat->delete();
        $result = $this->usage();
        $this->assertSame(240, $result['quota']['file_bytes']);
        $this->assertSame(240, $result['accounts']['rows'][0]['bytes']);
        $this->assertNull($result['accounts']['rows'][0]['label']);
        $this->assertSame(150, $result['connections']['rows'][0]['bytes']);
        $this->assertNull($result['connections']['rows'][0]['id']);
        $this->assertSame([], $result['largest']);
        $this->assertStringNotContainsString('PRIVATE SYSTEM LABEL', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('HIDDEN METADATA', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_empty_and_over_quota_accounts_have_nonnegative_headroom(): void
    {
        config(['telegram.storage.max_user_bytes' => 50, 'telegram.storage.max_temp_user_bytes' => 10]);
        $empty = $this->usage();
        $this->assertSame(50, $empty['quota']['remaining_bytes']);
        $this->assertSame(10, $empty['quota']['remaining_temp_bytes']);
        $this->assertSame([], $empty['folders']['rows']);
        $this->assertSame(0, $empty['duplicates']['potential_bytes']);
        $file = $this->file();
        FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $file->id, 'reserved_temp_bytes' => 20]);
        $over = $this->usage();
        $this->assertSame(100, $over['quota']['used_bytes']);
        $this->assertSame(20, $over['quota']['temp_bytes']);
        $this->assertSame(0, $over['quota']['remaining_bytes']);
        $this->assertSame(0, $over['quota']['remaining_temp_bytes']);
    }

    public function test_top_twenty_folder_breakdown_retains_exact_remaining_totals(): void
    {
        for ($i = 1; $i <= 23; $i++) {
            $folder = Directory::factory()->forUser($this->owner)->create();
            $this->file(['directory_id' => $folder->id, 'size' => $i]);
        }
        $result = $this->usage();
        $this->assertCount(20, $result['folders']['rows']);
        $this->assertSame(3, $result['folders']['remaining_groups']);
        $this->assertSame(6, $result['folders']['remaining_bytes']);
        $this->assertSame(276, $result['quota']['file_bytes']);
        $this->assertSame(23, $result['folders']['rows'][0]['bytes']);
    }
}
