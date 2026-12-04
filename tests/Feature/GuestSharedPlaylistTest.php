<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Actions\ManageSharedPlaylists;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GuestSharedPlaylistTest extends TestCase
{
    use RefreshDatabase;

    private function signOut(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
    }

    public function test_guest_access_and_artwork_are_opt_in_revocable_and_scoped(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);
        $file = File::factory()->uploaded()->create(['user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg', 'size' => 7, 'name' => 'Song.mp3']);
        $source = $this->actingAs($owner)->postJson('/media/playlists', ['name' => 'Mix', 'file_ids' => [$file->id]])->assertCreated()->json('id');
        $settings = ['name' => 'Shared mix', 'visibility' => 'unlisted', 'may_share' => true];
        $share = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, ...$settings])->assertCreated()->json('playlist');
        $token = basename($share['url']);
        $public = '/p/'.$token;
        $cover = $share['url'].'/cover';
        $entry = DB::table('shared_playlist_entries')->value('id');
        $path = 'telegram-download/guest-test';
        Storage::disk('local')->put($path, 'content');
        $file->update(['checksum' => hash('sha256', 'content')]);
        FileOperation::factory()->create(['user_id' => $owner->id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed', 'metadata' => ['downloaded_path' => $path, 'expires_at' => now()->addMinutes(15)->toIso8601String()]]);
        $this->postJson($cover, ['cover' => UploadedFile::fake()->image('cover.png', 900, 600)])->assertNoContent();
        $this->get($cover)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs(User::factory()->create())->deleteJson($cover)->assertForbidden();
        $this->signOut();
        $this->get($public)->assertNotFound();
        $this->get($cover)->assertNotFound();
        $this->postJson($public.'/entries/'.$entry.'/prepare')->assertNotFound();
        $this->actingAs($owner)->putJson($share['url'], [...$settings, 'allow_guests' => true])->assertOk()->assertJsonPath('playlist.allow_guests', true);
        $this->signOut();
        $this->get($public)->assertOk()->assertSee('Song.mp3')->assertSee('og:image')->assertHeader('Referrer-Policy', 'no-referrer');
        $image = $this->get($cover)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $this->assertSame([600, 400], array_slice(getimagesizefromstring($image), 0, 2));
        $entryUrl = $public.'/entries/'.$entry;
        $this->postJson($entryUrl.'/prepare')->assertAccepted()->assertJsonPath('ready', true);
        $this->getJson($entryUrl.'/status')->assertOk()->assertJsonPath('ready', true);
        $this->get($entryUrl.'/stream', ['Range' => 'bytes=0-2'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-2/7');
        $this->getJson($public.'/entries/999999/stream')->assertNotFound();
        $this->actingAs($owner)->putJson($share['url'], [...$settings, 'visibility' => 'private', 'allow_guests' => true])->assertOk()->assertJsonPath('playlist.allow_guests', false);
        $this->signOut();
        $this->get($public)->assertNotFound();
        $this->getJson($entryUrl.'/stream')->assertNotFound();
        $this->get($cover)->assertNotFound();
        $this->actingAs($owner)->deleteJson($cover)->assertNoContent();
        $this->get($cover)->assertNotFound();
    }

    public function test_guest_errors_preserve_security_headers(): void
    {
        $path = '/p/'.str_repeat('a', 64);
        $this->get($path)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->getJson($path.'/entries/1/status')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_guest_unexpected_failures_are_redacted(): void
    {
        $path = '/p/'.str_repeat('a', 64);
        $secret = 'synthetic-private-playlist-exception-detail';
        config(['app.debug' => true]);
        Log::spy();
        $this->mock(ManageSharedPlaylists::class, fn ($mock) => $mock->shouldReceive('resolve')->once()->andThrow(new \RuntimeException($secret)));
        $this->get($path)->assertStatus(500)->assertSee('Sharing operation failed.')->assertDontSee($secret)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        Log::shouldHaveReceived('error')->once()->with('Sharing operation failed.', ['exception_type' => \RuntimeException::class]);
    }

    public function test_guest_expansion_and_contribution_require_explicit_consent(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $conn = TelegramConnection::factory()->connected()->create(['user_id' => $editor->id, 'encryption_mode' => 'none']);
        $file = File::factory()->uploaded()->create(['user_id' => $editor->id, 'telegram_connection_id' => $conn->id, 'telegram_account_id' => $conn->telegram_account_id, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg', 'size' => 7]);
        $source = $this->actingAs($owner)->postJson('/media/playlists', ['name' => 'Source'])->assertCreated()->json('id');
        $settings = ['name' => 'Mix', 'visibility' => 'unlisted', 'may_share' => true];
        $first = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, ...$settings])->assertCreated()->json('playlist.url');
        $second = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, ...$settings, 'allow_guests' => true])->assertCreated()->json('playlist.url');
        foreach ([$first, $second] as $url) {
            $this->postJson($url.'/members', ['email' => $editor->email, 'role' => 'collaborator'])->assertNoContent();
        }
        $source2 = $this->actingAs($editor)->postJson('/media/playlists', ['name' => 'Tracks', 'file_ids' => [$file->id]])->assertCreated()->json('id');
        $data = ['source_playlist_id' => $source2, 'file_ids' => [$file->id], 'chat_track_ids' => [], 'may_share' => true];
        $this->postJson($first.'/entries', $data)->assertNoContent();
        $this->postJson($second.'/entries', $data)->assertUnprocessable();
        $this->postJson($second.'/entries', [...$data, 'may_share_with_guests' => true])->assertNoContent();
        $this->actingAs($owner)->putJson($first, [...$settings, 'allow_guests' => true])->assertUnprocessable();
        $this->postJson($first.'/cover', ['cover' => UploadedFile::fake()->create('cover.svg', 1, 'image/svg+xml')])->assertUnprocessable();
    }
}
