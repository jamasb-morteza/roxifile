<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkFileManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_rename_updates_only_expected_names_and_preserves_original_identity(): void
    {
        $owner = User::factory()->create();
        $first = File::factory()->create(['user_id' => $owner->id, 'name' => 'first.txt']);
        $second = File::factory()->create(['user_id' => $owner->id, 'name' => 'second.txt']);
        $this->actingAs($owner)->postJson('/files/bulk/rename', ['entries' => [
            ['id' => $first->id, 'expected_name' => 'first.txt', 'name' => 'New 01.txt'],
            ['id' => $second->id, 'expected_name' => 'second.txt', 'name' => 'New 02.txt'],
        ]])->assertOk()->assertExactJson(['renamed' => 2]);
        $this->assertSame('New 01.txt', $first->fresh()->name);
        $this->assertSame('New 02.txt', $second->fresh()->name);
        $this->assertSame($first->uuid, $first->fresh()->uuid);
        $this->assertSame($first->original_name, $first->fresh()->original_name);
    }

    public function test_bulk_rename_is_atomic_when_a_file_changed_or_name_is_invalid(): void
    {
        $owner = User::factory()->create();
        $first = File::factory()->create(['user_id' => $owner->id, 'name' => 'one.txt']);
        $second = File::factory()->create(['user_id' => $owner->id, 'name' => 'two.txt']);
        $this->actingAs($owner);
        foreach ([
            ['id' => $second->id, 'expected_name' => 'stale.txt', 'name' => 'changed.txt'],
            ['id' => $second->id, 'expected_name' => 'two.txt', 'name' => '../changed.txt'],
            ['id' => $second->id, 'expected_name' => 'two.txt', 'name' => "bad\x01name"],
            ['id' => $second->id, 'expected_name' => 'two.txt', 'name' => 'bad\\name'],
        ] as $invalid) {
            $this->postJson('/files/bulk/rename', ['entries' => [
                ['id' => $first->id, 'expected_name' => 'one.txt', 'name' => 'changed.txt'],
                $invalid,
            ]])->assertUnprocessable()->assertJsonValidationErrors('entries');
            $this->assertSame('one.txt', $first->fresh()->name);
            $this->assertSame('two.txt', $second->fresh()->name);
        }
    }

    public function test_bulk_rename_rejects_foreign_trashed_and_protected_files_without_partial_changes(): void
    {
        $owner = User::factory()->create();
        $first = File::factory()->create(['user_id' => $owner->id, 'name' => 'one.txt']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents_and_metadata']);
        $foreign = File::factory()->create(['name' => 'opaque']);
        $trashed = File::factory()->trashed()->create(['user_id' => $owner->id, 'name' => 'opaque']);
        $protected = File::factory()->create(['user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'name' => 'opaque']);
        $this->actingAs($owner);
        foreach ([$foreign, $trashed, $protected] as $unavailable) {
            $this->postJson('/files/bulk/rename', ['entries' => [
                ['id' => $first->id, 'expected_name' => 'one.txt', 'name' => 'changed.txt'],
                ['id' => $unavailable->id, 'expected_name' => 'opaque', 'name' => 'changed.txt'],
            ]])->assertUnprocessable();
            $this->assertSame('one.txt', $first->fresh()->name);
            $this->assertSame('opaque', $unavailable->fresh()->name);
        }
    }

    public function test_bulk_move_skips_trashed_files_and_does_not_accept_ambiguous_destinations(): void
    {
        $owner = User::factory()->create();
        $folder = Directory::factory()->create(['user_id' => $owner->id]);
        $live = File::factory()->create(['user_id' => $owner->id]);
        $trash = File::factory()->trashed()->create(['user_id' => $owner->id]);
        $this->actingAs($owner);
        $this->postJson('/files/bulk/move', ['file_ids' => [$live->id]])->assertUnprocessable();
        $this->postJson('/files/bulk/move', ['file_ids' => [$live->id, $live->id], 'directory_id' => $folder->id])->assertUnprocessable();
        $this->postJson('/files/bulk/move', ['file_ids' => [$live->id, $trash->id], 'directory_id' => $folder->id])
            ->assertOk()->assertExactJson(['moved' => 1]);
        $this->assertSame($folder->id, $live->fresh()->directory_id);
        $this->assertNull($trash->fresh()->directory_id);
        $this->postJson('/files/bulk/move', ['file_ids' => [$live->id], 'directory_id' => null])->assertOk();
        $this->assertNull($live->fresh()->directory_id);
    }

    public function test_bulk_rename_requires_authentication_and_distinct_ids(): void
    {
        $this->postJson('/files/bulk/rename', ['entries' => []])->assertUnauthorized();
        $owner = User::factory()->create();
        $file = File::factory()->create(['user_id' => $owner->id, 'name' => 'a']);
        $entry = ['id' => $file->id, 'name' => 'b', 'expected_name' => 'a'];
        $this->actingAs($owner)->postJson('/files/bulk/rename', ['entries' => [$entry, $entry]])->assertUnprocessable();
        $this->assertSame('a', $file->fresh()->name);
    }
}
