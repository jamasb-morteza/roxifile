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

    public function test_advanced_conditions_support_or_and_relative_dates_without_leaking_other_users_or_private_files(): void
    {
        $this->travelTo(now()->startOfDay());
        $user = User::factory()->create();
        $tag = Tag::factory()->forUser($user)->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => 'contents_and_metadata']);
        $factory = File::factory()->uploaded()->state(['user_id' => $user->id, 'size' => 1000, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        $pdf = $factory->create(['name' => 'report.PDF']);
        $tagged = $factory->create(['name' => 'music.mp3']);
        $tagged->tags()->attach($tag);
        $small = $factory->create(['name' => 'small.pdf', 'size' => 2]);
        $old = $factory->create(['name' => 'old.pdf', 'updated_at' => now()->subDays(20)]);
        $unmatched = $factory->create(['name' => 'other.zip']);
        $factory->create(['user_id' => User::factory()->create()->id, 'name' => 'foreign.pdf']);
        $factory->create(['telegram_connection_id' => $protected->id, 'name' => 'private.pdf']);
        $factory->create(['name' => 'trashed.pdf'])->delete();

        $this->withoutVite()->actingAs($user);
        $payload = ['name' => 'Advanced', 'kind' => 'smart_folder', 'filters' => [
            'min_size' => 100, 'condition_mode' => 'any',
            'conditions' => [
                ['field' => 'extension', 'operator' => 'equals', 'value' => 'pdf'],
                ['field' => 'tag', 'operator' => 'equals', 'value' => $tag->id],
            ],
        ]];
        $id = $this->postJson('/saved-file-searches', $payload)->assertCreated()->json('view.id');
        $url = '/files?saved_search_id='.$id;
        $this->assertEqualsCanonicalizing([$pdf->id, $tagged->id, $old->id], array_column($this->getJson($url)->assertOk()->json('files.data'), 'id'));
        $payload['filters']['condition_mode'] = 'all';
        $payload['filters']['conditions'] = [
            ['field' => 'extension', 'operator' => 'equals', 'value' => 'pdf'],
            ['field' => 'tagged', 'operator' => 'equals', 'value' => false],
            ['field' => 'updated_at', 'operator' => 'last_days', 'value' => 7],
        ];
        $this->putJson('/saved-file-searches/'.$id, $payload)->assertOk();
        $this->getJson($url)->assertJsonPath('files.total', 1)->assertJsonPath('files.data.0.id', $pdf->id);
        $this->travel(8)->days();
        $this->getJson($url)->assertJsonPath('files.total', 0);
    }

    public function test_advanced_conditions_reject_invalid_values_and_preserve_tag_references_on_merge(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->forUser($user)->create(['name' => 'Old']);
        $target = Tag::factory()->forUser($user)->create(['name' => 'New']);
        $foreignTag = Tag::factory()->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => 'contents_and_metadata']);
        $this->actingAs($user);
        $payload = ['name' => 'Advanced', 'kind' => 'saved_search', 'filters' => ['condition_mode' => 'any']];
        foreach ([
            null,
            ['field' => 'name', 'operator' => 'gte', 'value' => 'x'],
            ['field' => 'size', 'operator' => 'gte', 'value' => -1],
            ['field' => 'created_at', 'operator' => 'after', 'value' => '2026-02-30'],
            ['field' => 'updated_at', 'operator' => 'last_days', 'value' => 0],
            ['field' => 'tagged', 'operator' => 'equals', 'value' => 'false'],
            ['field' => 'tag', 'operator' => 'not_equals', 'value' => $foreignTag->id],
            ['field' => 'telegram_connection_id', 'operator' => 'not_equals', 'value' => $protected->id],
            ['field' => 'user_id', 'operator' => 'equals', 'value' => 1],
        ] as $condition) {
            $this->postJson('/saved-file-searches', [...$payload, 'filters' => [...$payload['filters'], 'conditions' => [$condition]]])->assertUnprocessable();
        }
        $file = File::factory()->uploaded()->state(['user_id' => $user->id])->create(['name' => 'ordinary.txt']);
        $file->tags()->attach($tag);
        $payload['filters']['conditions'] = [
            ['field' => 'tag', 'operator' => 'equals', 'value' => $tag->id],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'literal_%'],
        ];
        $id = $this->postJson('/saved-file-searches', $payload)->assertCreated()->json('view.id');
        $url = '/files?saved_search_id='.$id;
        $this->getJson($url)->assertJsonPath('files.total', 1);
        $this->patchJson('/tags/'.$tag->id, ['name' => $target->name])->assertOk();
        $this->getJson($url)->assertJsonPath('active_saved_view.filters.conditions.0.value', $target->id)->assertJsonPath('files.total', 1);
        $this->deleteJson('/tags/'.$target->id)->assertOk();
        $this->getJson($url)->assertJsonPath('saved_view_unavailable', true)->assertJsonPath('files.total', 0);
    }

    public function test_nested_groups_match_boolean_logic_and_keep_security_boundaries(): void
    {
        $user = User::factory()->create();
        $work = Tag::factory()->forUser($user)->create();
        $projects = Tag::factory()->forUser($user)->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => 'contents_and_metadata']);
        $factory = File::factory()->uploaded()->state(['user_id' => $user->id, 'size' => 5000, 'updated_at' => now()->subDay()]);
        $pdf = $factory->create(['name' => 'work.pdf']);
        $pdf->tags()->attach($work);
        $image = $factory->create(['name' => 'project.png']);
        $image->tags()->attach($projects);
        $wrongType = $factory->create(['name' => 'work.mp3']);
        $wrongType->tags()->attach($work);
        $factory->create(['name' => 'untagged.pdf']);
        $small = $factory->create(['name' => 'small.pdf', 'size' => 10]);
        $small->tags()->attach($work);
        $old = $factory->create(['name' => 'old.pdf', 'updated_at' => now()->subDays(90)]);
        $old->tags()->attach($work);
        $private = $factory->create(['name' => 'private.pdf', 'telegram_connection_id' => $protected->id]);
        $private->tags()->attach($work);
        $trashed = $factory->create(['name' => 'trashed.pdf']);
        $trashed->tags()->attach($work);
        $trashed->delete();
        $foreign = $factory->create(['name' => 'foreign.pdf', 'user_id' => User::factory()->create()->id]);
        $foreign->tags()->attach($work);

        $conditions = [
            ['mode' => 'any', 'conditions' => [
                ['field' => 'tag', 'operator' => 'equals', 'value' => (string) $work->id],
                ['field' => 'tag', 'operator' => 'equals', 'value' => $projects->id],
            ]],
            ['mode' => 'any', 'conditions' => [
                ['field' => 'extension', 'operator' => 'equals', 'value' => 'pdf'],
                ['mode' => 'all', 'conditions' => [
                    ['field' => 'extension', 'operator' => 'equals', 'value' => 'png'],
                    ['field' => 'name', 'operator' => 'contains', 'value' => 'project'],
                ]],
            ]],
            ['field' => 'updated_at', 'operator' => 'last_days', 'value' => 30],
        ];
        $this->withoutVite()->actingAs($user);
        $id = $this->postJson('/saved-file-searches', ['name' => 'Nested', 'kind' => 'smart_folder', 'filters' => [
            'min_size' => 100, 'condition_mode' => 'all', 'conditions' => $conditions,
        ]])->assertCreated()->assertJsonPath('view.filters.conditions.0.conditions.0.value', $work->id)->json('view.id');
        $url = '/files?saved_search_id='.$id;
        $this->assertEqualsCanonicalizing([$pdf->id, $image->id], array_column($this->getJson($url)->assertOk()->json('files.data'), 'id'));

        $this->patchJson('/tags/'.$work->id, ['name' => $projects->name])->assertOk();
        File::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(90)]);
        $this->getJson($url)->assertJsonPath('active_saved_view.filters.conditions.0.conditions.0.value', $projects->id)->assertJsonPath('files.total', 2);
        $this->deleteJson('/tags/'.$projects->id)->assertOk();
        $this->getJson($url)->assertJsonPath('files.total', 0)->assertJsonPath('saved_view_unavailable', true);
    }

    public function test_nested_groups_reject_empty_malformed_excessive_and_foreign_conditions(): void
    {
        $user = User::factory()->create();
        $foreign = Tag::factory()->create();
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => 'contents_and_metadata']);
        $leaf = ['field' => 'extension', 'operator' => 'equals', 'value' => 'pdf'];
        $tooDeep = $leaf;
        for ($i = 0; $i < 4; $i++) {
            $tooDeep = ['mode' => 'any', 'conditions' => [$tooDeep]];
        }
        $this->actingAs($user);
        foreach ([
            ['mode' => 'all', 'conditions' => []],
            ['mode' => 'xor', 'conditions' => [$leaf]],
            ['mode' => 'any', 'conditions' => [$leaf], 'extra' => true],
            ['mode' => 'all', 'conditions' => ['first' => $leaf]],
            ['mode' => 'all', 'conditions' => [null]],
            ['mode' => 'all', 'conditions' => [['field' => 'name', 'operator' => 'gte', 'value' => 'x']]],
            ['mode' => 'any', 'conditions' => [['field' => 'tag', 'operator' => 'not_equals', 'value' => $foreign->id]]],
            ['mode' => 'any', 'conditions' => [['field' => 'telegram_connection_id', 'operator' => 'not_equals', 'value' => $protected->id]]],
            ['mode' => 'all', 'conditions' => array_fill(0, 20, $leaf)],
            $tooDeep,
        ] as $node) {
            $this->postJson('/saved-file-searches', ['name' => 'Invalid', 'kind' => 'smart_folder', 'filters' => ['conditions' => [$node]]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('saved_file_searches', 0);
        $valid = ['mode' => 'all', 'conditions' => array_fill(0, 19, $leaf)];
        $this->postJson('/saved-file-searches', ['name' => 'Valid', 'kind' => 'saved_search', 'filters' => ['conditions' => [$valid]]])->assertCreated();
    }
}
