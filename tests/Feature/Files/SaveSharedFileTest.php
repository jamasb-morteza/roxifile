<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\SaveSharedFile;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Drivers\FakeTelegramStorageDriver;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use App\Domains\Telegram\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaveSharedFileTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $recipient;

    private TelegramConnection $source;

    private TelegramConnection $destination;

    private File $file;

    private FakeTelegramStorageDriver $sourceDriver;

    private FakeTelegramStorageDriver $destinationDriver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->recipient = User::factory()->create();
        $this->source = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->destination = TelegramConnection::factory()->connected()->create(['user_id' => $this->recipient->id, 'encryption_mode' => 'none']);
        $this->file = File::factory()->uploaded()->create(['user_id' => $this->owner->id, 'telegram_connection_id' => $this->source->id, 'telegram_account_id' => $this->source->telegram_account_id, 'telegram_message_id' => 71, 'name' => 'shared.txt', 'mime_type' => 'text/plain', 'file_type' => 'text', 'size' => 7, 'checksum' => hash('sha256', 'content'), 'description' => 'private description', 'metadata' => ['private_key' => 'private metadata']]);
        $this->sourceDriver = new FakeTelegramStorageDriver;
        $this->sourceDriver->contents[71] = 'content';
        $this->destinationDriver = new FakeTelegramStorageDriver;
        $this->app->bind(StorageManager::class, fn () => new class($this->source->id, $this->sourceDriver, $this->destinationDriver) extends StorageManager
        {
            public function __construct(private int $sourceId, private FakeTelegramStorageDriver $source, private FakeTelegramStorageDriver $destination) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $connection->id === $this->sourceId ? $this->source : $this->destination;
            }
        });
        Queue::fake([TelegramOperationJob::class]);
    }

    private function share(array $overrides = []): array
    {
        return $this->actingAs($this->owner)->postJson('/shares', ['name' => 'Share', 'kind' => 'files', 'file_ids' => [$this->file->id], 'audience' => 'link', 'permission' => 'downloader', ...$overrides])->assertCreated()->json('share');
    }

    private function payload(array $overrides = []): array
    {
        return ['connection_id' => $this->destination->id, 'request_id' => (string) Str::uuid(), ...$overrides];
    }

    private function runCopy(int $id): FileOperation
    {
        (new TelegramOperationJob($id))->handle(app(TelegramOperationProcessor::class));

        return FileOperation::query()->findOrFail($id);
    }

    public function test_destination_quota_rejection_does_not_consume_shared_transfer(): void
    {
        $share = $this->share(['download_limit' => 1]);
        $this->destination->forceFill(['storage_limit_bytes' => 6])->save();
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('shared_file_copies', 0);
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 0]);
        $this->assertDatabaseMissing('files', ['user_id' => $this->recipient->id]);
        Queue::assertNothingPushed();
    }

    public function test_copy_owns_independent_bytes_and_only_consumes_one_transfer_on_replay(): void
    {
        $share = $this->share(['download_limit' => 1]);
        $folder = Directory::factory()->create(['user_id' => $this->recipient->id]);
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $this->actingAs($this->recipient)->get($share['url'])->assertOk()->assertSee('Save to my library');
        $options = $this->getJson('/shared-copy-options')->assertOk()->assertJsonCount(1, 'connections')->assertJsonPath('connections.0.id', $this->destination->id)->assertJsonCount(1, 'directories')->json();
        $data = $this->payload(['directory_id' => $folder->id, 'request_id' => $options['request_id'], 'name' => 'saved.txt']);
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 1]);
        $copy = $this->postJson($path, $data)->assertAccepted()->json();
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 0]);
        $this->postJson($path, $data)->assertAccepted()->assertExactJson($copy);
        $this->postJson($path, [...$data, 'name' => 'different.txt'])->assertConflict();
        $this->postJson($path, $this->payload(['name' => 'second.txt']))->assertForbidden();
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 1]);
        $this->assertDatabaseHas('file_share_events', ['file_share_id' => $share['id'], 'actor_id' => $this->recipient->id, 'event' => 'save_requested']);
        $this->assertDatabaseCount('shared_file_copies', 1);
        Queue::assertPushed(TelegramOperationJob::class, 1);
        $operation = FileOperation::query()->findOrFail($copy['operation_id']);
        $this->assertSame($this->recipient->id, $operation->user_id);
        $this->assertSame(7, $operation->reserved_temp_bytes);
        $this->assertArrayNotHasKey('source_file_id', $operation->metadata);
        $file = File::query()->findOrFail($copy['file_id']);
        $this->assertSame($this->recipient->id, $file->user_id);
        $this->assertSame($this->destination->id, $file->telegram_connection_id);
        $this->assertSame($folder->id, $file->directory_id);
        $this->assertNull($file->metadata);
        $this->assertNull($file->description);
        $this->assertNull($file->telegram_message_id);
        $this->assertNotNull($this->destination->fresh()->encryption_locked_at);
        $this->assertSame('completed', $this->runCopy($operation->id)->status->value);
        $file->refresh();
        $this->assertSame('content', $this->destinationDriver->contents[$file->telegram_message_id]);
        $this->assertNotSame($this->file->telegram_message_id, $file->telegram_message_id);
        $this->assertSame(0, $operation->fresh()->reserved_temp_bytes);
        $this->assertSame('download', $this->sourceDriver->calls[0]['method']);
        $this->assertSame('upload', $this->destinationDriver->calls[0]['method']);
        $this->actingAs($this->owner)->deleteJson('/shares/'.$share['id'])->assertNoContent();
        $this->file->forceDelete();
        $this->actingAs($this->recipient)->getJson('/file-operations?ids[]='.$operation->id)->assertOk()->assertJsonPath('operations.0.status', 'completed');
        $this->assertDatabaseHas('files', ['id' => $file->id, 'user_id' => $this->recipient->id, 'status' => 'uploaded']);
    }

    public function test_password_recipient_and_downloader_access_are_required(): void
    {
        $share = $this->share(['audience' => 'recipient', 'recipient_email' => $this->recipient->email, 'password' => 'strong-password']);
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $this->actingAs(User::factory()->create())->postJson($path, $this->payload())->assertForbidden();
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertForbidden();
        $this->postJson($share['url'].'/unlock', ['password' => 'strong-password'])->assertOk();
        $this->postJson($path, $this->payload())->assertAccepted();
        $viewer = $this->share(['permission' => 'viewer']);
        $this->actingAs($this->recipient)->postJson($viewer['url'].'/files/'.$this->file->id.'/save', $this->payload())->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create())->postJson($path, $this->payload())->assertForbidden();
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->postJson($path, $this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('shared_file_copies', 1);
    }

    public function test_destination_scope_encryption_duplicate_names_and_quota_rollback(): void
    {
        $share = $this->share();
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $foreignFolder = Directory::factory()->create(['user_id' => $this->owner->id]);
        $protected = TelegramConnection::factory()->connected()->create(['user_id' => $this->recipient->id, 'encryption_mode' => 'contents']);
        $this->actingAs($this->recipient)->postJson($path, $this->payload(['connection_id' => $this->source->id]))->assertNotFound();
        $this->postJson($path, $this->payload(['connection_id' => $protected->id]))->assertNotFound();
        $this->postJson($path, $this->payload(['directory_id' => $foreignFolder->id]))->assertNotFound();
        $this->postJson($path, $this->payload(['name' => '../escape.txt']))->assertUnprocessable();
        File::factory()->create(['user_id' => $this->recipient->id, 'name' => 'shared.txt', 'directory_id' => null, 'size' => 1]);
        $this->postJson($path, $this->payload())->assertUnprocessable();
        config(['telegram.storage.max_user_bytes' => 1]);
        $this->postJson($path, $this->payload(['name' => 'new.txt']))->assertUnprocessable();
        $this->assertDatabaseCount('shared_file_copies', 0);
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 0]);
        Queue::assertNothingPushed();
    }

    public function test_revoked_share_and_changed_password_stop_worker_before_reading_source(): void
    {
        $share = $this->share(['password' => 'original-password']);
        $this->actingAs($this->recipient)->postJson($share['url'].'/unlock', ['password' => 'original-password'])->assertOk();
        $copy = $this->postJson($share['url'].'/files/'.$this->file->id.'/save', $this->payload())->assertAccepted()->json();
        $this->actingAs($this->owner)->deleteJson('/shares/'.$share['id'])->assertNoContent();
        $operation = $this->runCopy($copy['operation_id']);
        $this->assertSame('failed', $operation->status->value);
        $this->assertSame(0, $operation->reserved_temp_bytes);
        $this->assertSame([], $this->sourceDriver->calls);
        $this->assertSame([], $this->destinationDriver->calls);
        $this->assertDatabaseHas('files', ['id' => $copy['file_id'], 'status' => 'failed']);
        $second = $this->share(['password' => 'original-password']);
        $this->actingAs($this->recipient)->postJson($second['url'].'/unlock', ['password' => 'original-password'])->assertOk();
        $copy = $this->postJson($second['url'].'/files/'.$this->file->id.'/save', $this->payload(['name' => 'second.txt']))->assertAccepted()->json();
        DB::table('file_shares')->where('id', $second['id'])->update(['password_hash' => bcrypt('new-password')]);
        $this->assertSame('failed', $this->runCopy($copy['operation_id'])->status->value);
        $this->assertSame([], $this->sourceDriver->calls);
    }

    public function test_workspace_folder_acl_revocation_blocks_new_copy_and_reserved_worker_source(): void
    {
        $root = Directory::factory()->forUser($this->owner)->create();
        $folder = Directory::factory()->forParent($root)->create();
        $this->file->update(['directory_id' => $folder->id]);
        $workspace = $this->actingAs($this->owner)->postJson('/workspaces', ['name' => 'Team', 'directory_id' => $root->id, 'connection_id' => $this->source->id])->assertCreated()->json('id');
        $url = '/workspaces/'.$workspace;
        $invite = $this->postJson($url.'/members', ['email' => $this->recipient->email, 'role' => 'downloader'])->assertAccepted()->json('id');
        $this->actingAs($this->recipient)->postJson('/workspaces/invitations/'.$invite.'/respond', ['decision' => 'accept'])->assertNoContent();
        $path = $url.'/files/'.$this->file->id.'/save';
        $copy = $this->postJson($path, $this->payload())->assertAccepted()->json();
        $this->actingAs($this->owner)->putJson($url.'/folders/'.$folder->id.'/access/'.$this->recipient->id, ['maximum_role' => 'viewer'])->assertNoContent();
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertForbidden();
        $operation = $this->runCopy($copy['operation_id']);
        $this->assertSame('failed', $operation->status->value);
    }

    public function test_workspace_requires_download_role_and_revocation_blocks_worker(): void
    {
        $folder = Directory::factory()->create(['user_id' => $this->owner->id]);
        $this->file->update(['directory_id' => $folder->id]);
        $workspace = $this->actingAs($this->owner)->postJson('/workspaces', ['name' => 'Team', 'directory_id' => $folder->id, 'connection_id' => $this->source->id])->assertCreated()->json('id');
        $members = '/workspaces/'.$workspace.'/members';
        $invitation = $this->postJson($members, ['email' => $this->recipient->email, 'role' => 'viewer'])->assertAccepted()->json('id');
        $this->actingAs($this->recipient)->postJson('/workspaces/invitations/'.$invitation.'/respond', ['decision' => 'accept'])->assertNoContent();
        $path = '/workspaces/'.$workspace.'/files/'.$this->file->id.'/save';
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertForbidden();
        $this->actingAs($this->owner)->postJson($members, ['email' => $this->recipient->email, 'role' => 'downloader'])->assertNoContent();
        $copy = $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertAccepted()->json();
        $this->assertDatabaseHas('workspace_events', ['workspace_id' => $workspace, 'actor_id' => $this->recipient->id, 'event' => 'file_save_requested']);
        $this->actingAs($this->owner)->deleteJson($members.'/'.$this->recipient->id)->assertNoContent();
        $this->assertSame('failed', $this->runCopy($copy['operation_id'])->status->value);
        $this->assertSame([], $this->sourceDriver->calls);
    }

    public function test_cancelled_copy_releases_reservation_and_retry_reuses_original_grant(): void
    {
        $share = $this->share(['download_limit' => 1]);
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $data = $this->payload();
        $copy = $this->actingAs($this->recipient)->postJson($path, $data)->assertAccepted()->json();
        $operation = FileOperation::query()->findOrFail($copy['operation_id']);
        $this->actingAs($this->owner)->postJson('/file-operations/'.$operation->id.'/cancel')->assertForbidden();
        $this->actingAs($this->recipient)->postJson('/file-operations/'.$operation->id.'/cancel')->assertAccepted();
        $this->assertSame('cancelled', $operation->fresh()->status->value);
        $this->assertSame(0, $operation->fresh()->reserved_temp_bytes);
        $this->assertSame('cancelled', $this->runCopy($operation->id)->status->value);
        $this->assertSame([], $this->sourceDriver->calls);
        $this->postJson('/file-operations/'.$operation->id.'/retry')->assertAccepted();
        $this->assertSame(7, $operation->fresh()->reserved_temp_bytes);
        $this->assertSame('completed', $this->runCopy($operation->id)->status->value);
        $this->assertSame(0, $operation->fresh()->reserved_temp_bytes);
        $this->assertDatabaseCount('shared_file_copies', 1);
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 1]);
    }

    public function test_source_removal_and_destination_disconnection_stop_pending_copy(): void
    {
        $share = $this->share();
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $first = $this->actingAs($this->recipient)->postJson($path, $this->payload(['name' => 'first.txt']))->assertAccepted()->json();
        $this->file->delete();
        $this->assertSame('failed', $this->runCopy($first['operation_id'])->status->value);
        $this->file->restore();
        $second = $this->postJson($path, $this->payload(['name' => 'second.txt']))->assertAccepted()->json();
        $this->destination->update(['status' => 'disconnected']);
        $this->assertSame('failed', $this->runCopy($second['operation_id'])->status->value);
        $this->assertSame([], $this->sourceDriver->calls);
        $this->assertSame([], $this->destinationDriver->calls);
        $this->assertSame(0, FileOperation::query()->whereIn('id', [$first['operation_id'], $second['operation_id']])->sum('reserved_temp_bytes'));
    }

    public function test_copy_endpoints_protect_sensitive_responses_and_redact_unexpected_errors(): void
    {
        $share = $this->share();
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $this->actingAs($this->recipient)->getJson('/shared-copy-options')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
        $this->postJson($path, $this->payload(['connection_id' => $this->source->id]))->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $secret = 'synthetic-private-copy-exception-detail';
        config(['app.debug' => true]);
        Log::spy();
        $this->mock(SaveSharedFile::class, fn ($mock) => $mock->shouldReceive('fromLink')->once()->andThrow(new \RuntimeException($secret)));
        $this->postJson($path, $this->payload())->assertStatus(500)
            ->assertExactJson(['message' => 'Sharing operation failed.'])->assertDontSee($secret)
            ->assertHeader('Cache-Control', 'no-store, private');
        Log::shouldHaveReceived('error')->once()->with('Sharing operation failed.', ['exception_type' => \RuntimeException::class]);
        $this->assertDatabaseCount('shared_file_copies', 0);
        Queue::assertNothingPushed();
    }

    public function test_temporary_quota_and_bot_limits_roll_back_transfer_charge(): void
    {
        $share = $this->share();
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        config(['telegram.storage.max_temp_user_bytes' => 6]);
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertUnprocessable();
        config(['telegram.storage.max_temp_user_bytes' => 30 * 1024 ** 2]);
        $this->destination->update(['method' => 'bot']);
        $this->file->update(['size' => 21 * 1024 ** 2]);
        $this->postJson($path, $this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('shared_file_copies', 0);
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 0]);
        Queue::assertNothingPushed();
    }

    public function test_folder_scope_rechecks_real_ancestry_and_source_content_integrity(): void
    {
        $root = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Share', 'path' => 'Share']);
        $forged = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Forged', 'path' => 'Share/Forged']);
        $this->file->update(['directory_id' => $forged->id]);
        $share = $this->actingAs($this->owner)->postJson('/shares', ['name' => 'Folder', 'kind' => 'folder', 'directory_id' => $root->id, 'audience' => 'link', 'permission' => 'downloader'])->assertCreated()->json('share');
        $path = $share['url'].'/files/'.$this->file->id.'/save';
        $this->actingAs($this->recipient)->postJson($path, $this->payload())->assertNotFound();
        $this->file->update(['directory_id' => $root->id]);
        $copy = $this->postJson($path, $this->payload())->assertAccepted()->json();
        $this->sourceDriver->contents[71] = 'changed';
        $this->assertSame('failed', $this->runCopy($copy['operation_id'])->status->value);
        $this->assertSame([], $this->destinationDriver->calls);
        $this->assertSame(0, FileOperation::query()->findOrFail($copy['operation_id'])->reserved_temp_bytes);
    }
}
