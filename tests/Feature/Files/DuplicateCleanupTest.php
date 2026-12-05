<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DuplicateCleanupTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
    }

    private function stored(int $message, array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            'telegram_message_id' => $message, 'size' => 1024, 'checksum' => hash('sha256', 'duplicate'),
            'name' => 'document-'.$message.'.txt', 'mime_type' => 'text/plain', 'file_type' => 'document',
            ...$attributes,
        ]);
    }

    private function preview(File $file): array
    {
        return $this->getJson('/files/'.$file->id.'/duplicates')->assertOk()->json();
    }

    private function cleanup(File $anchor, File $keep, array $ids, string $fingerprint, bool $confirmed = true): TestResponse
    {
        return $this->postJson('/files/'.$anchor->id.'/duplicates', [
            'keep_id' => $keep->id, 'file_ids' => $ids, 'fingerprint' => $fingerprint, 'confirmed' => $confirmed,
        ]);
    }

    public function test_group_estimate_and_confirmed_trash_preserve_survivor_and_do_not_delete_remote_bytes(): void
    {
        $first = $this->stored(10);
        $second = $this->stored(11);
        $third = $this->stored(12);
        $this->stored(13, ['size' => 1025]);
        $this->stored(14, ['checksum' => null]);
        $this->stored(15, ['deleted_at' => now()]);
        $this->stored(16, ['encryption_header' => 'fixture']);
        $this->actingAs($this->owner);
        $preview = $this->preview($first);
        $this->assertSame(3, $preview['count']);
        $this->assertSame(2048, $preview['potential_bytes']);
        $this->assertSame($first->id, $preview['recommended_keep_id']);
        $this->assertSame([$first->id, $second->id, $third->id], array_column($preview['files'], 'id'));
        $this->cleanup($first, $second, [$first->id, $third->id], $preview['fingerprint'], false)->assertUnprocessable();
        $this->cleanup($first, $second, [$second->id], $preview['fingerprint'])->assertUnprocessable();
        $this->cleanup($first, $second, [$first->id, $third->id], $preview['fingerprint'])->assertOk()
            ->assertExactJson(['trashed' => 2, 'potential_bytes' => 2048, 'freed_bytes' => 0, 'keep_id' => $second->id]);
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($third);
        $this->assertNotSoftDeleted($second);
        $this->assertSame(11, $second->fresh()->telegram_message_id);
        $this->assertDatabaseCount('file_operations', 0);
        Queue::assertNothingPushed();
        $this->postJson('/files/'.$first->id.'/restore')->assertSuccessful();
        $this->assertNotSoftDeleted($first);
    }

    public function test_existing_version_and_share_links_and_playlist_membership_block_cleanup(): void
    {
        $first = $this->stored(20);
        $shared = $this->stored(21);
        $version = $this->stored(22);
        $playlist = $this->stored(23);
        $metadata = $this->stored(24, ['description' => 'Keep these notes']);
        $this->actingAs($this->owner);
        $this->postJson('/shares', [
            'name' => 'Pinned', 'kind' => 'files', 'file_ids' => [$shared->id], 'audience' => 'link', 'permission' => 'downloader',
        ])->assertCreated();
        $this->postJson('/files/'.$first->id.'/versions', [
            'file_id' => $version->id, 'expected_revision' => 0, 'expected_current_file_id' => $first->id, 'operation' => 'append',
        ])->assertOk();
        DB::table('media_playlists')->insert(['user_id' => $this->owner->id, 'name' => 'Keep tracks', 'file_ids' => json_encode([$playlist->id]), 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = $this->preview($first);
        $rows = collect($snapshot['files'])->keyBy('id');
        $this->assertContains('shared', $rows[$shared->id]['blockers']);
        $this->assertContains('version', $rows[$first->id]['blockers']);
        $this->assertContains('version', $rows[$version->id]['blockers']);
        $this->assertContains('playlist', $rows[$playlist->id]['blockers']);
        $this->assertContains('metadata', $rows[$metadata->id]['blockers']);
        $this->assertSame(0, $snapshot['potential_bytes']);
        $this->cleanup($first, $first, [$shared->id], $snapshot['fingerprint'])->assertUnprocessable();
        $this->assertNotSoftDeleted($shared);
        $this->assertDatabaseHas('file_share_items', ['file_id' => $shared->id]);
        $this->assertDatabaseHas('file_version_members', ['file_id' => $version->id]);
    }

    public function test_stale_preview_and_batch_with_invalid_id_are_rejected_without_partial_trash(): void
    {
        $first = $this->stored(30);
        $second = $this->stored(31);
        $third = $this->stored(32);
        $this->actingAs($this->owner);
        $old = $this->preview($first);
        $second->update(['description' => 'new metadata']);
        $this->cleanup($first, $first, [$second->id, $third->id], $old['fingerprint'])->assertConflict();
        $current = $this->preview($first);
        $this->cleanup($first, $first, [$third->id, $second->id], $current['fingerprint'])->assertUnprocessable();
        $this->cleanup($first, $first, [$third->id, 999999], $current['fingerprint'])->assertUnprocessable();
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);
        $this->assertNotSoftDeleted($third);
        $this->assertDatabaseCount('file_operations', 0);
    }

    public function test_same_message_references_even_trashed_and_active_transfers_and_shared_ancestors_are_blocked(): void
    {
        $first = $this->stored(40);
        $alias = $this->stored(41);
        $this->stored(41, ['deleted_at' => now(), 'checksum' => hash('sha256', 'other')]);
        $transferring = $this->stored(42);
        FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $transferring->id, 'operation' => 'download', 'status' => 'pending']);
        $root = Directory::factory()->forUser($this->owner)->create();
        $child = Directory::factory()->forParent($root)->create();
        $shared = $this->stored(43, ['directory_id' => $child->id]);
        $this->actingAs($this->owner);
        $this->postJson('/shares', [
            'name' => 'Folder share', 'kind' => 'folder', 'directory_id' => $root->id, 'audience' => 'link', 'permission' => 'downloader',
        ])->assertCreated();
        $snapshot = $this->preview($first);
        $rows = collect($snapshot['files'])->keyBy('id');
        $this->assertContains('remote_reference', $rows[$alias->id]['blockers']);
        $this->assertContains('transfer', $rows[$transferring->id]['blockers']);
        $this->assertContains('shared_folder', $rows[$shared->id]['blockers']);
        $this->assertFalse($rows[$transferring->id]['can_keep']);
        $this->cleanup($first, $first, [$alias->id], $snapshot['fingerprint'])->assertUnprocessable();
        $this->assertNotSoftDeleted($alias);
    }

    public function test_owner_scope_and_large_groups_fail_closed(): void
    {
        $first = $this->stored(50);
        $second = $this->stored(51);
        $foreign = File::factory()->uploaded()->create(['checksum' => $first->checksum, 'size' => $first->size]);
        $this->getJson('/files/'.$first->id.'/duplicates')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/files/'.$first->id.'/duplicates')->assertForbidden();
        $this->actingAs($this->owner);
        $snapshot = $this->preview($first);
        $this->assertSame(2, $snapshot['count']);
        $this->cleanup($first, $first, [$foreign->id], $snapshot['fingerprint'])->assertUnprocessable();
        for ($i = 100; $i < 199; $i++) {
            $this->stored($i);
        }
        $large = $this->preview($first);
        $this->assertSame(101, $large['count']);
        $this->assertTrue($large['truncated']);
        $this->assertCount(100, $large['files']);
        $this->assertSame(0, $large['potential_bytes']);
        $this->cleanup($first, $first, [$second->id], $large['fingerprint'])->assertUnprocessable();
    }
}
