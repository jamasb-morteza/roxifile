<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FileVersionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
    }

    private function stored(int $message, array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id,
            'telegram_connection_id' => $this->connection->id,
            'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_chat_id' => $this->connection->chat_id,
            'telegram_message_id' => $message,
            'checksum' => hash('sha256', (string) $message),
            ...$attributes,
        ]);
    }

    private function change(File $anchor, File $target, int $revision, ?int $head, string $operation = 'append'): TestResponse
    {
        return $this->postJson('/files/'.$anchor->id.'/versions', [
            'file_id' => $target->id, 'expected_revision' => $revision,
            'expected_current_file_id' => $head, 'operation' => $operation,
        ]);
    }

    public function test_link_and_restore_preserve_remote_identity_and_reject_stale_revisions(): void
    {
        $first = $this->stored(10);
        $second = $this->stored(11);
        $third = $this->stored(12);
        $before = [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()];
        $this->actingAs($this->owner)->getJson('/files/'.$first->id.'/versions')
            ->assertOk()->assertJsonPath('revision', 0)->assertJsonPath('current_file_id', $first->id)
            ->assertJsonPath('versions.0.version', 1)->assertJsonCount(2, 'candidates');
        $this->change($first, $second, 0, $first->id)->assertOk()
            ->assertJsonPath('revision', 1)->assertJsonPath('current_file_id', $second->id)
            ->assertJsonPath('versions.1.version', 2);
        $this->change($first, $third, 0, $first->id)->assertConflict();
        $this->change($first, $third, 1, $second->id)->assertOk()
            ->assertJsonPath('revision', 2)->assertJsonPath('versions.2.version', 3);
        $this->change($third, $first, 2, $third->id, 'restore')->assertOk()
            ->assertJsonPath('revision', 3)->assertJsonPath('current_file_id', $first->id)->assertJsonCount(3, 'versions');
        $this->change($first, $third, 0, $first->id, 'restore')->assertConflict();
        $this->assertSame($before, [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()]);
        $this->assertDatabaseCount('files', 3);
        $this->assertDatabaseCount('file_version_members', 3);
        $this->assertDatabaseCount('file_operations', 0);
        $listing = collect($this->getJson('/files')->assertOk()->json('files.data'))->keyBy('id');
        $this->assertSame(['version' => 1, 'current' => true], $listing[$first->id]['version_info']);
        $this->assertSame(['version' => 2, 'current' => false], $listing[$second->id]['version_info']);
        $this->assertSame(['version' => 3, 'current' => false], $listing[$third->id]['version_info']);

    }

    public function test_foreign_pending_encrypted_duplicate_remote_and_already_grouped_files_are_rejected(): void
    {
        $first = $this->stored(20);
        $valid = $this->stored(21);
        $foreign = File::factory()->uploaded()->create();
        $pending = $this->stored(22, ['status' => 'pending']);
        $encrypted = $this->stored(23, ['encryption_header' => 'fixture']);
        $sameRemote = $this->stored(20);
        $other = $this->stored(24);
        $otherVersion = $this->stored(25);
        $this->actingAs($this->owner);
        $this->getJson('/files/'.$foreign->id.'/versions')->assertForbidden();
        $this->change($first, $foreign, 0, $first->id)->assertNotFound();
        foreach ([$pending, $encrypted, $sameRemote, $first] as $target) {
            $this->change($first, $target, 0, $first->id)->assertUnprocessable();
        }
        $this->assertDatabaseCount('file_version_groups', 0);
        $this->change($other, $otherVersion, 0, $other->id)->assertOk();
        $this->change($first, $otherVersion, 0, $first->id)->assertUnprocessable();
        $this->change($first, $valid, 0, $first->id)->assertOk();
        $this->change($valid, $otherVersion, 1, $valid->id, 'restore')->assertUnprocessable();
        $this->assertDatabaseCount('file_version_groups', 2);
    }

    public function test_trash_and_purge_do_not_redirect_the_current_version_or_reuse_numbers(): void
    {
        $first = $this->stored(30);
        $second = $this->stored(31);
        $third = $this->stored(32);
        $this->actingAs($this->owner);
        $this->change($first, $second, 0, $first->id)->assertOk();
        $second->delete();
        $this->getJson('/files/'.$first->id.'/versions')->assertOk()
            ->assertJsonPath('current_file_id', $second->id)->assertJsonPath('versions.1.available', false)
            ->assertJsonPath('versions.1.trashed', true);
        $this->change($first, $second, 1, $second->id, 'restore')->assertNotFound();
        $second->forceDelete();
        $this->getJson('/files/'.$first->id.'/versions')->assertOk()
            ->assertJsonPath('current_file_id', null)->assertJsonCount(1, 'versions');
        $this->change($first, $first, 1, $second->id, 'restore')->assertConflict();
        $this->change($first, $first, 1, null, 'restore')->assertOk()->assertJsonPath('revision', 2);
        $this->change($first, $third, 2, $first->id)->assertOk()->assertJsonPath('versions.1.version', 3);
    }

    public function test_existing_file_share_stays_pinned_and_does_not_authorize_new_version(): void
    {
        $first = $this->stored(50, ['name' => 'original.txt']);
        $second = $this->stored(51, ['name' => 'replacement.txt']);
        $this->actingAs($this->owner);
        $share = $this->postJson('/shares', [
            'name' => 'Pinned document', 'kind' => 'files', 'file_ids' => [$first->id], 'audience' => 'link', 'permission' => 'downloader',
        ])->assertCreated()->json('share');
        $this->change($first, $second, 0, $first->id)->assertOk();
        $this->assertDatabaseHas('file_share_items', ['file_share_id' => $share['id'], 'file_id' => $first->id]);
        $this->assertDatabaseMissing('file_share_items', ['file_share_id' => $share['id'], 'file_id' => $second->id]);
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->get($share['url'])->assertOk()->assertSee('original.txt')->assertDontSee('replacement.txt');
        $this->postJson($share['url'].'/files/'.$second->id.'/prepare')->assertNotFound();
        $this->getJson('/files/'.$first->id.'/versions')->assertUnauthorized();
    }

    public function test_guest_and_protected_metadata_cannot_open_history(): void
    {
        $first = $this->stored(40);
        $this->getJson('/files/'.$first->id.'/versions')->assertUnauthorized();
        $this->connection->update(['encryption_mode' => 'contents_and_metadata']);
        $this->actingAs($this->owner)->getJson('/files/'.$first->id.'/versions')->assertUnprocessable();
        $this->assertDatabaseCount('file_version_groups', 0);
    }
}
