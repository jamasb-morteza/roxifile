<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SharedSmartPlaylistTest extends TestCase
{
    use RefreshDatabase;

    public function test_smart_publication_is_a_manual_snapshot_and_excludes_future_matches_and_encrypted_files(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);
        $attributes = ['user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg', 'size' => 7];
        $first = File::factory()->uploaded()->create($attributes);
        $second = File::factory()->uploaded()->create($attributes);
        $encrypted = File::factory()->uploaded()->create([...$attributes, 'encryption_header' => 'ROXIF001']);
        foreach ([$first, $encrypted] as $file) {
            DB::table('media_track_preferences')->insert(['user_id' => $owner->id, 'file_id' => $file->id, 'favorite' => true]);
        }
        $source = $this->actingAs($owner)->postJson('/media/playlists', ['name' => 'Favorites', 'smart_rules' => ['favorite_only' => true]])->assertCreated()->json('id');
        $url = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, 'name' => 'Snapshot', 'visibility' => 'private', 'may_share' => true])->assertCreated()->json('playlist.url');
        $snapshot = DB::table('shared_playlists')->value('source_playlist_id');
        $this->assertNotEquals($source, $snapshot);
        $this->assertNull(DB::table('media_playlists')->where('id', $snapshot)->value('smart_rules'));
        $this->assertDatabaseCount('shared_playlist_entries', 1);
        $this->assertDatabaseHas('shared_playlist_entries', ['source_playlist_id' => $snapshot, 'file_id' => $first->id]);
        DB::table('media_track_preferences')->insert(['user_id' => $owner->id, 'file_id' => $second->id, 'favorite' => true]);
        $this->get($url)->assertInertia(fn ($page) => $page->has('entries', 1)->etc());
        $this->assertDatabaseMissing('shared_playlist_entries', ['file_id' => $second->id]);
        $this->assertDatabaseMissing('shared_playlist_entries', ['file_id' => $encrypted->id]);
    }
}
