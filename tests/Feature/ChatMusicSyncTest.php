<?php

namespace Tests\Feature;

use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MusicDiscoveryCapability;
use App\Domains\Telegram\Runtime\MusicMessageReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ChatMusicSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_playlist_sync_paginates_and_streams_without_creating_files(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        $track = fn ($id) => ['telegram_message_id' => $id, 'name' => "Song {$id}.mp3", 'mime_type' => 'audio/mpeg', 'size' => 10, 'published_at' => 1500000000, 'details' => ['title' => 'Song']];
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [$track(10)], 'latest' => 10, 'next_offset' => 10, 'complete' => false]),
            '*/search/10/0' => Http::response(['tracks' => [$track(5)], 'latest' => 5, 'next_offset' => 5, 'complete' => true]),
            '*/search/0/10' => Http::response(['tracks' => [$track(12)], 'latest' => 12, 'next_offset' => 12, 'complete' => true]),
            '*/tracks/10' => Http::response('abc', 206, ['Content-Type' => 'audio/mpeg', 'Content-Range' => 'bytes 0-2/10', 'Accept-Ranges' => 'bytes']),
        ]);
        $this->actingAs($user);
        $data = ['account_id' => $account->id, 'chat_id' => (string) $chat];
        $id = $this->postJson('/media/chat-playlists', $data)->assertCreated()->json('id');
        $this->postJson('/media/chat-playlists', $data)->assertCreated()->assertJsonPath('id', $id);
        $this->postJson("/media/chat-playlists/{$id}/sync")->assertOk()->assertExactJson(['complete' => false, 'count' => 1]);
        $this->postJson("/media/chat-playlists/{$id}/sync")->assertOk()->assertExactJson(['complete' => true, 'count' => 2]);
        $this->postJson("/media/chat-playlists/{$id}/sync")->assertOk()->assertExactJson(['complete' => true, 'count' => 3]);
        $this->getJson("/media/chat-playlists/{$id}/tracks")->assertOk()->assertJsonCount(3, 'tracks')->assertJsonPath('tracks.0.name', 'Song 12.mp3')->assertJsonPath('tracks.0.published_at', 1500000000)->assertJsonPath('complete', true);
        $this->withoutVite()->get('/media')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('playlists.0.id', $id)->where('playlists.0.media_source_id', DB::table('media_sources')->value('id'))->etc());
        $this->patchJson("/media/playlists/{$id}", ['smart_rules' => ['favorite_only' => true]])->assertUnprocessable();
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('media_playlist_tracks', 3);
        $trackId = DB::table('media_tracks')->where('telegram_message_id', 10)->value('id');
        $this->get("/media/chat-tracks/{$trackId}/stream", ['Range' => 'bytes=0-2'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-2/10');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/tracks/10') && $r->hasHeader('Range', 'bytes=0-2') && MusicDiscoveryCapability::matches($account->id, $user->id, (int) $r->header('X-Roxi-Music-Expires')[0], $r->header('X-Roxi-Music-Capability')[0], "stream:{$chat}:10"));
        $this->actingAs(User::factory()->create())->getJson("/media/chat-tracks/{$trackId}/stream")->assertNotFound();
        $this->postJson("/media/chat-playlists/{$id}/sync")->assertNotFound();
        $this->actingAs($user);
        $connection->update(['status' => 'disabled']);
        $this->getJson("/media/chat-tracks/{$trackId}/stream")->assertNotFound();
        $this->getJson("/media/chat-playlists/{$id}/tracks")->assertNotFound();
        $this->deleteJson("/media/playlists/{$id}")->assertNoContent();
        $this->assertDatabaseCount('media_sources', 0);
        $this->assertDatabaseCount('media_tracks', 0);
        $this->assertDatabaseCount('media_playlist_tracks', 0);
    }

    public function test_chat_tracks_can_be_linked_to_manual_playlists_without_copying_files(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [['telegram_message_id' => 10, 'name' => 'Song.mp3', 'mime_type' => 'audio/mpeg', 'size' => 3, 'details' => []]], 'latest' => 10, 'next_offset' => 10, 'complete' => true]),
            '*/tracks/10' => Http::response('abc', 200, ['Content-Type' => 'audio/mpeg', 'Content-Length' => '3']),
        ]);
        $this->actingAs($user);
        $source = $this->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson("/media/chat-playlists/{$source}/sync")->assertOk();
        $track = DB::table('media_tracks')->value('id');
        $manual = $this->postJson('/media/playlists', ['name' => 'Mix'])->assertCreated()->json('id');
        $smart = $this->postJson('/media/playlists', ['name' => 'Smart', 'smart_rules' => ['favorite_only' => true]])->assertCreated()->json('id');
        $path = "/media/playlists/{$manual}/chat-tracks/{$track}";
        $this->postJson($path)->assertNoContent();
        $this->postJson($path)->assertNoContent();
        $this->postJson("/media/playlists/{$source}/chat-tracks/{$track}")->assertUnprocessable();
        $this->postJson("/media/playlists/{$smart}/chat-tracks/{$track}")->assertUnprocessable();
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('media_tracks', 1);
        $this->assertDatabaseCount('media_playlist_tracks', 2);
        $this->withoutVite()->get('/media')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('playlists.0.track_count', 1)->where('playlists.1.track_count', 1)
            ->where('playlists.1.chat_track_ids', [$track])->where('chatTracks.0.id', $track)->etc());
        $this->actingAs(User::factory()->create())->postJson($path)->assertNotFound();
        $this->actingAs($user)->deleteJson("/media/playlists/{$source}")->assertNoContent();
        $this->get("/media/chat-tracks/{$track}/stream")->assertOk()->assertHeader('Content-Type', 'audio/mpeg')->assertHeader('Content-Length', '3');
        $restored = $this->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->assertDatabaseHas('media_playlist_tracks', ['media_playlist_id' => $restored, 'media_track_id' => $track]);
        $this->deleteJson($path)->assertNoContent();
        $this->assertDatabaseMissing('media_playlist_tracks', ['media_playlist_id' => $manual, 'media_track_id' => $track]);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_chat_music_pagination_search_focus_and_full_queue(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        $source = DB::table('media_sources')->insertGetId(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'chat_id' => $chat, 'name' => 'Music', 'history_complete' => true]);
        $playlist = DB::table('media_playlists')->insertGetId(['user_id' => $user->id, 'media_source_id' => $source, 'name' => 'Music', 'file_ids' => '[]']);
        for ($i = 1; $i <= 123; $i++) {
            DB::table('media_tracks')->insert(['media_source_id' => $source, 'telegram_message_id' => $i, 'name' => "Song {$i}.mp3", 'mime_type' => 'audio/mpeg', 'size' => 3, 'details' => json_encode(['title' => $i % 2 === 0 ? 'Dance' : 'Rock', 'artist' => $i === 2 ? '100%_artist' : 'Artist'])]);
        }
        $path = "/media/chat-playlists/{$playlist}";
        $this->actingAs($user)->getJson($path.'/tracks')->assertOk()->assertJsonCount(50, 'tracks')->assertJsonPath('total', 123)->assertJsonPath('page', 1)->assertJsonPath('last_page', 3)->assertJsonPath('tracks.0.name', 'Song 123.mp3');
        $this->getJson($path.'/tracks?page=2&per_page=20')->assertOk()->assertJsonCount(20, 'tracks')->assertJsonPath('tracks.0.name', 'Song 103.mp3')->assertJsonPath('last_page', 7);
        $this->getJson($path.'/tracks?page=999&per_page=50')->assertOk()->assertJsonCount(23, 'tracks')->assertJsonPath('page', 3);
        foreach ([10, 20, 30, 40, 50, 100, 500] as $size) {
            $this->getJson($path.'/tracks?per_page='.$size)->assertOk()->assertJsonCount(min($size, 123), 'tracks');
        }
        $this->getJson($path.'/tracks?per_page=1000')->assertUnprocessable();
        $this->getJson($path.'/tracks?search=DANCE&per_page=10')->assertOk()->assertJsonPath('count', 123)->assertJsonPath('total', 61)->assertJsonCount(10, 'tracks');
        $this->getJson($path.'/tracks?search='.urlencode('100%_artist'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('tracks.0.name', 'Song 2.mp3');
        $track = DB::table('media_tracks')->where('telegram_message_id', 2)->value('id');
        $this->getJson($path.'/tracks?focus_id='.$track.'&per_page=10')->assertOk()->assertJsonPath('page', 13);
        $this->getJson($path.'/queue?search=DANCE')->assertOk()->assertJsonCount(61, 'queue')->assertJsonPath('queue.0.1', 'Song 122.mp3')->assertJsonPath('queue.0.3', 'Dance');
        $this->actingAs(User::factory()->create())->getJson($path.'/queue')->assertNotFound();
    }

    public function test_music_reader_excludes_voice_and_other_peers(): void
    {
        $reader = new MusicMessageReader;
        $message = ['id' => 10, 'peer_id' => 1, 'media' => ['document' => ['mime_type' => 'audio/mpeg', 'size' => 100, 'attributes' => [['_' => 'documentAttributeAudio', 'title' => 'Song', 'performer' => 'Artist', 'duration' => 30]]]]];
        $this->assertSame('Artist', $reader->track($message, 1, fn ($id) => $id)['details']['artist']);
        $this->assertNull($reader->track($message, 2, fn ($id) => $id));
        $message['media']['document']['attributes'][0]['voice'] = true;
        $this->assertNull($reader->track($message, 1, fn ($id) => $id));
    }

    public function test_history_advances_even_through_pages_without_audio(): void
    {
        $reader = new MusicMessageReader;
        $rpc = function ($method, $args) {
            $this->assertSame('messages.getHistory', $method);

            return ['messages' => match ($args['offset_id']) {
                0 => [['id' => 10, 'peer_id' => 1], ['id' => 9, 'peer_id' => 1]],
                9 => [['id' => 8, 'peer_id' => 1, 'date' => 1500000000, 'media' => ['document' => ['mime_type' => 'audio/mpeg', 'size' => 100, 'attributes' => []]]]],
                default => [],
            }];
        };
        $page = $reader->search(1, 0, 0, $rpc, fn ($id) => $id);
        $this->assertSame([], $page['tracks']);
        $this->assertSame(9, $page['next_offset']);
        $this->assertFalse($page['complete']);
        $page = $reader->search(1, 9, 0, $rpc, fn ($id) => $id);
        $this->assertSame(1500000000, $page['tracks'][0]['published_at']);
        $this->assertFalse($page['complete']);
        $this->assertTrue($reader->search(1, 8, 0, $rpc, fn ($id) => $id)['complete']);
        $this->assertTrue($reader->search(1, 9, 8, $rpc, fn ($id) => $id)['complete']);
    }

    public function test_repeated_history_cursor_is_not_marked_complete(): void
    {
        $this->expectException(\RuntimeException::class);
        (new MusicMessageReader)->search(1, 10, 0, fn () => ['messages' => [['id' => 10]]], fn ($id) => $id);
    }

    public function test_chat_track_and_playlist_tags_filter_pages_and_queue_and_drive_smart_playlists(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        $track = fn ($id) => ['telegram_message_id' => $id, 'name' => "Song {$id}.mp3", 'mime_type' => 'audio/mpeg', 'size' => 10, 'details' => ['title' => 'Song']];
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [$track(10), $track(5)], 'latest' => 10, 'next_offset' => 5, 'complete' => true]),
        ]);
        $this->withoutVite()->actingAs($user);
        $playlist = $this->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson("/media/chat-playlists/{$playlist}/sync")->assertOk();
        $trackId = DB::table('media_tracks')->where('telegram_message_id', 5)->value('id');
        $tag = $this->postJson('/tags', ['name' => 'Focus', 'aliases' => ['coding'], 'color' => '#123456'])->assertCreated()->json('tag.id');
        $target = Tag::factory()->forUser($user)->create(['name' => 'Work']);
        $foreign = Tag::factory()->create();

        $this->putJson("/media/chat-tracks/{$trackId}/tags", ['tag_ids' => [$tag]])->assertOk()->assertJsonPath('tags.0.id', $tag);
        $this->putJson("/media/playlists/{$playlist}/tags", ['tag_ids' => [$tag]])->assertOk();
        $this->putJson("/media/chat-tracks/{$trackId}/tags", ['tag_ids' => [$foreign->id]])->assertUnprocessable();
        $this->getJson("/media/chat-playlists/{$playlist}/tracks?tag_id={$tag}")->assertOk()
            ->assertJsonPath('count', 2)->assertJsonPath('total', 1)->assertJsonPath('tracks.0.tags.0.color', '#123456');
        $this->getJson("/media/chat-playlists/{$playlist}/tracks?search=coding")->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/media/chat-playlists/{$playlist}/queue?tag_id={$tag}")->assertOk()->assertJsonCount(1, 'queue')->assertJsonPath('queue.0.0', $trackId);
        $smart = $this->postJson('/media/playlists', ['name' => 'Coding', 'smart_rules' => ['tag_id' => $tag]])->assertCreated()->json('id');
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('playlists.0.tags.0.id', $tag)->where('playlists.1.chat_track_ids', [$trackId])
            ->where('chatTracks.0.tags.0.id', $tag)->etc());
        $this->getJson('/tags')->assertJsonPath('tags.0.chat_tracks_count', 1)->assertJsonPath('tags.0.playlists_count', 1);
        $this->actingAs(User::factory()->create())->putJson("/media/playlists/{$playlist}/tags", ['tag_ids' => []])->assertNotFound();
        $this->putJson("/media/chat-tracks/{$trackId}/tags", ['tag_ids' => []])->assertNotFound();
        $this->actingAs($user)->patchJson('/tags/'.$tag, ['name' => $target->name])->assertOk();
        $this->assertDatabaseHas('media_track_tags', ['media_track_id' => $trackId, 'tag_id' => $target->id]);
        $this->assertDatabaseHas('media_playlist_tags', ['media_playlist_id' => $playlist, 'tag_id' => $target->id]);
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page->where('playlists.1.smart_rules.tag_id', $target->id)->where('playlists.1.chat_track_ids', [$trackId])->etc());
        $connection->update(['status' => 'disabled']);
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page->where('playlists.1.track_count', 0)->etc());
        $this->putJson("/media/chat-tracks/{$trackId}/tags", ['tag_ids' => []])->assertNotFound();
        $this->deleteJson('/tags/'.$target->id)->assertOk();
        $this->assertDatabaseCount('media_track_tags', 0);
        $this->assertDatabaseCount('media_playlist_tags', 0);
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page->where('playlists.1.track_count', 0)->etc());
    }

    public function test_chat_track_favorites_and_ratings_are_persistent_and_owner_scoped(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [['telegram_message_id' => 10, 'name' => 'Song.mp3', 'mime_type' => 'audio/mpeg', 'size' => 3, 'details' => []]], 'latest' => 10, 'next_offset' => 10, 'complete' => true]),
            '*/search/0/10' => Http::response(['tracks' => [], 'latest' => 10, 'next_offset' => 0, 'complete' => true]),
        ]);
        $this->withoutVite()->actingAs($user);
        $playlist = $this->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson("/media/chat-playlists/{$playlist}/sync")->assertOk();
        $track = DB::table('media_tracks')->value('id');
        $path = "/media/chat-tracks/{$track}/preference";
        $this->patchJson($path, ['favorite' => true])->assertOk();
        $this->patchJson($path, ['rating' => 7])->assertOk();
        $this->patchJson($path, ['rating' => 0])->assertUnprocessable();
        $this->patchJson($path, ['rating' => 11])->assertUnprocessable();
        $this->postJson("/media/chat-playlists/{$playlist}/sync")->assertOk();
        $this->getJson("/media/chat-playlists/{$playlist}/tracks")->assertOk()->assertJsonPath('tracks.0.favorite', true)->assertJsonPath('tracks.0.rating', 7);
        $this->postJson('/media/playlists', ['name' => 'Top favorites', 'smart_rules' => ['favorite_only' => true, 'minimum_rating' => 7]])->assertCreated();
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('chatTracks.0.favorite', true)->where('chatTracks.0.rating', 7)
            ->where('playlists.1.chat_track_ids', [$track])->etc());
        $this->actingAs(User::factory()->create())->patchJson($path, ['favorite' => false])->assertNotFound();
        $this->actingAs($user)->patchJson($path, ['rating' => null])->assertOk();
        $this->assertDatabaseHas('media_tracks', ['id' => $track, 'rating' => null, 'favorite' => true]);
        $this->patchJson($path, ['favorite' => false])->assertOk();
        $this->get('/media')->assertInertia(fn (AssertableInertia $page) => $page->has('chatTracks', 0)->where('playlists.1.chat_track_ids', [])->etc());
        $connection->update(['status' => 'disabled']);
        $this->patchJson($path, ['rating' => 10])->assertNotFound();
    }

    public function test_chat_playback_counts_and_time_are_owner_scoped_and_visible_on_dashboard(): void
    {
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $chat = -1000000000123;
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [['telegram_message_id' => 10, 'name' => 'Song.mp3', 'mime_type' => 'audio/mpeg', 'size' => 3, 'details' => []]], 'latest' => 10, 'next_offset' => 10, 'complete' => true]),
        ]);
        $this->withoutVite()->actingAs($user);
        $playlist = $this->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson("/media/chat-playlists/{$playlist}/sync")->assertOk();
        $track = DB::table('media_tracks')->value('id');
        $path = "/media/chat-tracks/{$track}/playback";
        $event = ['event_id' => (string) Str::uuid()];
        $this->postJson($path, [...$event, 'listened_ms' => 12000])->assertNoContent();
        $this->postJson($path, [...$event, 'listened_ms' => 20000])->assertNoContent();
        $this->postJson($path, [...$event, 'listened_ms' => 15000])->assertNoContent();
        $this->getJson("/media/chat-playlists/{$playlist}/tracks")->assertOk()->assertJsonPath('tracks.0.play_count', 1);
        $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('listening.play_count', 1)->where('listening.listened_ms', 20000)->where('listening.unique_tracks', 1)->etc());
        $this->actingAs(User::factory()->create())->postJson($path, $event)->assertNotFound();
        $this->actingAs($user);
        $connection->update(['status' => 'disabled']);
        $this->postJson($path, $event)->assertNotFound();
    }
}
