<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicateFileSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_filter_matches_only_live_owned_plaintext_records_of_same_size_and_hash(): void
    {
        $owner = User::factory()->create();
        $folder = Directory::factory()->forUser($owner)->create();
        $base = ['user_id' => $owner->id, 'status' => 'uploaded', 'size' => 17, 'checksum' => hash('sha256', 'fixture')];
        $first = File::factory()->create($base);
        $second = File::factory()->create([...$base, 'directory_id' => $folder->id]);
        File::factory()->create([...$base, 'size' => 18]);
        File::factory()->create([...$base, 'checksum' => null]);
        File::factory()->create([...$base, 'status' => 'pending']);
        File::factory()->create([...$base, 'deleted_at' => now()]);
        File::factory()->create([...$base, 'user_id' => User::factory()->create()->id]);
        $encrypted = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents']);
        File::factory()->create([...$base, 'telegram_connection_id' => $encrypted->id]);
        File::factory()->create([...$base, 'encryption_header' => 'fixture']);
        $this->actingAs($owner)->getJson('/files?duplicates_only=1&scope=all')
            ->assertOk()->assertJsonPath('files.total', 2)->assertJsonPath('directories', [])
            ->assertJsonFragment(['id' => $first->id])->assertJsonFragment(['id' => $second->id]);
        $this->getJson('/files?duplicates_only=1&directory_id='.$folder->id)
            ->assertOk()->assertJsonPath('files.total', 1)->assertJsonPath('files.data.0.id', $second->id);
        $this->getJson('/files?duplicates_only=1&trash=1')->assertOk()->assertJsonPath('files.total', 0);
    }

    public function test_other_tenants_and_ciphertext_do_not_create_false_duplicates(): void
    {
        $owner = User::factory()->create();
        $base = ['user_id' => $owner->id, 'status' => 'uploaded', 'size' => 17, 'checksum' => hash('sha256', 'fixture')];
        File::factory()->create($base);
        File::factory()->create([...$base, 'user_id' => User::factory()->create()->id]);
        File::factory()->create([...$base, 'encryption_header' => 'fixture']);
        File::factory()->create([...$base, 'deleted_at' => now()]);
        $this->actingAs($owner)->getJson('/files?duplicates_only=1')->assertOk()->assertJsonPath('files.total', 0);
        $this->getJson('/files?duplicates_only=invalid')->assertUnprocessable();
    }
}
