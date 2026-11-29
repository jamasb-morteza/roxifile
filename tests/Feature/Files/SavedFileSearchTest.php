<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SavedFileSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_smart_folder_matches_live_files_and_never_copies_or_moves_them(): void
    {
        $user = User::factory()->create();
        $directory = Directory::factory()->forUser($user)->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id]);
        $tag = Tag::factory()->forUser($user)->create();
        $second = Tag::factory()->forUser($user)->create();
        $factory = File::factory()->uploaded()->state(['user_id' => $user->id])->state([
            'directory_id' => $directory->id, 'telegram_connection_id' => $connection->id,
            'file_type' => 'pdf', 'size' => 2048, 'description' => 'Quarterly report',
            'created_at' => '2026-10-15 12:00:00',
        ]);
        $match = $factory->create();
        $match->tags()->attach([$tag->id, $second->id]);
        $wrongSize = $factory->create(['size' => 500]);
        $wrongSize->tags()->attach([$tag->id, $second->id]);
        $wrongTag = $factory->create();
        $wrongTag->tags()->attach($tag);
        $wrongDescription = $factory->create(['description' => 'other']);
        $wrongDescription->tags()->attach([$tag->id, $second->id]);
        $wrongDate = $factory->create(['created_at' => '2026-09-30 12:00:00']);
        $wrongDate->tags()->attach([$tag->id, $second->id]);
        $this->withoutVite()->actingAs($user);
        $payload = ['name' => 'Reports', 'kind' => 'smart_folder', 'filters' => [
            'file_type' => 'pdf', 'tag_ids' => [$tag->id, $second->id], 'tag_mode' => 'all',
            'description' => 'Quarterly', 'min_size' => 1024, 'max_size' => 4096,
            'created_after' => '2026-10-01', 'created_before' => '2026-10-31',
            'telegram_connection_id' => $connection->id, 'directory_id' => $directory->id, 'scope' => 'folder',
        ]];
        $id = $this->postJson('/saved-file-searches', $payload)->assertCreated()->json('view.id');
        $url = '/files?saved_search_id='.$id;
        $this->getJson($url.'&file_type=audio&min_size=999999')->assertOk()
            ->assertJsonPath('files.total', 1)->assertJsonPath('files.data.0.id', $match->id)
            ->assertJsonCount(0, 'directories')->assertJsonPath('active_saved_view.name', 'Reports');
        $new = $factory->create();
        $new->tags()->attach([$tag->id, $second->id]);
        $this->getJson($url)->assertJsonPath('files.total', 2);
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('active_saved_view.id', $id)->has('saved_views', 1)->etc());
        $this->deleteJson('/saved-file-searches/'.$id)->assertNoContent();
        $this->assertDatabaseHas('files', ['id' => $match->id, 'directory_id' => $directory->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('files', ['id' => $new->id, 'directory_id' => $directory->id, 'deleted_at' => null]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_saved_search_is_owner_scoped_and_rejects_invalid_rules(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $tag = Tag::factory()->forUser($foreign)->create();
        $directory = Directory::factory()->forUser($foreign)->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents_and_metadata']);
        $this->actingAs($owner);
        $base = ['name' => 'Search', 'kind' => 'saved_search', 'filters' => []];
        foreach ([
            ['tag_ids' => [$tag->id]], ['directory_id' => $directory->id, 'scope' => 'folder'],
            ['telegram_connection_id' => $protected->id], ['min_size' => 100, 'max_size' => 50],
            ['created_after' => '2026-10-31', 'created_before' => '2026-10-01'],
            ['trash' => true], ['tag_mode' => 'invalid'],
        ] as $filters) {
            $this->postJson('/saved-file-searches', [...$base, 'filters' => $filters])->assertUnprocessable();
        }
        $id = $this->postJson('/saved-file-searches', $base)->assertCreated()->json('view.id');
        $this->postJson('/saved-file-searches', $base)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson('/saved-file-searches/'.$id, [...$base, 'name' => 'Changed', 'filters' => ['q' => 'x']])->assertOk()->assertJsonPath('view.name', 'Changed');
        $this->getJson('/saved-file-searches')->assertJsonCount(1, 'views');
        $this->actingAs($foreign);
        $this->getJson('/saved-file-searches')->assertJsonCount(0, 'views');
        $this->getJson('/files?saved_search_id='.$id)->assertNotFound();
        $this->putJson('/saved-file-searches/'.$id, $base)->assertNotFound();
        $this->deleteJson('/saved-file-searches/'.$id)->assertNotFound();
    }

    public function test_tag_merge_preserves_saved_rules_and_deleted_tag_fails_closed(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->forUser($user)->create(['name' => 'old']);
        $target = Tag::factory()->forUser($user)->create(['name' => 'new']);
        $file = File::factory()->uploaded()->state(['user_id' => $user->id])->create();
        $file->tags()->attach($tag);
        $untagged = File::factory()->uploaded()->state(['user_id' => $user->id])->create();
        $this->actingAs($user);
        $id = $this->postJson('/saved-file-searches', ['name' => 'Excluded', 'kind' => 'smart_folder', 'filters' => ['tag_ids' => [$tag->id], 'tag_mode' => 'none']])->assertCreated()->json('view.id');
        $url = '/files?saved_search_id='.$id;
        $this->getJson($url)->assertJsonPath('files.total', 1)->assertJsonPath('files.data.0.id', $untagged->id);
        $this->patchJson('/tags/'.$tag->id, ['name' => $target->name])->assertOk();
        $this->getJson($url)->assertJsonPath('active_saved_view.filters.tag_ids', [$target->id])->assertJsonPath('files.total', 1);
        $this->deleteJson('/tags/'.$target->id)->assertOk();
        $this->getJson($url)->assertJsonPath('files.total', 0)->assertJsonPath('saved_view_unavailable', true);
    }

    public function test_virtual_views_exclude_private_metadata_and_trash_and_can_scope_to_root(): void
    {
        $user = User::factory()->create();
        $directory = Directory::factory()->forUser($user)->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => 'contents_and_metadata']);
        $root = File::factory()->uploaded()->state(['user_id' => $user->id])->create(['directory_id' => null]);
        File::factory()->uploaded()->state(['user_id' => $user->id])->create(['directory_id' => $directory->id]);
        File::factory()->uploaded()->state(['user_id' => $user->id])->create(['directory_id' => null, 'telegram_connection_id' => $protected->id]);
        File::factory()->uploaded()->state(['user_id' => $user->id])->create(['directory_id' => null])->delete();
        $this->actingAs($user);
        $id = $this->postJson('/saved-file-searches', ['name' => 'Root', 'kind' => 'saved_search', 'filters' => ['scope' => 'folder']])->assertCreated()->json('view.id');
        $this->getJson('/files?saved_search_id='.$id.'&trash=1')->assertJsonPath('files.total', 1)->assertJsonPath('files.data.0.id', $root->id);
        $this->putJson('/saved-file-searches/'.$id, ['name' => 'Root', 'kind' => 'saved_search', 'filters' => ['directory_id' => $directory->id, 'scope' => 'folder']])->assertOk();
        $directory->delete();
        $this->getJson('/files?saved_search_id='.$id)->assertJsonPath('files.total', 0)->assertJsonPath('saved_view_unavailable', true);
    }
}
