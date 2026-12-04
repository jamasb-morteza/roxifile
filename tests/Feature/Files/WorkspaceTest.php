<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\EnsureStorageCapacity;
use App\Domains\Files\Actions\ManageWorkspaces;
use App\Domains\Files\Events\WorkspaceNotificationsChanged;
use App\Domains\Files\Jobs\DeliverWorkspaceNotification;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Notifications\WorkspaceActivityMail;
use App\Domains\Files\Services\WorkspaceNotifications;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\AuthenticationMail;
use App\Domains\Telegram\Actions\SendTelegramUploadStream;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    private Directory $root;

    private int $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->root = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Team', 'path' => 'Team']);
        $this->workspace = $this->actingAs($this->owner)->postJson('/workspaces', [
            'name' => 'Team', 'directory_id' => $this->root->id, 'connection_id' => $this->connection->id,
        ])->assertCreated()->json('id');
    }

    private function url(string $suffix = ''): string
    {
        return '/workspaces/'.$this->workspace.$suffix;
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $invitation = $this->actingAs($this->owner)->postJson($this->url('/members'), ['email' => $user->email, 'role' => $role])->assertAccepted()->json('id');
        $this->actingAs($user)->postJson('/workspaces/invitations/'.$invitation.'/respond', ['decision' => 'accept'])->assertNoContent();
        $this->actingAs($this->owner);
        $this->postJson($this->url('/read'), ['through' => (int) DB::table('workspace_events')->where('workspace_id', $this->workspace)->max('id')])->assertNoContent();

        return $user;
    }

    private function file(array $attributes = []): File
    {
        return File::factory()->uploaded()->create([
            'user_id' => $this->owner->id, 'directory_id' => $this->root->id,
            'telegram_connection_id' => $this->connection->id, 'telegram_account_id' => $this->connection->telegram_account_id,
            'name' => 'report.pdf', 'mime_type' => 'application/pdf', 'size' => 7, ...$attributes,
        ]);
    }

    public function test_workspace_notification_retention_does_not_remove_other_notifications(): void
    {
        $recipient = $this->member('viewer');
        $notice = app(WorkspaceNotifications::class)->query($recipient)->sole();
        DB::table('notifications')->where('id', $notice->id)->update(['created_at' => now()->subDays(91)]);
        $other = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $other, 'type' => 'unrelated', 'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => $recipient->id, 'data' => '{}', 'created_at' => now()->subDays(100), 'updated_at' => now(),
        ]);
        $this->artisan('workspaces:prune-notifications')->assertSuccessful();
        $this->assertDatabaseMissing('notifications', ['id' => $notice->id]);
        $this->assertDatabaseHas('notifications', ['id' => $other]);
        $this->assertSame(1, app(WorkspaceNotifications::class)->query($this->owner)->count());
    }

    public function test_workspace_notification_private_channel_signs_only_verified_owner(): void
    {
        config(['broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'fixture-key',
            'broadcasting.connections.reverb.secret' => 'fixture-secret',
            'broadcasting.connections.reverb.app_id' => 'fixture-app']);
        require base_path('routes/channels.php');
        $actor = User::factory()->create();
        $other = User::factory()->create();
        $payload = ['socket_id' => '123.456', 'channel_name' => 'private-workspace-notifications.'.$actor->id];
        $this->actingAs($actor)->postJson('/broadcasting/auth', $payload)->assertOk()->assertJsonStructure(['auth']);
        $this->actingAs($other)->postJson('/broadcasting/auth', $payload)->assertForbidden();
        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->postJson('/broadcasting/auth', [...$payload, 'channel_name' => 'private-workspace-notifications.'.$unverified->id])->assertForbidden();
    }

    public function test_workspace_notification_inbox_is_account_scoped_and_contains_no_private_content(): void
    {
        $recipient = User::factory()->create();
        $stranger = User::factory()->create();
        $invite = $this->postJson($this->url('/members'), ['email' => $recipient->email, 'role' => 'viewer'])->assertAccepted()->json('id');
        $this->getJson('/workspace-notifications')->assertExactJson(['notifications' => [], 'unread' => 0, 'email_enabled' => false]);
        $this->actingAs($recipient);
        $notice = $this->getJson('/workspace-notifications')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('unread', 1)->assertJsonPath('email_enabled', false)->assertJsonPath('notifications.0.kind', 'invitation_created')
            ->assertJsonMissingPath('notifications.0.workspace')->assertJsonMissingPath('notifications.0.invitation')->json('notifications.0.id');
        $this->actingAs($stranger)->postJson('/workspace-notifications/'.$notice.'/read')->assertNotFound();
        $this->postJson('/workspace-notifications/read-all')->assertNoContent();
        $this->actingAs($recipient)->getJson('/workspace-notifications')->assertJsonPath('unread', 1);
        $this->postJson('/workspace-notifications/'.$notice.'/read')->assertNoContent();
        $this->postJson('/workspace-notifications/'.$notice.'/read')->assertNoContent();
        $this->putJson('/workspace-notifications/preferences', ['email_enabled' => true])->assertNoContent();
        $this->getJson('/workspace-notifications')->assertJsonPath('unread', 0)->assertJsonPath('email_enabled', true);
        $this->postJson('/workspaces/invitations/'.$invite.'/respond', ['decision' => 'accept'])->assertNoContent();
        $this->postJson('/workspaces/invitations/'.$invite.'/respond', ['decision' => 'accept'])->assertNoContent();
        $this->actingAs($this->owner)->getJson('/workspace-notifications')->assertJsonCount(1, 'notifications')->assertJsonPath('notifications.0.kind', 'invitation_accepted')->assertJsonPath('email_enabled', false);
        $file = $this->file();
        $this->postJson($this->url('/files/'.$file->id.'/comments'), ['body' => 'PRIVATE COMMENT TEXT'])->assertCreated();
        $this->actingAs($recipient)->getJson('/workspace-notifications')->assertJsonPath('unread', 1)->assertJsonCount(2, 'notifications')->assertDontSee('PRIVATE COMMENT TEXT');
        $this->postJson('/workspace-notifications/read-all')->assertNoContent();
        $this->getJson('/workspace-notifications')->assertJsonPath('unread', 0);
        $this->actingAs(User::factory()->unverified()->create())->getJson('/workspace-notifications')->assertForbidden();
        $this->putJson('/workspace-notifications/preferences', ['email_enabled' => true])->assertForbidden();
    }

    public function test_notification_delivery_rechecks_authorization_and_email_is_opt_in_and_once(): void
    {
        $recipient = User::factory()->create(['workspace_email_notifications' => false]);
        $id = $this->postJson($this->url('/members'), ['email' => $recipient->email, 'role' => 'viewer'])->assertAccepted()->json('id');
        $notices = app(WorkspaceNotifications::class);
        $notice = $notices->query($recipient)->sole();
        $job = new DeliverWorkspaceNotification($recipient->id, $notice->id);
        Event::fake([WorkspaceNotificationsChanged::class]);
        Notification::fake();
        $mail = $this->mock(AuthenticationMail::class, function ($mock): void {
            $mock->shouldReceive('available')->andReturn(true);
            $mock->shouldReceive('send')->once()->andReturnUsing(fn ($callback) => $callback());
        });
        $job->handle($notices, $mail);
        Notification::assertNothingSent();
        Event::assertDispatched(WorkspaceNotificationsChanged::class, function ($event) use ($recipient): bool {
            return $event->broadcastOn()[0]->name === 'private-workspace-notifications.'.$recipient->id && $event->broadcastWith() === ['refresh' => true];
        });
        $recipient->forceFill(['workspace_email_notifications' => true])->save();
        $job->handle($notices, $mail);
        $job->handle($notices, $mail);
        Notification::assertSentToTimes($recipient, WorkspaceActivityMail::class, 1);
        $this->assertNotNull($notice->fresh()->email_attempted_at);
        $this->deleteJson($this->url('/invitations/'.$id))->assertNoContent();
        $this->assertFalse($notices->eligible($recipient->fresh(), $notice->data));
        $job->handle($notices, $mail);
        Notification::assertSentToTimes($recipient, WorkspaceActivityMail::class, 1);
        Event::assertDispatchedTimes(WorkspaceNotificationsChanged::class, 3);
    }

    public function test_notification_and_workspace_event_rollback_together(): void
    {
        $recipient = $this->member('viewer');
        $before = DB::table('notifications')->count();
        $events = DB::table('workspace_events')->count();
        try {
            DB::transaction(function (): void {
                app(ManageWorkspaces::class)->comment($this->owner, $this->workspace, 'rolled back');
                throw new \RuntimeException('rollback fixture');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('rollback fixture', $error->getMessage());
        }
        $this->assertSame($before, DB::table('notifications')->count());
        $this->assertSame($events, DB::table('workspace_events')->count());
        $this->assertSame(1, app(WorkspaceNotifications::class)->query($recipient)->count());
    }

    public function test_invitation_requires_recipient_acceptance_and_replay_cannot_restore_revoked_membership(): void
    {
        $recipient = User::factory()->create();
        $file = $this->file();
        $payload = ['email' => $recipient->email, 'role' => 'viewer'];
        $id = $this->postJson($this->url('/members'), $payload)->assertAccepted()->assertJsonPath('state', 'pending')->json('id');
        $this->postJson($this->url('/members'), $payload)->assertAccepted()->assertJsonPath('id', $id);
        $respond = '/workspaces/invitations/'.$id.'/respond';
        $this->assertDatabaseMissing('workspace_members', ['workspace_id' => $this->workspace, 'user_id' => $recipient->id]);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->has('invitations', 1)->where('invitations.0.id', $id)->etc());
        $this->actingAs(User::factory()->create())->postJson($respond, ['decision' => 'accept'])->assertNotFound();
        $this->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->has('invitations', 0)->etc());
        $this->actingAs($recipient)->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->has('workspaces.data', 0)
            ->has('invitations', 1)->where('invitations.0.id', $id)->missing('invitations.0.email')->missing('invitations.0.workspace_id')->etc());
        $this->get($this->url())->assertNotFound();
        $this->getJson($this->url('/files/'.$file->id.'/comments'))->assertNotFound();
        $this->postJson($respond, ['decision' => 'accept', 'role' => 'owner'])->assertNoContent();
        $this->postJson($respond, ['decision' => 'accept'])->assertNoContent();
        $this->assertDatabaseHas('workspace_members', ['workspace_id' => $this->workspace, 'user_id' => $recipient->id, 'role' => 'viewer']);
        $this->assertSame(1, DB::table('workspace_events')->where('workspace_id', $this->workspace)->where('event', 'invitation_accepted')->count());
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('workspace.role', 'viewer')->has('invitations', 0)->etc());
        $this->actingAs($this->owner)->deleteJson($this->url('/members/'.$recipient->id))->assertNoContent();
        $this->actingAs($recipient)->postJson($respond, ['decision' => 'accept'])->assertConflict();
        $this->get($this->url())->assertNotFound();
    }

    public function test_invitation_decline_expiry_reissue_and_manager_boundaries(): void
    {
        $manager = $this->member('manager');
        $recipient = User::factory()->create();
        $payload = ['email' => $recipient->email, 'role' => 'viewer'];
        $id = $this->actingAs($manager)->postJson($this->url('/members'), $payload)->assertAccepted()->json('id');
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$id.'/respond', ['decision' => 'decline'])->assertNoContent();
        $this->postJson('/workspaces/invitations/'.$id.'/respond', ['decision' => 'decline'])->assertNoContent();
        $this->postJson('/workspaces/invitations/'.$id.'/respond', ['decision' => 'accept'])->assertConflict();
        $this->assertDatabaseHas('workspace_invitations', ['id' => $id, 'state' => 'declined']);
        $expired = $this->actingAs($manager)->postJson($this->url('/members'), $payload)->assertAccepted()->json('id');
        $this->travel(8)->days();
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$expired.'/respond', ['decision' => 'accept'])->assertConflict();
        $new = $this->actingAs($this->owner)->postJson($this->url('/members'), [...$payload, 'role' => 'manager'])->assertAccepted()->json('id');
        $this->actingAs($manager)->postJson($this->url('/members'), $payload)->assertForbidden();
        $this->deleteJson($this->url('/invitations/'.$new))->assertForbidden();
        $replacement = $this->actingAs($this->owner)->postJson($this->url('/members'), [...$payload, 'role' => 'editor'])->assertAccepted()->json('id');
        $this->assertNotSame($new, $replacement);
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$new.'/respond', ['decision' => 'accept'])->assertConflict();
        $this->actingAs($this->owner)->deleteJson($this->url('/invitations/'.$replacement))->assertNoContent();
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$replacement.'/respond', ['decision' => 'accept'])->assertConflict();
        $issued = $this->actingAs($manager)->postJson($this->url('/members'), $payload)->assertAccepted()->json('id');
        $this->actingAs($this->owner)->postJson($this->url('/members'), ['email' => $manager->email, 'role' => 'viewer'])->assertNoContent();
        $this->assertDatabaseHas('workspace_invitations', ['id' => $issued, 'state' => 'revoked']);
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$issued.'/respond', ['decision' => 'accept'])->assertConflict();
        $last = $this->actingAs($this->owner)->postJson($this->url('/members'), $payload)->assertAccepted()->json('id');
        $this->deleteJson($this->url())->assertNoContent();
        $this->assertDatabaseHas('workspace_invitations', ['id' => $last, 'state' => 'revoked']);
        $this->actingAs($recipient)->postJson('/workspaces/invitations/'.$last.'/respond', ['decision' => 'accept'])->assertNotFound();
        $this->assertDatabaseMissing('workspace_members', ['workspace_id' => $this->workspace, 'user_id' => $recipient->id]);
    }

    public function test_workspace_browsing_is_member_scoped_and_never_exposes_connection_secrets(): void
    {
        $member = $this->member('viewer');
        $visible = $this->file();
        $this->file(['name' => 'private-ciphertext', 'encryption_header' => 'ROXIF001']);
        $outside = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Team2', 'path' => 'Team2']);
        $outsideFile = $this->file(['directory_id' => $outside->id]);
        $child = Directory::factory()->create(['user_id' => $this->owner->id, 'parent_id' => $this->root->id, 'name' => 'Child', 'path' => 'Team/Child']);
        $nested = $this->file(['directory_id' => $child->id]);
        $forged = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Outside', 'path' => 'Team/Forged']);
        $this->actingAs(User::factory()->create())->get($this->url())->assertNotFound();
        $this->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->has('workspaces.data', 0)->etc());
        $this->actingAs($member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('workspace.role', 'viewer')->where('workspace.connection_id', null)->has('connections', 0)
            ->has('files.data', 1)->where('files.data.0.id', $visible->id)->missing('files.data.0.telegram_account_id')
            ->missing('members.0.email')->etc());
        $this->get($this->url('?directory_id='.$child->id))->assertInertia(fn (AssertableInertia $page) => $page->where('files.data.0.id', $nested->id)->etc());
        $this->get($this->url('?directory_id='.$outside->id))->assertNotFound();
        $this->get($this->url('?directory_id='.$forged->id))->assertNotFound();
        $this->postJson($this->url('/files/'.$outsideFile->id.'/prepare'), ['preview' => true])->assertNotFound();
    }

    public function test_roles_enforce_transfer_upload_edit_and_membership_permissions(): void
    {
        Queue::fake([TelegramOperationJob::class]);
        $viewer = $this->member('viewer');
        $downloader = $this->member('downloader');
        $uploader = $this->member('uploader');
        $editor = $this->member('editor');
        $file = $this->file();
        $path = $this->url('/files/'.$file->id);
        Storage::disk('local')->put('telegram-download/workspace-test', 'content');
        $file->update(['checksum' => hash('sha256', 'content')]);
        FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => 'telegram-download/workspace-test', 'expires_at' => now()->addMinutes(15)->toIso8601String()]]);
        $this->actingAs($viewer)->postJson($path.'/prepare')->assertForbidden();
        $this->postJson($path.'/prepare', ['preview' => true])->assertAccepted();
        $this->getJson($path.'/status?preview=1')->assertOk()->assertJsonPath('ready', true);
        $this->post($path.'/download', ['preview' => true])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->postJson($path.'/download')->assertForbidden();
        $this->patchJson($path, ['name' => 'no.pdf'])->assertForbidden();
        $this->postJson($this->url('/folders'), ['name' => 'No'])->assertForbidden();
        $this->postJson($this->url('/members'), ['email' => $editor->email, 'role' => 'manager'])->assertForbidden();
        $this->actingAs($downloader)->post($path.'/download')->assertOk();
        $this->postJson($this->url('/files'), ['file' => UploadedFile::fake()->create('no.pdf', 1)])->assertForbidden();
        $this->actingAs($uploader)->postJson($this->url('/folders'), ['name' => 'Incoming'])->assertNoContent();
        $this->patchJson($path, ['name' => 'no.pdf'])->assertForbidden();
        $this->deleteJson($path)->assertForbidden();
        $child = Directory::query()->where('parent_id', $this->root->id)->where('name', 'Incoming')->firstOrFail();
        $outside = Directory::factory()->create(['user_id' => $this->owner->id]);
        $this->actingAs($editor)->patchJson($path, ['directory_id' => $outside->id])->assertNotFound();
        $this->patchJson($path, ['name' => 'edited.pdf', 'description' => 'Edited', 'directory_id' => $child->id])->assertNoContent();
        $this->assertDatabaseHas('files', ['id' => $file->id, 'user_id' => $this->owner->id, 'name' => 'edited.pdf', 'directory_id' => $child->id, 'description' => 'Edited']);
        $this->patchJson('/files/'.$file->id.'/rename', ['name' => 'owner-api.pdf'])->assertForbidden();
        $this->deleteJson($path)->assertNoContent();
        $this->assertSoftDeleted('files', ['id' => $file->id]);
    }

    public function test_editor_can_rename_move_and_trash_folders_with_audit_and_notifications(): void
    {
        $editor = $this->member('editor');
        $viewer = $this->member('viewer');
        $folder = Directory::factory()->forParent($this->root)->create(['name' => 'Draft']);
        $child = Directory::factory()->forParent($folder)->create(['name' => 'Child']);
        $destination = Directory::factory()->forParent($this->root)->create(['name' => 'Destination']);
        $file = $this->file(['directory_id' => $child->id]);
        $url = $this->url('/folders/'.$folder->id);

        $this->actingAs($viewer)->patchJson($url, ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->actingAs($editor)->patchJson($url, ['name' => 'Renamed'])->assertNoContent();
        $this->assertSame('Team/Renamed/Child', $child->refresh()->path);
        $this->patchJson($url, ['directory_id' => $destination->id])->assertNoContent();
        $this->assertSame('Team/Destination/Renamed/Child', $child->refresh()->path);
        $this->deleteJson($url)->assertNoContent();
        $this->assertSoftDeleted($folder);
        $this->assertSoftDeleted($child);
        $this->assertSoftDeleted($file);

        foreach (['folder_renamed', 'folder_moved', 'folder_trashed'] as $event) {
            $this->assertDatabaseHas('workspace_events', ['workspace_id' => $this->workspace, 'actor_id' => $editor->id, 'event' => $event, 'directory_id' => $folder->id, 'body' => null]);
            $this->assertTrue(app(WorkspaceNotifications::class)->query($viewer)->get()->contains(fn ($notice) => $notice->data['kind'] === $event));
        }
    }

    public function test_folder_mutations_reject_root_foreign_cycle_nested_and_hidden_content(): void
    {
        $editor = $this->member('editor');
        $uploader = $this->member('uploader');
        $folder = Directory::factory()->forParent($this->root)->create(['name' => 'Source']);
        $child = Directory::factory()->forParent($folder)->create(['name' => 'Child']);
        $nestedRoot = Directory::factory()->forParent($this->root)->create(['name' => 'Nested']);
        $nestedChild = Directory::factory()->forParent($nestedRoot)->create();
        $outside = Directory::factory()->forUser($this->owner)->create();
        $foreign = Directory::factory()->create();
        $this->actingAs($this->owner)->postJson('/workspaces', ['name' => 'Nested', 'directory_id' => $nestedRoot->id, 'connection_id' => $this->connection->id])->assertCreated();
        $url = $this->url('/folders/'.$folder->id);

        $this->actingAs($uploader)->patchJson($url, ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->actingAs($editor)->patchJson($this->url('/folders/'.$this->root->id), ['name' => 'Root'])->assertForbidden();
        $this->deleteJson($this->url('/folders/'.$this->root->id))->assertForbidden();
        $this->patchJson($this->url('/folders/'.$outside->id), ['name' => 'Denied'])->assertNotFound();
        $this->deleteJson($this->url('/folders/'.$foreign->id))->assertNotFound();
        $this->patchJson($url, ['directory_id' => $outside->id])->assertNotFound();
        $this->patchJson($url, ['directory_id' => $foreign->id])->assertNotFound();
        $this->patchJson($url, ['directory_id' => $child->id])->assertUnprocessable();
        $this->patchJson($url, ['directory_id' => $folder->id])->assertUnprocessable();
        $this->patchJson($url, ['directory_id' => $nestedChild->id])->assertForbidden();
        $this->getJson($url.'/destinations')->assertOk()->assertJsonMissing(['id' => $nestedRoot->id, 'name' => $nestedRoot->name])->assertJsonMissing(['id' => $folder->id, 'name' => $folder->name]);
        $this->getJson($url.'/destinations?directory_id='.$child->id)->assertForbidden();
        $this->getJson($url.'/destinations?directory_id='.$nestedChild->id)->assertForbidden();
        $this->getJson($url.'/destinations?directory_id='.$outside->id)->assertNotFound();
        $this->patchJson($this->url('/folders/'.$nestedChild->id), ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($this->url('/folders/'.$nestedRoot->id))->assertForbidden();
        $this->patchJson($url, [])->assertUnprocessable();
        $this->patchJson($url, ['name' => '../no'])->assertUnprocessable();

        $protected = $this->file(['directory_id' => $child->id, 'encryption_header' => 'protected']);
        $this->patchJson($url, ['name' => 'Denied'])->assertForbidden();
        $this->patchJson($url, ['directory_id' => $this->root->id])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->assertNotSoftDeleted($protected);
        $this->assertSame('Source', $folder->refresh()->name);
        $this->assertDatabaseMissing('workspace_events', ['workspace_id' => $this->workspace, 'event' => 'folder_trashed']);
    }

    public function test_folder_mutations_reject_nested_workspace_descendants_and_inconsistent_paths(): void
    {
        $editor = $this->member('editor');
        $folder = Directory::factory()->forParent($this->root)->create(['name' => 'Source']);
        $child = Directory::factory()->forParent($folder)->create(['name' => 'Child']);
        $this->actingAs($this->owner)->postJson('/workspaces', ['name' => 'Nested', 'directory_id' => $child->id, 'connection_id' => $this->connection->id])->assertCreated();
        $url = $this->url('/folders/'.$folder->id);
        $this->actingAs($editor)->patchJson($url, ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $other = Directory::factory()->forParent($this->root)->create(['name' => 'Other']);
        $forged = Directory::factory()->forUser($this->owner)->create(['name' => 'Outside']);
        $forged->update(['path' => $other->path.'/Outside']);
        $this->patchJson($this->url('/folders/'.$other->id), ['name' => 'Denied'])->assertStatus(409);
        $this->assertSame('Other', $other->refresh()->name);
    }

    public function test_folder_access_rules_inherit_and_never_raise_workspace_roles(): void
    {
        $editor = $this->member('editor');
        $viewer = $this->member('viewer');
        $manager = $this->member('manager');
        $restricted = Directory::factory()->forParent($this->root)->create(['name' => 'Restricted']);
        $child = Directory::factory()->forParent($restricted)->create(['name' => 'Nested']);
        $visible = Directory::factory()->forParent($this->root)->create(['name' => 'Visible']);
        $file = $this->file(['directory_id' => $child->id]);
        $rule = $this->url('/folders/'.$restricted->id.'/access');
        $childRule = $this->url('/folders/'.$child->id.'/access/'.$editor->id);
        $fileUrl = $this->url('/files/'.$file->id);

        $this->actingAs($manager)->getJson($rule)->assertForbidden();
        $this->putJson($rule.'/'.$editor->id, ['maximum_role' => 'none'])->assertForbidden();
        $this->actingAs($this->owner)->putJson($rule.'/'.$this->owner->id, ['maximum_role' => 'none'])->assertForbidden();
        $this->putJson($this->url('/folders/'.$this->root->id.'/access/'.$editor->id), ['maximum_role' => 'none'])->assertForbidden();
        $this->putJson($rule.'/'.$editor->id, ['maximum_role' => 'owner'])->assertUnprocessable();
        $this->putJson($rule.'/'.$editor->id, [])->assertUnprocessable();
        $this->putJson($rule.'/'.$editor->id, ['maximum_role' => 'viewer'])->assertNoContent();
        $this->putJson($childRule, ['maximum_role' => 'editor'])->assertNoContent();
        $this->putJson($rule.'/'.$viewer->id, ['maximum_role' => 'editor'])->assertNoContent();
        $this->getJson($rule)->assertOk()->assertJsonCount(2, 'rules');
        $this->assertDatabaseHas('workspace_events', ['workspace_id' => $this->workspace, 'event' => 'folder_access_changed', 'directory_id' => $restricted->id, 'subject_user_id' => $editor->id, 'maximum_role' => 'viewer', 'body' => null]);

        $this->actingAs($editor)->get($this->url('?directory_id='.$child->id))->assertInertia(fn (AssertableInertia $page) => $page->where('directory.effective_role', 'viewer')->where('workspace.role', 'editor')->etc());
        $this->getJson($fileUrl.'/comments')->assertOk();
        $this->postJson($fileUrl.'/prepare', ['preview' => false])->assertForbidden();
        $this->getJson($fileUrl.'/status?preview=0')->assertForbidden();
        $this->postJson($fileUrl.'/download', ['preview' => false])->assertForbidden();
        $this->patchJson($fileUrl, ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($fileUrl)->assertForbidden();
        $this->postJson($this->url('/folders'), ['directory_id' => $child->id, 'name' => 'Denied'])->assertForbidden();
        $this->postJson($this->url('/files'), ['directory_id' => $child->id, 'file' => UploadedFile::fake()->create('new.pdf', 1)])->assertForbidden();
        $this->patchJson($this->url('/folders/'.$child->id), ['name' => 'Denied'])->assertForbidden();
        $this->actingAs($viewer)->get($this->url('?directory_id='.$restricted->id))->assertInertia(fn (AssertableInertia $page) => $page->where('directory.effective_role', 'viewer')->etc());

        $this->actingAs($this->owner)->putJson($rule.'/'.$editor->id, ['maximum_role' => 'none'])->assertNoContent();
        $this->actingAs($editor)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('folders.total', 1)->where('folders.data.0.id', $visible->id)->etc());
        $this->get($this->url('?directory_id='.$child->id))->assertNotFound();
        $this->getJson($fileUrl.'/comments')->assertNotFound();
        $this->postJson($fileUrl.'/comments', ['body' => 'Denied'])->assertNotFound();
        $this->postJson($fileUrl.'/prepare', ['preview' => true])->assertNotFound();
        $this->getJson($fileUrl.'/status?preview=1')->assertNotFound();
        $this->postJson($fileUrl.'/download', ['preview' => true])->assertNotFound();

        $this->actingAs($this->owner)->putJson($rule.'/'.$editor->id, ['maximum_role' => null])->assertNoContent();
        $this->actingAs($editor)->get($this->url('?directory_id='.$child->id))->assertInertia(fn (AssertableInertia $page) => $page->where('directory.effective_role', 'editor')->etc());
    }

    public function test_folder_access_survives_member_reinvitation_and_blocks_delegated_boundary_moves(): void
    {
        $editor = $this->member('editor');
        $manager = $this->member('manager');
        $viewer = $this->member('viewer');
        $restricted = Directory::factory()->forParent($this->root)->create(['name' => 'Restricted']);
        $child = Directory::factory()->forParent($restricted)->create();
        $open = Directory::factory()->forParent($this->root)->create(['name' => 'Open']);
        $outsideFile = $this->file(['directory_id' => $open->id]);
        $file = $this->file(['directory_id' => $child->id]);
        $rule = $this->url('/folders/'.$restricted->id.'/access/'.$viewer->id);
        $this->actingAs($this->owner)->putJson($rule, ['maximum_role' => 'none'])->assertNoContent();
        $this->actingAs($editor)->patchJson($this->url('/files/'.$file->id), ['directory_id' => $open->id])->assertForbidden();
        $this->patchJson($this->url('/files/'.$outsideFile->id), ['directory_id' => $child->id])->assertForbidden();
        $this->patchJson($this->url('/folders/'.$child->id), ['directory_id' => $open->id])->assertForbidden();
        $this->patchJson($this->url('/folders/'.$restricted->id), ['name' => 'Denied'])->assertForbidden();
        $this->deleteJson($this->url('/folders/'.$restricted->id))->assertForbidden();
        $this->assertSame($child->id, $file->refresh()->directory_id);
        $this->assertNotSoftDeleted($restricted);

        $this->actingAs($manager)->deleteJson($this->url('/members/'.$viewer->id))->assertNoContent();
        $invite = $this->postJson($this->url('/members'), ['email' => $viewer->email, 'role' => 'editor'])->assertAccepted()->json('id');
        $this->actingAs($viewer)->postJson('/workspaces/invitations/'.$invite.'/respond', ['decision' => 'accept'])->assertNoContent();
        $this->get($this->url('?directory_id='.$child->id))->assertNotFound();
        $this->actingAs($this->owner)->putJson($rule, ['maximum_role' => null])->assertNoContent();
        $this->actingAs($viewer)->get($this->url('?directory_id='.$child->id))->assertOk();
    }

    public function test_delegated_upload_uses_owner_connection_quota_and_rechecks_membership_before_reservation(): void
    {
        $uploader = $this->member('uploader');
        $foreign = TelegramConnection::factory()->connected()->create(['user_id' => $uploader->id]);
        $this->mock(SendTelegramUploadStream::class, function ($mock): void {
            $mock->shouldReceive('handle')->once();
        });
        $this->actingAs($uploader)->postJson($this->url('/files'), [
            'file' => UploadedFile::fake()->create('upload.pdf', 2), 'directory_id' => $this->root->id, 'connection_id' => $foreign->id,
        ])->assertAccepted();
        $file = File::query()->where('name', 'upload.pdf')->firstOrFail();
        $this->assertSame($this->owner->id, $file->user_id);
        $this->assertSame($this->connection->id, $file->telegram_connection_id);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('uploads.0.name', 'upload.pdf')->where('uploads.0.status', 'pending')->etc());
        $this->assertDatabaseHas('workspace_events', ['workspace_id' => $this->workspace, 'actor_id' => $uploader->id, 'event' => 'upload_requested', 'file_id' => $file->id]);
        config(['telegram.storage.max_user_bytes' => 1]);
        $this->postJson($this->url('/files'), ['file' => UploadedFile::fake()->create('quota.pdf', 1)])->assertUnprocessable();
        $this->assertDatabaseMissing('files', ['name' => 'quota.pdf']);
        $this->actingAs($this->owner)->deleteJson($this->url('/members/'.$uploader->id))->assertNoContent();
        $this->actingAs($uploader)->postJson($this->url('/files'), ['file' => UploadedFile::fake()->create('revoked.pdf', 1)])->assertNotFound();
        $this->assertDatabaseMissing('files', ['name' => 'revoked.pdf']);
    }

    public function test_managers_cannot_escalate_or_remove_owner_and_archiving_preserves_files(): void
    {
        $manager = $this->member('manager');
        $otherManager = $this->member('manager');
        $member = $this->member('viewer');
        $file = $this->file();
        $this->actingAs($manager)->postJson($this->url('/members'), ['email' => $member->email, 'role' => 'editor'])->assertNoContent();
        $this->postJson($this->url('/members'), ['email' => $member->email, 'role' => 'manager'])->assertForbidden();
        $this->postJson($this->url('/members'), ['email' => $otherManager->email, 'role' => 'viewer'])->assertForbidden();
        $this->deleteJson($this->url('/members/'.$otherManager->id))->assertForbidden();
        $this->deleteJson($this->url('/members/'.$this->owner->id))->assertForbidden();
        $this->deleteJson($this->url())->assertNotFound();
        $this->actingAs($member)->get($this->url())->assertOk();
        $this->actingAs($manager)->deleteJson($this->url('/members/'.$member->id))->assertNoContent();
        $this->actingAs($member)->get($this->url())->assertNotFound();
        $this->actingAs($this->owner)->deleteJson($this->url())->assertNoContent();
        $this->actingAs($manager)->get($this->url())->assertNotFound();
        $this->assertDatabaseHas('files', ['id' => $file->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('directories', ['id' => $this->root->id, 'deleted_at' => null]);
    }

    public function test_discussion_and_unread_activity_are_isolated_and_read_cursor_is_monotonic(): void
    {
        $member = $this->member('viewer');
        $this->actingAs($member)->postJson($this->url('/comments'), ['body' => 'Ready for review'])->assertNoContent();
        $eventId = (int) DB::table('workspace_events')->where('workspace_id', $this->workspace)->max('id');
        $this->actingAs($this->owner)->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->where('workspaces.data.0.unread', 1)->etc());
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('events.0.body', 'Ready for review')->etc());
        $this->postJson($this->url('/read'), ['through' => $eventId])->assertNoContent();
        $this->postJson($this->url('/read'), ['through' => 0])->assertNoContent();
        $this->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->where('workspaces.data.0.unread', 0)->etc());
        $this->actingAs(User::factory()->create())->postJson($this->url('/comments'), ['body' => 'Unauthorized'])->assertNotFound();
    }

    public function test_file_discussion_threads_are_scoped_to_workspace_and_current_file_access(): void
    {
        $viewer = $this->member('viewer');
        $file = $this->file();
        $second = $this->file(['name' => 'second.pdf']);
        $protected = $this->file(['name' => 'protected.pdf', 'encryption_header' => 'ROXIF001']);
        $outside = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Outside', 'path' => 'Team/Forged']);
        $foreign = $this->file(['directory_id' => $outside->id]);
        $path = $this->url('/files/'.$file->id.'/comments');
        $this->actingAs($viewer)->getJson($path)->assertOk()->assertExactJson(['comments' => [], 'next_before' => null])->assertHeader('Cache-Control', 'no-store, private');
        $root = $this->postJson($path, ['body' => '<script>private thread</script>'])->assertCreated()->json('id');
        $this->actingAs($this->owner);
        $reply = $this->postJson($path, ['body' => 'Reviewed', 'parent_id' => $root])->assertCreated()->json('id');
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'comments')
            ->assertJsonPath('comments.0.id', $reply)->assertJsonPath('comments.0.parent_id', $root)
            ->assertJsonPath('comments.0.parent_body', '<script>private thread</script>')
            ->assertJsonPath('comments.1.actor', $viewer->name)->assertJsonMissingPath('comments.1.actor_id')->assertJsonMissingPath('comments.1.email');
        $this->postJson($path, ['body' => 'Too deep', 'parent_id' => $reply])->assertNotFound();
        $this->postJson($this->url('/files/'.$second->id.'/comments'), ['body' => 'Wrong file', 'parent_id' => $root])->assertNotFound();
        $this->postJson($path, ['body' => str_repeat('x', 2001)])->assertUnprocessable();
        $this->postJson($path, ['body' => '   '])->assertUnprocessable();
        $this->getJson($path.'?before='.$root)->assertExactJson(['comments' => [], 'next_before' => null]);
        foreach ([$protected, $foreign] as $denied) {
            $url = $this->url('/files/'.$denied->id.'/comments');
            $this->getJson($url)->assertNotFound();
            $this->postJson($url, ['body' => 'Forbidden'])->assertNotFound();
        }
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('events.0.event', 'file_comment_added')->where('events.0.body', null)->etc());
        $this->assertDatabaseCount('workspace_file_comments', 2);
        $this->assertSame(2, DB::table('workspace_events')->where('workspace_id', $this->workspace)->where('event', 'file_comment_added')->whereNull('body')->count());
        $this->actingAs(User::factory()->create())->getJson($path)->assertNotFound()->assertJsonMissingPath('comments');
        $this->postJson($path, ['body' => 'No access'])->assertNotFound();
        $file->update(['directory_id' => $outside->id]);
        $this->actingAs($viewer)->getJson($path)->assertNotFound();
        $this->postJson($path, ['body' => 'Moved'])->assertNotFound();
        $file->update(['directory_id' => $this->root->id]);
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'comments');
        $this->actingAs($this->owner)->deleteJson($this->url('/members/'.$viewer->id))->assertNoContent();
        $this->actingAs($viewer)->getJson($path)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($path, ['body' => 'Revoked'])->assertNotFound();
        $this->assertDatabaseCount('workspace_file_comments', 2);
    }

    public function test_file_discussion_pagination_and_cross_workspace_parent_isolation(): void
    {
        $file = $this->file();
        $path = $this->url('/files/'.$file->id.'/comments');
        $first = $this->postJson($path, ['body' => 'Root comment'])->assertCreated()->json('id');
        $rows = [];
        for ($i = 1; $i <= 51; $i++) {
            $rows[] = ['workspace_id' => $this->workspace, 'file_id' => $file->id, 'actor_id' => $this->owner->id,
                'parent_id' => $first, 'body' => 'Reply '.$i, 'created_at' => now()];
        }
        DB::table('workspace_file_comments')->insert($rows);
        $page = $this->getJson($path)->assertOk()->assertJsonCount(50, 'comments')->assertJsonPath('comments.0.body', 'Reply 51')->json();
        $this->getJson($path.'?before='.$page['next_before'])->assertOk()->assertJsonCount(2, 'comments')
            ->assertJsonPath('comments.0.body', 'Reply 1')->assertJsonPath('comments.1.id', $first)->assertJsonPath('next_before', null);
        $this->getJson($path.'?before=-1')->assertUnprocessable();
        // Another workspace rooted at a parent of the same file must not see the first workspace's discussion.
        $outer = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Outer', 'path' => 'Outer']);
        $this->root->update(['parent_id' => $outer->id, 'path' => 'Outer/Team']);
        $other = $this->postJson('/workspaces', ['name' => 'Outer', 'directory_id' => $outer->id, 'connection_id' => $this->connection->id])->assertCreated()->json('id');
        $otherPath = '/workspaces/'.$other.'/files/'.$file->id.'/comments';
        $this->getJson($otherPath)->assertExactJson(['comments' => [], 'next_before' => null]);
        $this->postJson($otherPath, ['body' => 'Wrong scope', 'parent_id' => $first])->assertNotFound();
        $this->postJson($otherPath, ['body' => 'Independent'])->assertCreated();
        $this->getJson($otherPath)->assertJsonCount(1, 'comments')->assertJsonPath('comments.0.body', 'Independent');
        $this->assertDatabaseCount('workspace_file_comments', 53);
    }

    public function test_deleted_root_revokes_access_and_owner_can_archive_stale_workspace(): void
    {
        $member = $this->member('viewer');
        $this->root->delete();
        $this->actingAs($member)->get($this->url())->assertNotFound();
        $this->actingAs($this->owner)->get('/workspaces')->assertInertia(fn (AssertableInertia $page) => $page->where('workspaces.data.0.available', false)->etc());
        $this->deleteJson($this->url())->assertNoContent();
    }

    public function test_download_preparation_is_queued_and_scope_is_rechecked_after_move_or_revocation(): void
    {
        Queue::fake([TelegramOperationJob::class]);
        $member = $this->member('downloader');
        $file = $this->file();
        $url = $this->url('/files/'.$file->id);
        $this->actingAs($member)->postJson($url.'/prepare')->assertAccepted();
        $operation = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')->firstOrFail();
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $operation->id);
        $this->getJson($url.'/status')->assertOk()->assertJsonPath('ready', false);
        $outside = Directory::factory()->create(['user_id' => $this->owner->id]);
        $file->update(['directory_id' => $outside->id]);
        $this->getJson($url.'/status')->assertNotFound();
        $file->update(['directory_id' => $this->root->id]);
        $this->actingAs($this->owner)->deleteJson($this->url('/members/'.$member->id))->assertNoContent();
        $this->actingAs($member)->postJson($url.'/download')->assertNotFound();
    }

    public function test_expired_prepared_bytes_and_disconnected_source_are_not_delivered(): void
    {
        Storage::fake('local');
        Queue::fake([TelegramOperationJob::class]);
        $member = $this->member('downloader');
        $file = $this->file();
        $url = $this->url('/files/'.$file->id);
        Storage::disk('local')->put('telegram-download/expired-workspace', 'content');
        $file->update(['checksum' => hash('sha256', 'content')]);
        $operation = FileOperation::factory()->create(['user_id' => $this->owner->id, 'file_id' => $file->id,
            'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => 'telegram-download/expired-workspace', 'expires_at' => now()->subMinute()->toIso8601String()]]);

        $this->actingAs($member)->getJson($url.'/status')->assertOk()->assertJsonPath('ready', false);
        $this->postJson($url.'/download')->assertGone();
        $operation->update(['metadata' => ['downloaded_path' => 'telegram-download/expired-workspace', 'expires_at' => now()->addMinutes(15)->toIso8601String()]]);
        $this->post($url.'/download')->assertOk();
        $this->connection->update(['status' => 'disconnected']);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->has('files.data', 0)->etc());
        $this->getJson($url.'/status')->assertNotFound();
        $this->postJson($url.'/prepare')->assertNotFound();
        $this->postJson($url.'/download')->assertNotFound();
        $this->postJson($url.'/download', ['preview' => true])->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_upload_reservation_callback_rechecks_membership_and_rolls_back_before_transport(): void
    {
        $member = $this->member('uploader');
        $this->mock(EnsureStorageCapacity::class, function ($mock) use ($member): void {
            $mock->shouldReceive('handle')->once()->andReturnUsing(function () use ($member): void {
                DB::table('workspace_members')->where('workspace_id', $this->workspace)->where('user_id', $member->id)->delete();
            });
        });
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldNotReceive('handle'));
        $this->actingAs($member)->postJson($this->url('/files'), ['file' => UploadedFile::fake()->create('denied.pdf', 1)])->assertNotFound();
        $this->assertDatabaseMissing('files', ['name' => 'denied.pdf']);
        $this->assertDatabaseMissing('workspace_events', ['workspace_id' => $this->workspace, 'event' => 'upload_requested']);
    }
}
