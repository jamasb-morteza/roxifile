<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SharedPlaylistListeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_playback_is_scoped_to_the_listener_and_deduplicated(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $listener = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);
        $file = File::factory()->uploaded()->create(['user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id, 'mime_type' => 'audio/mpeg', 'file_type' => 'audio', 'size' => 10]);
        $source = $this->actingAs($owner)->postJson('/media/playlists', ['name' => 'Mix', 'file_ids' => [$file->id]])->assertCreated()->json('id');
        $url = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, 'name' => 'Shared', 'visibility' => 'private', 'may_share' => true])->assertCreated()->json('playlist.url');
        $entry = DB::table('shared_playlist_entries')->value('id');
        $path = $url.'/entries/'.$entry.'/playback';
        $id = (string) Str::uuid();
        $this->actingAs($listener)->postJson($path, ['event_id' => $id, 'listened_ms' => 1000])->assertNotFound();
        $this->actingAs($owner)->postJson($url.'/members', ['email' => $listener->email, 'role' => 'listener'])->assertNoContent();
        foreach ([0, 15000, 8000, 25000] as $ms) {
            $this->actingAs($listener)->postJson($path, ['event_id' => $id, 'listened_ms' => $ms])->assertNoContent();
        }
        $this->assertDatabaseCount('media_playback_events', 1);
        $this->assertDatabaseHas('media_playback_events', ['user_id' => $listener->id, 'file_id' => $file->id, 'listened_ms' => 25000]);
        $this->get('/dashboard')->assertInertia(fn ($page) => $page->where('listening.play_count', 1)->where('listening.listened_ms', 25000)->where('listening.unique_tracks', 1));
        $this->actingAs($owner)->get('/dashboard')->assertInertia(fn ($page) => $page->where('listening.play_count', 0)->where('listening.listened_ms', 0));
        $this->deleteJson($url.'/members/'.$listener->id)->assertNoContent();
        $this->actingAs($listener)->postJson($path, ['event_id' => $id, 'listened_ms' => 30000])->assertNotFound();
    }
}
