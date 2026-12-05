<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportDirectoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_reuses_live_folders_and_creates_missing_ancestors_under_selected_parent(): void
    {
        $owner = User::factory()->create();
        $parent = Directory::factory()->forUser($owner)->create(['name' => 'Destination', 'path' => 'Destination']);
        $root = Directory::factory()->forUser($owner)->create(['name' => 'Photos', 'path' => 'Destination/Photos', 'parent_id' => $parent->id]);
        $this->actingAs($owner);
        $payload = ['parent_id' => $parent->id, 'paths' => ['Photos/2026/Empty', 'Photos/2025', 'Photos']];
        $response = $this->postJson('/directories/import', $payload)->assertOk();
        $directories = collect($response->json('directories'))->keyBy('path');
        $this->assertSame($root->id, $directories['Photos']['id']);
        $this->assertDatabaseHas('directories', ['id' => $directories['Photos/2026/Empty']['id'], 'path' => 'Destination/Photos/2026/Empty', 'user_id' => $owner->id]);
        $this->assertDatabaseCount('directories', 5);
        $this->postJson('/directories/import', $payload)->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('directories', 5);
    }

    public function test_invalid_paths_never_partially_create_a_tree(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        foreach (['/absolute', 'folder/../outside', 'folder//other', 'folder/./other', 'folder/ bad', 'folder\\other', 'folder/'.str_repeat('x', 129), implode('/', array_fill(0, 17, 'x'))] as $path) {
            $this->postJson('/directories/import', ['parent_id' => null, 'paths' => ['valid/sub', $path]])
                ->assertUnprocessable()->assertJsonValidationErrors('paths');
            $this->assertDatabaseCount('directories', 0);
        }
    }

    public function test_import_cannot_write_into_foreign_trashed_or_purging_parents(): void
    {
        $owner = User::factory()->create();
        $foreign = Directory::factory()->create();
        $trash = Directory::factory()->forUser($owner)->create(['deleted_at' => now()]);
        $purging = Directory::factory()->forUser($owner)->create();
        $purging->forceFill(['purging' => true])->save();
        $this->actingAs($owner);
        foreach ([$foreign, $trash, $purging] as $parent) {
            $this->postJson('/directories/import', ['parent_id' => $parent->id, 'paths' => ['private/sub']])->assertNotFound();
        }
        $this->assertDatabaseMissing('directories', ['name' => 'private']);
    }

    public function test_expanded_absolute_path_is_bounded_and_transaction_rolls_back(): void
    {
        $owner = User::factory()->create();
        $root = Directory::factory()->forUser($owner)->create(['name' => str_repeat('x', 120)]);
        $parent = Directory::factory()->forParent($root)->create(['name' => str_repeat('y', 124)]);
        $this->actingAs($owner)->postJson('/directories/import', ['parent_id' => $parent->id, 'paths' => ['a', 'z/'.str_repeat('b', 20)]])
            ->assertUnprocessable()->assertJsonValidationErrors('paths');
        $this->assertDatabaseCount('directories', 2);
    }

    public function test_stale_archive_account_scope_cannot_create_root_folders_for_another_session(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $scope = app(OfflineScope::class)->forUser($owner)['account'];
        $payload = ['parent_id' => null, 'paths' => ['Archive/Extracted']];
        $this->actingAs($other)->postJson('/directories/import', $payload, ['X-Roxifile-Offline-Scope' => $scope])
            ->assertConflict();
        $this->assertDatabaseCount('directories', 0);
        $this->actingAs($owner)->postJson('/directories/import', $payload, ['X-Roxifile-Offline-Scope' => $scope])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('directories', 2);
        $this->assertDatabaseHas('directories', ['user_id' => $owner->id, 'path' => 'Archive/Extracted']);
    }

    public function test_guest_cannot_import_directories(): void
    {
        $this->postJson('/directories/import', ['parent_id' => null, 'paths' => ['folder']])->assertUnauthorized();
    }
}
