<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\SearchFiles;
use App\Domains\Files\Data\SearchFilesData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class TagsSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_tag_crud_endpoints(): void
    {
        $created = $this->actingAs($this->user)->postJson('/tags', ['name' => 'invoices']);
        $created->assertCreated();
        $tagId = $created->json('tag.id') ?? $created->json('id');
        $this->assertNotNull($tagId);

        $this->actingAs($this->user)
            ->patchJson("/tags/{$tagId}", ['name' => 'bills'])
            ->assertOk();

        $this->assertDatabaseHas('tags', ['id' => $tagId, 'name' => 'bills']);

        $this->actingAs($this->user)->deleteJson("/tags/{$tagId}")->assertOk();
        $this->assertSoftDeleted('tags', ['id' => $tagId]);
    }

    public function test_a_deleted_tag_name_can_be_created_again(): void
    {
        $created = $this->actingAs($this->user)->postJson('/tags', ['name' => 'reusable'])->assertCreated();
        $tagId = $created->json('tag.id') ?? $created->json('id');
        $this->deleteJson('/tags/'.$tagId)->assertOk();

        $this->postJson('/tags', ['name' => 'reusable'])->assertCreated();

        $this->getJson('/tags')->assertJsonCount(1, 'tags');
    }

    public function test_renaming_into_an_existing_tag_returns_the_surviving_tag(): void
    {
        $old = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'old']);
        $target = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'target']);
        $file = File::factory()->create(['user_id' => $this->user->id]);
        $file->tags()->attach($old);

        $this->actingAs($this->user)->patchJson('/tags/'.$old->id, ['name' => 'target'])
            ->assertOk()->assertJsonPath('tag.id', $target->id);

        $this->assertSame([$target->id], $file->fresh()->tags->modelKeys());
    }

    public function test_tags_are_scoped_per_user(): void
    {
        $other = User::factory()->create();
        $foreign = Tag::factory()->create(['user_id' => $other->id, 'name' => 'theirs']);

        $this->actingAs($this->user)->getJson('/tags')->assertOk()->assertJsonCount(0, 'tags');

        // The other user's tag cannot be mutated.
        $this->actingAs($this->user)
            ->patchJson("/tags/{$foreign->id}", ['name' => 'mine'])
            ->assertForbidden();
    }

    public function test_bulk_tagging_updates_only_the_selected_owned_files(): void
    {
        $owned = File::factory()->count(2)->create(['user_id' => $this->user->id]);
        $foreign = File::factory()->create();

        $this->actingAs($this->user)->postJson('/files/bulk/tags', [
            'file_ids' => [...$owned->modelKeys(), $foreign->id], 'tags' => ['work', 'work'],
        ])->assertOk()->assertJsonPath('updated', 2);

        foreach ($owned as $file) {
            $this->assertSame(['work'], $file->fresh()->tags->pluck('name')->all());
        }
        $this->assertCount(0, $foreign->fresh()->tags);
    }

    public function test_attach_and_detach_tags_on_a_file(): void
    {
        $file = File::factory()->create(['user_id' => $this->user->id]);

        $attach = $this->actingAs($this->user)->postJson("/files/{$file->id}/tags", [
            'tags' => ['work', 'urgent'],
        ]);

        $attach->assertOk();
        $this->assertSame(['work', 'urgent'], $file->fresh()->tags->pluck('name')->all());

        $tagId = $file->fresh()->tags->firstWhere('name', 'urgent')->id;

        $this->actingAs($this->user)->deleteJson("/files/{$file->id}/tags/{$tagId}")->assertOk();
        $this->assertSame(['work'], $file->fresh()->tags->pluck('name')->all());
    }

    public function test_cross_user_file_cannot_be_tagged(): void
    {
        $other = User::factory()->create();
        $foreign = File::factory()->create(['user_id' => $other->id]);

        $this->actingAs($this->user)
            ->postJson("/files/{$foreign->id}/tags", ['tags' => ['mine']])
            ->assertForbidden();
    }

    public function test_search_text_matches_the_tag_label(): void
    {
        $file = File::factory()->create(['user_id' => $this->user->id, 'name' => 'report.pdf']);
        $tag = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'finance']);
        $file->tags()->attach($tag);

        $this->actingAs($this->user)->get('/files?q=finance')->assertInertia(
            fn (AssertableInertia $page) => $page->has('files.data', 1)->where('files.data.0.name', 'report.pdf'),
        );
    }

    public function test_search_filters_by_name_and_tag(): void
    {
        $invoice = File::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'invoice-january.pdf',
        ]);
        $photo = File::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'holiday.jpg',
        ]);

        $financeTag = Tag::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'finance',
        ]);
        $invoice->tags()->attach($financeTag);

        $search = fn (array $overrides = []): array => app(SearchFiles::class)
            ->handle(
                $this->user,
                new SearchFilesData(
                    q: $overrides['q'] ?? null,
                    fileType: null,
                    mimeType: null,
                    tagIds: $overrides['tag_ids'] ?? [],
                    telegramAccountId: null,
                    telegramConnectionId: null,
                    createdAfter: null,
                    createdBefore: null,
                    directoryId: null,
                    sort: null,
                    direction: null,
                    perPage: 50,
                    trash: false,
                )->toFilters(),
            )
            ->getCollection()
            ->pluck('name')
            ->all();

        $this->assertSame(['invoice-january.pdf'], $search(['q' => 'invoice']));
        $this->assertSame(['invoice-january.pdf'], $search(['tag_ids' => [$financeTag->id]]));
        $this->assertCount(2, $search());
    }

    public function test_tag_organization_metadata_can_be_created_updated_and_cleared(): void
    {
        $metadata = ['color' => '#3b82f6', 'icon' => 'music', 'category' => 'Personal', 'description' => 'Music collection'];

        $created = $this->actingAs($this->user)->postJson('/tags', ['name' => 'music', ...$metadata])->assertCreated();
        $tagId = $created->json('tag.id');
        $created->assertJsonFragment($metadata);
        $this->assertDatabaseHas('tags', ['id' => $tagId, ...$metadata]);

        $this->getJson('/tags')->assertJsonPath('tags.0.color', '#3b82f6')->assertJsonPath('tags.0.category', 'Personal');

        $this->patchJson('/tags/'.$tagId, ['name' => 'music', 'color' => null, 'description' => 'Updated'])
            ->assertOk()->assertJsonPath('tag.color', null)->assertJsonPath('tag.icon', 'music');
        $this->assertDatabaseHas('tags', ['id' => $tagId, 'color' => null, 'description' => 'Updated', 'category' => 'Personal']);
    }

    public function test_invalid_tag_metadata_is_rejected(): void
    {
        $this->actingAs($this->user)->postJson('/tags', [
            'name' => 'invalid',
            'color' => 'url(evil)',
            'icon' => 'unknown',
            'category' => str_repeat('a', 65),
            'description' => str_repeat('a', 501),
        ])->assertUnprocessable()->assertJsonValidationErrors(['color', 'icon', 'category', 'description']);

        $this->assertDatabaseMissing('tags', ['name' => 'invalid']);
    }

    public function test_existing_tag_metadata_survives_attachment_and_merge(): void
    {
        $target = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'target', 'color' => '#123456', 'icon' => 'star']);
        $source = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'source']);
        $file = File::factory()->create(['user_id' => $this->user->id]);
        $file->tags()->attach($source);

        $this->actingAs($this->user)->postJson('/files/'.$file->id.'/tags', ['tags' => ['target']])->assertOk();
        $this->patchJson('/tags/'.$source->id, ['name' => 'target', 'color' => '#ffffff'])
            ->assertOk()->assertJsonPath('tag.id', $target->id)->assertJsonPath('tag.color', '#123456');

        $this->assertSame([$target->id], $file->fresh()->tags->modelKeys());
        $this->assertDatabaseHas('tags', ['id' => $target->id, 'color' => '#123456', 'icon' => 'star']);
    }

    public function test_file_search_supports_any_all_and_none_tag_filters(): void
    {
        $first = Tag::factory()->create(['user_id' => $this->user->id]);
        $second = Tag::factory()->create(['user_id' => $this->user->id]);
        $both = File::factory()->create(['user_id' => $this->user->id]);
        $one = File::factory()->create(['user_id' => $this->user->id]);
        $untagged = File::factory()->create(['user_id' => $this->user->id]);
        $foreign = File::factory()->create();
        $both->tags()->attach([$first->id, $second->id]);
        $one->tags()->attach($first);
        $ids = [$first->id, $second->id, $first->id];

        foreach (['any' => [$both->id, $one->id], 'all' => [$both->id], 'none' => [$untagged->id]] as $mode => $expected) {
            $response = $this->actingAs($this->user)->getJson('/files?'.http_build_query(['tag_ids' => $ids, 'tag_mode' => $mode]))->assertOk();
            $this->assertEqualsCanonicalizing($expected, array_column($response->json('files.data'), 'id'));
        }

        $this->getJson('/files?tag_mode=invalid')->assertUnprocessable()->assertJsonValidationErrors('tag_mode');
    }

    public function test_tag_hierarchy_supports_moving_and_rejects_cycles_and_foreign_parents(): void
    {
        $root = Tag::factory()->create(['user_id' => $this->user->id]);
        $foreign = Tag::factory()->create();
        $child = $this->actingAs($this->user)->postJson('/tags', ['name' => 'child', 'parent_id' => $root->id])
            ->assertCreated()->assertJsonPath('tag.parent_id', $root->id)->json('tag.id');

        $this->patchJson('/tags/'.$root->id, ['name' => $root->name, 'parent_id' => $child])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->patchJson('/tags/'.$child, ['name' => 'child', 'parent_id' => $child])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->postJson('/tags', ['name' => 'foreign-child', 'parent_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->assertDatabaseHas('tags', ['id' => $child, 'parent_id' => $root->id]);
        $this->patchJson('/tags/'.$child, ['name' => 'child', 'parent_id' => null])
            ->assertOk()->assertJsonPath('tag.parent_id', null);
    }

    public function test_deleting_a_parent_promotes_its_children_and_merge_preserves_hierarchy(): void
    {
        $root = Tag::factory()->create(['user_id' => $this->user->id]);
        $source = Tag::factory()->create(['user_id' => $this->user->id, 'parent_id' => $root->id]);
        $child = Tag::factory()->create(['user_id' => $this->user->id, 'parent_id' => $source->id]);
        $target = Tag::factory()->create(['user_id' => $this->user->id, 'parent_id' => $root->id]);

        $this->actingAs($this->user)->patchJson('/tags/'.$source->id, ['name' => $child->name])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->patchJson('/tags/'.$source->id, ['name' => $target->name])->assertOk();
        $this->assertDatabaseHas('tags', ['id' => $child->id, 'parent_id' => $target->id]);
        $this->deleteJson('/tags/'.$target->id)->assertOk();
        $this->assertDatabaseHas('tags', ['id' => $child->id, 'parent_id' => $root->id]);
        $this->deleteJson('/tags/'.$root->id)->assertOk();
        $this->assertDatabaseHas('tags', ['id' => $child->id, 'parent_id' => null]);
    }

    public function test_folder_tags_can_be_set_cleared_and_are_owner_scoped(): void
    {
        $folder = Directory::factory()->create(['user_id' => $this->user->id]);
        $tag = Tag::factory()->create(['user_id' => $this->user->id]);
        $foreign = Tag::factory()->create();
        $foreignFolder = Directory::factory()->create(['user_id' => $foreign->user_id]);

        $this->actingAs($this->user)->putJson('/directories/'.$folder->id.'/tags', ['tag_ids' => [$tag->id]])
            ->assertOk()->assertJsonPath('tags.0.id', $tag->id);
        $this->assertDatabaseHas('directory_tags', ['directory_id' => $folder->id, 'tag_id' => $tag->id]);
        $this->putJson('/directories/'.$folder->id.'/tags', ['tag_ids' => [$foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('tag_ids');
        $this->putJson('/directories/'.$foreignFolder->id.'/tags', ['tag_ids' => [$tag->id]])->assertForbidden();
        $this->assertSame([$tag->id], $folder->fresh()->tags->modelKeys());
        $this->getJson('/tags')->assertJsonPath('tags.0.directories_count', 1);
        $this->putJson('/directories/'.$folder->id.'/tags', ['tag_ids' => []])->assertOk()->assertJsonCount(0, 'tags');
        $this->assertDatabaseMissing('directory_tags', ['directory_id' => $folder->id]);
    }

    public function test_folder_tags_are_filterable_and_survive_tag_merges_in_trash(): void
    {
        $first = Tag::factory()->create(['user_id' => $this->user->id]);
        $second = Tag::factory()->create(['user_id' => $this->user->id]);
        $folder = Directory::factory()->create(['user_id' => $this->user->id]);
        $child = Directory::factory()->create(['user_id' => $this->user->id, 'parent_id' => $folder->id]);
        $empty = Directory::factory()->create(['user_id' => $this->user->id]);
        $folder->tags()->attach([$first->id, $second->id]);
        $child->tags()->attach($first);
        $foreign = Directory::factory()->create();

        foreach (['any' => [$folder->id, $child->id], 'all' => [$folder->id], 'none' => [$empty->id]] as $mode => $expected) {
            $response = $this->actingAs($this->user)->getJson('/files?'.http_build_query(['tag_ids' => [$first->id, $second->id], 'tag_mode' => $mode]))->assertOk();
            $this->assertEqualsCanonicalizing($expected, array_column($response->json('directories'), 'id'));
        }

        $child->delete();
        $this->patchJson('/tags/'.$first->id, ['name' => $second->name])->assertOk();
        $this->assertDatabaseHas('directory_tags', ['directory_id' => $child->id, 'tag_id' => $second->id]);
        $this->deleteJson('/tags/'.$second->id)->assertOk();
        $this->assertDatabaseMissing('directory_tags', ['tag_id' => $second->id]);
    }

    public function test_aliases_resolve_to_the_canonical_tag_and_match_file_search(): void
    {
        $tag = $this->actingAs($this->user)->postJson('/tags', ['name' => 'Development', 'aliases' => ['coding', 'dev']])
            ->assertCreated()->assertJsonPath('tag.aliases', ['coding', 'dev'])->json('tag.id');
        $file = File::factory()->create(['user_id' => $this->user->id]);
        $this->postJson('/files/'.$file->id.'/tags', ['tags' => ['coding', 'dev']])->assertOk();
        $this->assertSame([$tag], $file->fresh()->tags->modelKeys());
        $this->getJson('/files?q=coding')->assertJsonPath('files.total', 1);
        $this->getJson('/tags')->assertJsonCount(1, 'tags');
    }

    public function test_alias_conflicts_are_rejected_and_names_are_owner_scoped(): void
    {
        $tag = $this->actingAs($this->user)->postJson('/tags', ['name' => 'original', 'aliases' => ['alternative']])->assertCreated()->json('tag.id');
        $this->postJson('/tags', ['name' => 'duplicate', 'aliases' => ['alternative']])->assertUnprocessable()->assertJsonValidationErrors('aliases');
        $this->postJson('/tags', ['name' => 'duplicate', 'aliases' => ['original']])->assertUnprocessable()->assertJsonValidationErrors('aliases');
        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/tags', ['name' => 'alternative'])->assertCreated();
        $this->actingAs($this->user)->patchJson('/tags/'.$tag, ['name' => 'original', 'aliases' => []])->assertOk()->assertJsonCount(0, 'tag.aliases');
        $this->assertDatabaseMissing('tag_aliases', ['tag_id' => $tag]);
    }

    public function test_aliases_transfer_on_merge_and_are_removed_on_delete(): void
    {
        $source = $this->actingAs($this->user)->postJson('/tags', ['name' => 'source', 'aliases' => ['alias-source']])->assertCreated()->json('tag.id');
        $target = $this->postJson('/tags', ['name' => 'target', 'aliases' => ['alias-target']])->assertCreated()->json('tag.id');
        $this->patchJson('/tags/'.$source, ['name' => 'target'])->assertOk()->assertJsonPath('tag.aliases', ['alias-source', 'alias-target']);
        $this->deleteJson('/tags/'.$target)->assertOk();
        $this->assertDatabaseMissing('tag_aliases', ['tag_id' => $target]);
    }

    public function test_bulk_replacement_preserves_other_tags_and_only_changes_matching_files(): void
    {
        $source = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'old']);
        $target = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'new']);
        $keep = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'keep']);
        $files = File::factory()->count(3)->create(['user_id' => $this->user->id]);
        $files[0]->tags()->attach([$source->id, $keep->id]);
        $files[1]->tags()->attach([$source->id, $target->id]);
        $files[2]->tags()->attach($keep);
        $this->actingAs($this->user)->patchJson('/tags/'.$source->id, ['name' => 'old', 'aliases' => ['previous']])->assertOk();

        $this->patchJson('/files/bulk/tags', ['file_ids' => $files->modelKeys(), 'tags' => ['previous'], 'replacement_tags' => ['new']])
            ->assertOk()->assertJsonPath('updated', 2);

        $this->assertEqualsCanonicalizing([$keep->id, $target->id], $files[0]->fresh()->tags->modelKeys());
        $this->assertSame([$target->id], $files[1]->fresh()->tags->modelKeys());
        $this->assertSame([$keep->id], $files[2]->fresh()->tags->modelKeys());

        $this->patchJson('/files/bulk/tags', ['file_ids' => $files->modelKeys(), 'tags' => ['new'], 'replacement_tags' => []])
            ->assertOk()->assertJsonPath('updated', 2);
        $this->assertSame([$keep->id], $files[0]->fresh()->tags->modelKeys());
        $this->assertCount(0, $files[1]->fresh()->tags);
        $this->assertDatabaseHas('tags', ['id' => $target->id, 'deleted_at' => null]);
    }

    public function test_bulk_tag_changes_reject_foreign_files_unknown_tags_and_protected_metadata_atomically(): void
    {
        $tag = Tag::factory()->create(['user_id' => $this->user->id, 'name' => 'old']);
        $file = File::factory()->create(['user_id' => $this->user->id]);
        $file->tags()->attach($tag);
        $foreign = File::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->user->id, 'encryption_mode' => 'contents_and_metadata']);
        $protected = File::factory()->create(['user_id' => $this->user->id, 'telegram_connection_id' => $connection->id]);
        $payload = ['file_ids' => [$file->id], 'tags' => ['old'], 'replacement_tags' => []];

        $this->actingAs($this->user)->patchJson('/files/bulk/tags', [...$payload, 'file_ids' => [$file->id, $foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('file_ids');
        $this->patchJson('/files/bulk/tags', [...$payload, 'file_ids' => [$file->id, $protected->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->patchJson('/files/bulk/tags', [...$payload, 'replacement_tags' => ['unknown']])
            ->assertUnprocessable()->assertJsonValidationErrors('replacement_tags');
        $this->patchJson('/files/bulk/tags', [...$payload, 'replacement_tags' => ['old']])
            ->assertUnprocessable()->assertJsonValidationErrors('replacement_tags');
        $this->assertSame([$tag->id], $file->fresh()->tags->modelKeys());
    }
}
