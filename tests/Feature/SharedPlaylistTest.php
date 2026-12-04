<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SharedPlaylistTest extends TestCase
{
    use RefreshDatabase;

    private function file(User $owner, array $overrides = []): File
    {
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);

        return File::factory()->uploaded()->create([
            'user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id,
            'name' => 'Song.mp3', 'mime_type' => 'audio/mpeg', 'file_type' => 'audio', 'size' => 7, ...$overrides,
        ]);
    }

    private function source(User $owner, array $files = []): int
    {
        return $this->actingAs($owner)->postJson('/media/playlists', ['name' => 'Source', 'file_ids' => $files])->assertCreated()->json('id');
    }

    private function settings(array $overrides = []): array
    {
        return ['name' => 'Shared Mix', 'description' => 'Our music', 'visibility' => 'private', 'may_share' => true, ...$overrides];
    }

    private function publish(User $owner, int $source, array $overrides = []): string
    {
        return $this->actingAs($owner)->postJson('/shared-playlists', ['source_playlist_id' => $source, ...$this->settings($overrides)])->assertCreated()->json('playlist.url');
    }

    private function invite(User $owner, string $url, User $member, string $role): void
    {
        $this->actingAs($owner)->postJson($url.'/members', ['email' => $member->email, 'role' => $role])->assertNoContent();
    }

    private function entry(File $file): int
    {
        return (int) DB::table('shared_playlist_entries')->where('file_id', $file->id)->value('id');
    }

    private function prepared(File $file): void
    {
        $path = 'telegram-download/shared-track-'.$file->id;
        Storage::disk('local')->put($path, 'content');
        $file->update(['checksum' => hash('sha256', 'content')]);
        FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => $path, 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
    }

    public function test_private_playlist_requires_membership_and_track_level_authorization(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $listener = User::factory()->create();
        $outsider = User::factory()->create();
        $file = $this->file($owner);
        $hidden = $this->file($owner, ['name' => 'private-encrypted.mp3', 'encryption_header' => 'cipher']);
        $other = $this->file($owner, ['name' => 'unpublished.mp3']);
        $source = $this->source($owner, [$file->id, $hidden->id]);
        $url = $this->publish($owner, $source);
        $this->prepared($file);
        $id = $this->entry($file);
        $row = DB::table('shared_playlists')->first();
        $this->assertSame(hash('sha256', basename($url)), $row->token_hash);
        $this->assertStringNotContainsString(basename($url), $row->encrypted_token);
        $this->assertDatabaseCount('shared_playlist_entries', 1);
        $path = $url.'/entries/'.$id;
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->getJson($path.'/stream')->assertNotFound();
        $this->invite($owner, $url, $listener, 'listener');
        $this->actingAs($listener)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('shared-playlists/Show')->where('playlist.role', 'listener')->has('entries', 1)
            ->where('entries.0.id', $id)->missing('entries.0.file_id')->missing('entries.0.telegram_account_id')->has('members', 0)->has('sources', 0)->etc());
        $this->postJson($path.'/prepare')->assertAccepted()->assertJsonPath('ready', true);
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('ready', true);
        $this->get($path.'/stream', ['Range' => 'bytes=0-2'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-2/7')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/files/'.$file->id.'/download')->assertForbidden();
        $this->getJson($url.'/entries/99999/stream')->assertNotFound();
        $this->postJson($url.'/entries', ['source_playlist_id' => $source, 'file_ids' => [$other->id], 'chat_track_ids' => [], 'may_share' => true])->assertForbidden();
        $this->actingAs($owner)->patchJson('/media/playlists/'.$source, ['remove_file_id' => $file->id])->assertOk();
        $this->actingAs($listener)->getJson($path.'/stream')->assertNotFound();
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->has('entries', 0)->etc());
        $this->deleteJson($url.'/entries/unavailable')->assertForbidden();
        $this->actingAs($owner)->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('unavailable_count', 1)->etc());
        $this->deleteJson($url.'/entries/unavailable')->assertNoContent();
        $this->assertDatabaseCount('shared_playlist_entries', 0);
        $this->assertDatabaseHas('files', ['id' => $file->id, 'deleted_at' => null]);
    }

    public function test_collaborators_contribute_from_owned_sources_reorder_and_cannot_expand_visibility(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $a = $this->file($owner);
        $b = $this->file($editor, ['name' => 'Contributor song.mp3']);
        $outside = $this->file($editor);
        $source = $this->source($owner, [$a->id]);
        $otherSource = $this->source($editor, [$b->id]);
        $url = $this->publish($owner, $source);
        $this->invite($owner, $url, $editor, 'collaborator');
        $this->actingAs($editor)->getJson('/shared-playlists/candidates?source_playlist_id='.$source)->assertNotFound();
        $this->getJson('/shared-playlists/candidates?source_playlist_id='.$otherSource)->assertOk()->assertJsonCount(1, 'tracks');
        $payload = ['source_playlist_id' => $otherSource, 'file_ids' => [$b->id], 'chat_track_ids' => [], 'may_share' => true];
        $this->postJson($url.'/entries', [...$payload, 'file_ids' => [$outside->id]])->assertUnprocessable();
        $this->postJson($url.'/entries', [...$payload, 'may_share' => false])->assertUnprocessable();
        $this->postJson($url.'/entries', $payload)->assertNoContent();
        $this->postJson($url.'/entries', $payload)->assertNoContent();
        $this->assertDatabaseCount('shared_playlist_entries', 2);
        $revision = DB::table('shared_playlists')->value('revision');
        $ids = [$this->entry($b), $this->entry($a)];
        $this->putJson($url.'/entries/order', ['entry_ids' => $ids, 'revision' => $revision])->assertNoContent();
        $this->putJson($url.'/entries/order', ['entry_ids' => array_reverse($ids), 'revision' => $revision])->assertConflict();
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('entries.0.id', $ids[0])->etc());
        $this->putJson($url, $this->settings(['visibility' => 'public']))->assertForbidden();
        $this->postJson($url.'/members', ['email' => User::factory()->create()->email, 'role' => 'collaborator'])->assertForbidden();
        $this->actingAs($owner)->putJson($url, $this->settings(['visibility' => 'public']))->assertUnprocessable();
        $this->deleteJson($url.'/members/'.$editor->id)->assertNoContent();
        $this->assertDatabaseMissing('shared_playlist_entries', ['file_id' => $b->id]);
        $this->actingAs($editor)->get($url)->assertNotFound();
        $this->assertDatabaseHas('files', ['id' => $b->id, 'user_id' => $editor->id]);
    }

    public function test_public_discovery_unlisted_following_expiration_and_revocation(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $listener = User::factory()->create();
        $file = $this->file($owner);
        $source = $this->source($owner, [$file->id]);
        $private = $this->publish($owner, $source);
        $unlisted = $this->publish($owner, $source, ['visibility' => 'unlisted']);
        $public = $this->publish($owner, $source, ['visibility' => 'public', 'expires_at' => now()->addMinute()->toIso8601String()]);
        $this->actingAs($listener)->get('/shared-playlists')->assertInertia(fn (AssertableInertia $page) => $page->has('mine.data', 0)->has('publicPlaylists.data', 1)->where('publicPlaylists.data.0.url', $public)->etc());
        $this->get($private)->assertNotFound();
        $this->get($unlisted)->assertOk();
        $this->postJson($unlisted.'/reaction', ['liked' => true, 'following' => true])->assertNoContent();
        $this->get('/shared-playlists')->assertInertia(fn (AssertableInertia $page) => $page->has('mine.data', 1)->where('mine.data.0.url', $unlisted)->etc());
        $this->postJson($unlisted.'/clone')->assertUnprocessable();
        $this->travel(2)->minutes();
        $this->get($public)->assertNotFound();
        $this->actingAs($owner)->get($public)->assertInertia(fn (AssertableInertia $page) => $page->where('playlist.expired', true)->has('entries', 0)->etc());
        $this->deleteJson($unlisted)->assertNoContent();
        $this->actingAs($listener)->get($unlisted)->assertNotFound();
        $this->get('/shared-playlists')->assertInertia(fn (AssertableInertia $page) => $page->has('mine.data', 0)->has('publicPlaylists.data', 0)->etc());
        $this->assertDatabaseHas('media_playlists', ['id' => $source]);
    }

    public function test_chat_stream_uses_contributor_authority_and_revokes_on_source_removal(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $listener = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($owner)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'telegram_account_id' => $account->id, 'method' => 'personal', 'encryption_mode' => 'none']);
        $chat = -1000000000123;
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [['telegram_message_id' => 10, 'name' => 'Chat song.mp3', 'mime_type' => 'audio/mpeg', 'size' => 3, 'details' => []]], 'latest' => 10, 'next_offset' => 10, 'complete' => true]),
            '*/tracks/10' => Http::response('abc', 206, ['Content-Type' => 'audio/mpeg', 'Content-Range' => 'bytes 0-2/3', 'Accept-Ranges' => 'bytes']),
        ]);
        $source = $this->actingAs($owner)->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson('/media/chat-playlists/'.$source.'/sync')->assertOk();
        $track = DB::table('media_tracks')->value('id');
        $url = $this->publish($owner, $source);
        $entry = DB::table('shared_playlist_entries')->value('id');
        $this->invite($owner, $url, $listener, 'listener');
        $this->actingAs($listener)->postJson($url.'/entries/'.$entry.'/prepare')->assertAccepted()->assertJsonPath('ready', true);
        $this->get($url.'/entries/'.$entry.'/stream', ['Range' => 'bytes=0-2'])->assertStatus(206);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/tracks/10') && $request->hasHeader('X-Roxi-Music-User', (string) $owner->id) && $request->hasHeader('Range', 'bytes=0-2'));
        $this->getJson('/media/chat-tracks/'.$track.'/stream')->assertNotFound();
        $connection->update(['status' => 'disabled']);
        $this->getJson($url.'/entries/'.$entry.'/stream')->assertNotFound();
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->has('entries', 0)->etc());
        $this->actingAs($owner)->deleteJson('/media/playlists/'.$source)->assertNoContent();
        $this->actingAs($listener)->get($url)->assertNotFound();
    }

    public function test_clone_preserves_only_own_tracks_and_prepare_uses_original_owner_quota(): void
    {
        Queue::fake([TelegramOperationJob::class]);
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $a = $this->file($owner);
        $b = $this->file($editor);
        $source = $this->source($owner, [$a->id]);
        $otherSource = $this->source($editor, [$b->id]);
        $url = $this->publish($owner, $source);
        $this->invite($owner, $url, $editor, 'collaborator');
        $this->actingAs($editor)->postJson($url.'/entries', ['source_playlist_id' => $otherSource, 'file_ids' => [$b->id], 'chat_track_ids' => [], 'may_share' => true])->assertNoContent();
        $cloned = $this->postJson($url.'/clone')->assertCreated()->json('id');
        $this->assertSame([$b->id], json_decode(DB::table('media_playlists')->where('id', $cloned)->value('file_ids'), true));
        $this->postJson($url.'/entries/'.$this->entry($a).'/prepare')->assertAccepted()->assertJsonPath('ready', false);
        $operation = FileOperation::query()->where('file_id', $a->id)->firstOrFail();
        $this->assertSame($owner->id, $operation->user_id);
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $operation->id);
        $this->deleteJson($url.'/members/'.$editor->id)->assertNoContent();
        $this->assertDatabaseMissing('shared_playlist_entries', ['file_id' => $b->id]);
        $this->getJson($url.'/entries/'.$this->entry($a).'/status')->assertNotFound();
    }

    public function test_unverified_users_and_missing_consent_cannot_publish_or_access(): void
    {
        $owner = User::factory()->create();
        $source = $this->source($owner);
        $this->postJson('/shared-playlists', ['source_playlist_id' => $source, ...$this->settings(['may_share' => false])])->assertUnprocessable();
        $url = $this->publish($owner, $source, ['visibility' => 'public']);
        $this->actingAs(User::factory()->unverified()->create())->get($url)->assertRedirect(route('verification.notice'));
        $this->get('/shared-playlists')->assertRedirect(route('verification.notice'));
        $this->getJson($url)->assertForbidden();
        $this->postJson('/shared-playlists', [])->assertForbidden();
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect(route('login'));
    }
}
