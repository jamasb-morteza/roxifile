<?php

namespace Tests\Feature;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OfflinePinMembersTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_resolve_offline_membership(): void
    {
        $this->getJson('/offline/pin-members/favorites/0')->assertUnauthorized();
    }

    public function test_folder_membership_includes_nested_uploaded_files_and_excludes_trashed_pending_and_other_owners(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $folder = Directory::factory()->forUser($user)->create();
        $child = Directory::factory()->forParent($folder)->create();
        $owned = File::factory()->uploaded()->create(['user_id' => $user->id, 'directory_id' => $folder->id, 'size' => 5]);
        $nested = File::factory()->uploaded()->create(['user_id' => $user->id, 'directory_id' => $child->id, 'size' => 7]);
        $private = File::factory()->uploaded()->create(['user_id' => $other->id, 'size' => 9]);
        $foreignFolder = Directory::factory()->forUser($other)->create();
        File::factory()->create(['user_id' => $user->id, 'directory_id' => $child->id]);
        File::factory()->uploaded()->create(['user_id' => $user->id, 'directory_id' => $child->id])->delete();
        $this->actingAs($user);
        $this->getJson('/offline/pin-members/folder/'.$folder->id)->assertOk()->assertExactJson([
            'account' => $user->id, 'members' => [['id' => $owned->id, 'size' => 5], ['id' => $nested->id, 'size' => 7]],
        ])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/offline/pin-members/file/'.$nested->id)->assertOk()->assertExactJson([
            'account' => $user->id, 'members' => [['id' => $nested->id, 'size' => 7]],
        ]);
        $this->getJson('/offline/pin-members/file/'.$private->id)->assertNotFound();
        $this->getJson('/offline/pin-members/folder/'.$foreignFolder->id)->assertNotFound();
        $this->getJson('/offline/pin-members/favorites/1')->assertNotFound();
        $this->getJson('/offline/pin-members/invalid/1')->assertNotFound();
        $this->getJson('/offline/pin-members/file/999999999999999999999999')->assertNotFound();
        $nested->update(['directory_id' => null]);
        $this->getJson('/offline/pin-members/folder/'.$folder->id)->assertOk()->assertJsonCount(1, 'members');
        $this->assertDatabaseHas('files', ['id' => $nested->id, 'deleted_at' => null]);
    }

    public function test_manual_smart_and_favorite_memberships_follow_current_server_state(): void
    {
        $user = User::factory()->create();
        [$first, $second] = File::factory()->uploaded()->count(2)->create([
            'user_id' => $user->id, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg', 'size' => 11,
        ]);
        $this->actingAs($user);
        $manual = $this->postJson('/media/playlists', ['name' => 'Manual', 'file_ids' => [$first->id]])->assertCreated()->json('id');
        $smart = $this->postJson('/media/playlists', ['name' => 'Smart', 'smart_rules' => ['favorite_only' => true]])->assertCreated()->json('id');
        $this->patchJson('/media/tracks/'.$first->id, ['favorite' => true])->assertOk();
        foreach (['playlist/'.$manual, 'playlist/'.$smart, 'favorites/0'] as $path) {
            $this->getJson('/offline/pin-members/'.$path)->assertOk()->assertExactJson([
                'account' => $user->id, 'members' => [['id' => $first->id, 'size' => 11]],
            ]);
        }
        $this->patchJson('/media/tracks/'.$first->id, ['favorite' => false])->assertOk();
        $this->patchJson('/media/tracks/'.$second->id, ['favorite' => true])->assertOk();
        $this->patchJson('/media/playlists/'.$manual, ['file_ids' => [$second->id]])->assertOk();
        foreach (['playlist/'.$manual, 'playlist/'.$smart, 'favorites/0'] as $path) {
            $this->getJson('/offline/pin-members/'.$path)->assertOk()->assertExactJson([
                'account' => $user->id, 'members' => [['id' => $second->id, 'size' => 11]],
            ]);
        }
        $this->actingAs(User::factory()->create())->getJson('/offline/pin-members/playlist/'.$manual)->assertNotFound();
        $this->assertDatabaseHas('files', ['id' => $first->id, 'deleted_at' => null]);
    }

    public function test_chat_playlist_members_are_negative_ids_and_revoked_access_is_not_returned(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'personal']);
        $source = DB::table('media_sources')->insertGetId(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'chat_id' => -1000000000123, 'name' => 'Music', 'history_complete' => true]);
        $playlist = DB::table('media_playlists')->insertGetId(['user_id' => $user->id, 'media_source_id' => $source, 'name' => 'Music', 'file_ids' => '[]']);
        $track = DB::table('media_tracks')->insertGetId(['media_source_id' => $source, 'telegram_message_id' => 1, 'name' => 'Track.mp3', 'mime_type' => 'audio/mpeg', 'size' => 5, 'details' => '{}', 'favorite' => true]);
        DB::table('media_playlist_tracks')->insert(['media_playlist_id' => $playlist, 'media_track_id' => $track, 'position' => 1]);
        $this->actingAs($user);
        $expected = ['account' => $user->id, 'members' => [['id' => -$track, 'size' => 5, 'track' => ['id' => $track, 'name' => 'Track.mp3', 'mime_type' => 'audio/mpeg', 'size' => 5, 'details' => null]]]];
        foreach (['playlist/'.$playlist, 'chat/'.$track, 'favorites/0'] as $path) {
            $this->getJson('/offline/pin-members/'.$path)->assertOk()->assertExactJson($expected);
        }
        $this->actingAs(User::factory()->create())->getJson('/offline/pin-members/chat/'.$track)->assertNotFound();
        $this->actingAs($user);
        $connection->update(['status' => 'disabled']);
        $this->getJson('/offline/pin-members/chat/'.$track)->assertNotFound();
        $this->getJson('/offline/pin-members/playlist/'.$playlist)->assertOk()->assertJsonCount(0, 'members');
        Http::assertNothingSent();
        $this->assertDatabaseCount('files', 0);
    }
}
