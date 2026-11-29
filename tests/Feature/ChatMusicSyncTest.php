<?php

namespace Tests\Feature;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MusicDiscoveryCapability;
use App\Domains\Telegram\Runtime\MusicMessageReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $track = fn ($id) => ['telegram_message_id' => $id, 'name' => "Song {$id}.mp3", 'mime_type' => 'audio/mpeg', 'size' => 10, 'details' => ['title' => 'Song']];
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
        $this->getJson("/media/chat-playlists/{$id}/tracks")->assertOk()->assertJsonCount(3, 'tracks')->assertJsonPath('tracks.0.name', 'Song 12.mp3');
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

    public function test_music_reader_excludes_voice_and_other_peers(): void
    {
        $reader = new MusicMessageReader;
        $message = ['id' => 10, 'peer_id' => 1, 'media' => ['document' => ['mime_type' => 'audio/mpeg', 'size' => 100, 'attributes' => [['_' => 'documentAttributeAudio', 'title' => 'Song', 'performer' => 'Artist', 'duration' => 30]]]]];
        $this->assertSame('Artist', $reader->track($message, 1, fn ($id) => $id)['details']['artist']);
        $this->assertNull($reader->track($message, 2, fn ($id) => $id));
        $message['media']['document']['attributes'][0]['voice'] = true;
        $this->assertNull($reader->track($message, 1, fn ($id) => $id));
    }
}
