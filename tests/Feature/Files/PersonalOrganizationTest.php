<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PersonalOrganizationTest extends TestCase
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
        $this->actingAs($this->owner);
    }

    private function stored(array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'telegram_connection_id' => $this->connection->id, 'telegram_chat_id' => $this->connection->chat_id,
            ...$attributes,
        ]);
    }

    private function change(string $operation, array $parameters = []): TestResponse
    {
        return $this->postJson('/file-organizer', ['operation' => $operation, ...$parameters]);
    }

    public function test_stars_and_pins_are_independent_idempotent_and_follow_restore_and_rename(): void
    {
        $folder = Directory::factory()->forUser($this->owner)->create();
        $file = $this->stored(['directory_id' => $folder->id]);
        $this->change('star_files', ['file_ids' => [$file->id], 'enabled' => true])->assertOk()->assertJsonPath('organization.starred_file_ids.0', $file->id);
        $this->change('star_files', ['file_ids' => [$file->id], 'enabled' => true])->assertOk();
        $this->change('star_directory', ['directory_id' => $folder->id, 'enabled' => true])->assertOk();
        $this->change('pin_directory', ['directory_id' => $folder->id, 'enabled' => true])->assertOk()->assertJsonPath('organization.pins.0.id', $folder->id);
        $this->assertDatabaseCount('personal_file_marks', 1);
        $this->assertDatabaseCount('personal_directory_marks', 1);
        $this->getJson('/file-organizer')->assertOk()->assertJsonPath('files.data.0.id', $file->id)->assertJsonPath('folders.data.0.id', $folder->id);
        $this->change('star_directory', ['directory_id' => $folder->id, 'enabled' => false])->assertOk()->assertJsonPath('organization.starred_directory_ids', [])->assertJsonPath('organization.pins.0.id', $folder->id);
        $folder->update(['name' => 'Updated', 'path' => 'Updated']);
        $this->getJson('/file-organizer')->assertJsonPath('organization.pins.0.name', 'Updated');
        $this->deleteJson('/directories/'.$folder->id)->assertSuccessful();
        $this->getJson('/file-organizer')->assertJsonPath('organization.pins', [])->assertJsonPath('files.total', 0);
        $this->postJson('/directories/'.$folder->id.'/restore')->assertSuccessful();
        $this->getJson('/file-organizer')->assertJsonPath('organization.pins.0.id', $folder->id)->assertJsonPath('files.total', 1);
        $this->change('pin_directory', ['directory_id' => $folder->id, 'enabled' => false])->assertOk();
        $this->assertDatabaseCount('personal_directory_marks', 0);
        Queue::assertNothingPushed();
    }

    public function test_collection_is_an_independent_reference_list_across_folders_with_no_upload_or_delete(): void
    {
        $first = $this->stored(['directory_id' => Directory::factory()->forUser($this->owner)->create()->id, 'name' => 'first.txt']);
        $second = $this->stored(['directory_id' => Directory::factory()->forUser($this->owner)->create()->id, 'name' => 'second.txt']);
        $before = $first->fresh()->getRawOriginal();
        $id = $this->change('create_collection', ['name' => 'Research', 'file_ids' => [$first->id]])->assertOk()->json('organization.collections.0.id');
        $this->change('add_files', ['collection_id' => $id, 'file_ids' => [$first->id, $second->id]])->assertOk();
        $this->change('add_files', ['collection_id' => $id, 'file_ids' => [$second->id]])->assertOk();
        $this->assertDatabaseCount('personal_file_collection_items', 2);
        $this->getJson('/file-organizer?view=collection&collection_id='.$id)->assertJsonPath('files.total', 2)->assertJsonPath('collection.name', 'Research');
        $this->change('rename_collection', ['collection_id' => $id, 'name' => 'New name'])->assertOk();
        $this->deleteJson('/files/'.$second->id)->assertSuccessful();
        $this->getJson('/file-organizer?view=collection&collection_id='.$id)->assertJsonPath('files.total', 1);
        $this->change('remove_files', ['collection_id' => $id, 'file_ids' => [$second->id]])->assertOk();
        $this->postJson('/files/'.$second->id.'/restore')->assertSuccessful();
        $this->getJson('/file-organizer?view=collection&collection_id='.$id)->assertJsonPath('files.total', 1);
        $this->change('delete_collection', ['collection_id' => $id])->assertOk();
        $this->assertDatabaseCount('personal_file_collection_items', 0);
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);
        $this->assertSame($before, $first->fresh()->getRawOriginal());
        $this->assertDatabaseCount('file_operations', 0);
        Queue::assertNothingPushed();
    }

    public function test_recent_is_bounded_and_clear_does_not_remove_stars(): void
    {
        $first = $this->stored();
        $second = $this->stored();
        $this->change('star_files', ['file_ids' => [$first->id], 'enabled' => true])->assertOk();
        $this->change('record_open', ['file_ids' => [$first->id]])->assertOk();
        $this->travel(1)->seconds();
        $this->change('record_open', ['file_ids' => [$second->id]])->assertOk();
        $this->getJson('/file-organizer?view=recent')->assertJsonPath('files.data.0.id', $second->id)->assertJsonPath('files.total', 2);
        for ($i = 0; $i < 100; $i++) {
            $file = $this->stored();
            DB::table('personal_file_marks')->insert(['user_id' => $this->owner->id, 'file_id' => $file->id, 'opened_at' => now()->subMinutes($i + 1)]);
        }
        $this->change('record_open', ['file_ids' => [$second->id]])->assertOk();
        $this->getJson('/file-organizer?view=recent')->assertJsonPath('files.total', 100);
        $this->change('clear_recent')->assertOk();
        $this->getJson('/file-organizer?view=recent')->assertJsonPath('files.total', 0)->assertJsonPath('organization.starred_file_ids.0', $first->id);
        $this->assertDatabaseCount('personal_file_marks', 1);
    }

    public function test_foreign_protected_pending_and_trashed_ids_cannot_be_added_and_stale_account_is_rejected(): void
    {
        $file = $this->stored();
        $foreign = File::factory()->uploaded()->create();
        $protected = $this->stored(['encryption_header' => 'protected']);
        $pending = $this->stored(['status' => 'pending']);
        $trashed = $this->stored(['deleted_at' => now()]);
        foreach ([$foreign, $protected, $pending, $trashed] as $unavailable) {
            $this->change('star_files', ['file_ids' => [$file->id, $unavailable->id], 'enabled' => true])->assertNotFound();
            $this->change('create_collection', ['name' => 'Atomic', 'file_ids' => [$file->id, $unavailable->id]])->assertNotFound();
        }
        $this->assertDatabaseCount('personal_file_marks', 0);
        $this->assertDatabaseCount('personal_file_collections', 0);
        $id = $this->change('create_collection', ['name' => 'Private'])->assertOk()->json('organization.collections.0.id');
        $scope = app(OfflineScope::class)->forUser($this->owner)['account'];
        $this->actingAs(User::factory()->create());
        $this->getJson('/file-organizer?view=collection&collection_id='.$id)->assertNotFound();
        $this->change('delete_collection', ['collection_id' => $id])->assertNotFound();
        $this->postJson('/file-organizer', ['operation' => 'create_collection', 'name' => 'Wrong account'], ['X-Roxifile-Offline-Scope' => $scope])->assertConflict();
        $this->assertDatabaseCount('personal_file_collections', 1);
        $this->getJson('/file-organizer')->assertJsonPath('organization.collections', []);
        auth()->logout();
        $this->getJson('/file-organizer')->assertUnauthorized();
    }

    public function test_new_organization_references_protect_duplicate_cleanup_and_permanent_file_deletion_cascades(): void
    {
        $checksum = hash('sha256', 'same');
        $first = $this->stored(['checksum' => $checksum, 'size' => 100, 'telegram_message_id' => 1]);
        $second = $this->stored(['checksum' => $checksum, 'size' => 100, 'telegram_message_id' => 2]);
        $this->change('star_files', ['file_ids' => [$first->id], 'enabled' => true])->assertOk();
        $this->change('create_collection', ['name' => 'Important', 'file_ids' => [$second->id]])->assertOk();
        $result = $this->getJson('/files/'.$first->id.'/duplicates')->assertOk()->json();
        $rows = collect($result['files'])->keyBy('id');
        $this->assertContains('favorite', $rows[$first->id]['blockers']);
        $this->assertContains('collection', $rows[$second->id]['blockers']);
        $first->forceDelete();
        $second->forceDelete();
        $this->assertDatabaseCount('personal_file_marks', 0);
        $this->assertDatabaseCount('personal_file_collection_items', 0);
        $this->assertDatabaseCount('personal_file_collections', 1);
    }
}
