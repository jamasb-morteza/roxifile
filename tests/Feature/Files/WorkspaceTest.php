<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\EnsureStorageCapacity;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\SendTelegramUploadStream;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
        $this->actingAs($this->owner)->postJson($this->url('/members'), ['email' => $user->email, 'role' => $role])->assertNoContent();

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
