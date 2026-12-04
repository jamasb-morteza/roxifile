<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\AccessFileShare;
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
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FileSharingTest extends TestCase
{
    use RefreshDatabase;

    private function file(User $owner, array $attributes = []): File
    {
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);

        return File::factory()->uploaded()->create([
            'user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id,
            'name' => 'report.pdf', 'mime_type' => 'application/pdf', 'size' => 7, ...$attributes,
        ]);
    }

    private function payload(File $file, array $attributes = []): array
    {
        return ['name' => 'Test share', 'kind' => 'files', 'file_ids' => [$file->id], 'audience' => 'link', 'permission' => 'downloader', ...$attributes];
    }

    private function guest(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
    }

    private function prepared(File $file): void
    {
        $path = 'telegram-download/share-test-'.$file->id;
        Storage::disk('local')->put($path, 'content');
        $file->update(['checksum' => hash('sha256', 'content')]);
        FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => $path, 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
    }

    public function test_password_link_uses_hashed_token_and_limits_transfers_atomically(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $owner = User::factory()->create();
        $file = $this->file($owner);
        $this->prepared($file);
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file, ['password' => 'strong-password', 'download_limit' => 1]))
            ->assertCreated()->json('share');
        $url = $share['url'];
        $token = basename($url);
        $row = DB::table('file_shares')->find($share['id']);
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, $row->encrypted_token);
        $this->assertNotSame('strong-password', $row->password_hash);
        $this->guest();
        $this->get($url)->assertOk()->assertDontSee($file->name)->assertHeader('Cache-Control', 'no-store, private');
        $path = $url.'/files/'.$file->id;
        $this->postJson($path.'/download')->assertForbidden();
        $this->postJson($url.'/unlock', ['password' => 'wrong-password'])->assertUnprocessable();
        $this->postJson($url.'/unlock', ['password' => 'strong-password'])->assertOk();
        $this->get($url)->assertOk()->assertSee($file->name)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->postJson($path.'/prepare')->assertAccepted();
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('ready', true);
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 0]);
        $response = $this->post($path.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('content', $response->streamedContent());
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->postJson($path.'/download')->assertForbidden();
        $this->assertDatabaseHas('file_shares', ['id' => $share['id'], 'download_count' => 1]);
        $this->actingAs($owner)->getJson('/shares/'.$share['id'].'/activity')->assertOk()->assertJsonPath('events.0.event', 'download');
        $this->deleteJson('/shares/'.$share['id'])->assertNoContent();
        $this->guest();
        $this->get($url)->assertNotFound();
        $this->postJson($path.'/download')->assertNotFound();
    }

    public function test_quota_snapshot_requires_access_and_tracks_actual_authorized_transfers_only(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $file = $this->file($owner, ['mime_type' => 'text/plain']);
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file, [
            'audience' => 'recipient', 'recipient_email' => $recipient->email,
            'password' => 'strong-password', 'download_limit' => 2,
        ]))->assertCreated()->json('share');
        $url = $share['url'];
        $path = $url.'/files/'.$file->id;
        $this->guest();
        $this->getJson($url.'/quota')->assertForbidden()->assertHeader('Cache-Control', 'no-store, private')->assertJsonMissingPath('remaining');
        $this->actingAs($recipient)->getJson($url.'/quota')->assertForbidden()->assertJsonMissingPath('remaining');
        $this->postJson($url.'/unlock', ['password' => 'strong-password'])->assertOk();
        $this->get($url)->assertOk()->assertSee('Refresh remaining transfers')->assertSee('Preview is not copy protection');
        $this->getJson($url.'/quota')->assertOk()->assertExactJson(['remaining' => 2])->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->postJson($path.'/download')->assertConflict();
        $this->getJson($url.'/quota')->assertExactJson(['remaining' => 2]);
        $this->prepared($file);
        $this->postJson($path.'/prepare', ['preview' => true])->assertAccepted();
        $this->getJson($path.'/status?preview=1')->assertOk()->assertJsonPath('ready', true);
        $this->getJson($url.'/quota')->assertExactJson(['remaining' => 2]);
        $this->post($path.'/download', ['preview' => 1])->assertOk();
        $this->getJson($url.'/quota')->assertExactJson(['remaining' => 1]);
        $this->post($path.'/download')->assertOk();
        $this->getJson($url.'/quota')->assertExactJson(['remaining' => 0]);
        $this->postJson($path.'/download')->assertForbidden();
        $this->assertSame(2, (int) DB::table('file_shares')->where('id', $share['id'])->value('download_count'));
        $this->assertSame(2, DB::table('file_share_events')->where('file_share_id', $share['id'])->whereIn('event', ['preview', 'download'])->count());
        $this->actingAs($owner)->putJson('/shares/'.$share['id'], [
            'name' => 'Updated', 'audience' => 'recipient', 'recipient_email' => $recipient->email,
            'permission' => 'downloader', 'download_limit' => null, 'password' => 'new-password',
        ])->assertOk();
        $this->actingAs($recipient)->getJson($url.'/quota')->assertForbidden()->assertJsonMissingPath('remaining');
        $this->postJson($url.'/unlock', ['password' => 'new-password'])->assertOk();
        $this->getJson($url.'/quota')->assertExactJson(['remaining' => null]);
        $this->actingAs($owner)->deleteJson('/shares/'.$share['id'])->assertNoContent();
        $this->actingAs($recipient)->getJson($url.'/quota')->assertNotFound()->assertJsonMissingPath('remaining');
    }

    public function test_folder_links_recheck_live_nested_membership_and_exclude_encrypted_files(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $owner = User::factory()->create();
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Shared', 'path' => 'Shared']);
        $child = Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $root->id, 'name' => 'Nested', 'path' => 'Shared/Nested']);
        $outside = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Shared2', 'path' => 'Shared2']);
        $file = $this->file($owner, ['directory_id' => $child->id, 'name' => 'nested.pdf']);
        $foreign = $this->file($owner, ['directory_id' => $outside->id, 'name' => 'outside.pdf']);
        $encrypted = $this->file($owner, ['directory_id' => $child->id, 'encryption_header' => 'ROXIF001', 'name' => 'private-secret']);
        $this->prepared($file);
        $url = $this->actingAs($owner)->postJson('/shares', ['name' => 'Folder', 'kind' => 'folder', 'directory_id' => $root->id, 'audience' => 'link', 'permission' => 'downloader'])->assertCreated()->json('share.url');
        $this->guest();
        $this->get($url)->assertOk()->assertSee('Nested')->assertDontSee('outside.pdf');
        $this->get($url.'?directory_id='.$child->id)->assertOk()->assertSee('nested.pdf')->assertDontSee('private-secret');
        $this->get($url.'?directory_id='.$outside->id)->assertNotFound();
        foreach ([$foreign, $encrypted] as $denied) {
            $this->postJson($url.'/files/'.$denied->id.'/prepare')->assertNotFound();
            $this->postJson($url.'/files/'.$denied->id.'/download')->assertNotFound();
        }
        $file->update(['directory_id' => $outside->id]);
        $this->postJson($url.'/files/'.$file->id.'/download')->assertNotFound();
        $file->update(['directory_id' => $child->id]);
        $file->delete();
        $this->postJson($url.'/files/'.$file->id.'/download')->assertNotFound();
        $root->delete();
        $this->get($url)->assertNotFound();
    }

    public function test_recipient_permissions_and_password_changes_are_checked_on_every_request(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->withoutVite();
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $other = User::factory()->create();
        $file = $this->file($owner);
        $this->prepared($file);
        $settings = ['audience' => 'recipient', 'recipient_email' => $recipient->email, 'permission' => 'viewer', 'password' => 'old-password'];
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file, $settings))->assertCreated()->json('share');
        $url = $share['url'];
        $path = $url.'/files/'.$file->id;
        $this->actingAs($other)->get($url)->assertOk()->assertDontSee($file->name);
        $this->postJson($url.'/unlock', ['password' => 'old-password'])->assertForbidden();
        $this->putJson('/shares/'.$share['id'], ['name' => 'Denied', ...$settings])->assertNotFound();
        $this->deleteJson('/shares/'.$share['id'])->assertNotFound();
        $this->getJson('/shares/'.$share['id'].'/activity')->assertNotFound();
        $this->actingAs($recipient)->get('/shares')->assertInertia(fn (AssertableInertia $page) => $page->where('received.data.0.id', $share['id'])->has('owned.data', 0)->etc());
        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''])->get('/shares')->assertOk()->assertJsonPath('component', 'shares/Index')->assertJsonPath('props.received.data.0.id', $share['id']);
        $this->flushHeaders();
        $this->postJson($url.'/unlock', ['password' => 'old-password'])->assertOk();
        $this->postJson($path.'/download')->assertForbidden();
        $response = $this->post($path.'/download', ['preview' => 1])->assertOk();
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->actingAs($owner)->putJson('/shares/'.$share['id'], ['name' => 'Updated', ...$settings, 'password' => 'new-password'])->assertOk();
        $this->actingAs($recipient)->postJson($path.'/download', ['preview' => true])->assertForbidden();
        $this->postJson($url.'/unlock', ['password' => 'new-password'])->assertOk();
        $file->update(['mime_type' => 'text/html']);
        $this->postJson($path.'/download', ['preview' => true])->assertForbidden();
    }

    public function test_expired_links_and_invalid_targets_are_rejected_without_worker_access(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Queue::fake([TelegramOperationJob::class]);
        $owner = User::factory()->create();
        $file = $this->file($owner);
        $other = $this->file(User::factory()->create());
        $encrypted = $this->file($owner, ['encryption_header' => 'ROXIF001']);
        $this->actingAs($owner);
        foreach ([$other, $encrypted] as $denied) {
            $this->postJson('/shares', $this->payload($file, ['file_ids' => [$file->id, $denied->id]]))->assertUnprocessable();
        }
        $this->postJson('/shares', $this->payload($file, ['download_limit' => 0]))->assertUnprocessable();
        $this->postJson('/shares', $this->payload($file, ['expires_at' => now()->subDay()->toIso8601String()]))->assertUnprocessable();
        $share = $this->postJson('/shares', $this->payload($file, ['expires_at' => now()->addMinute()->toIso8601String()]))->assertCreated()->json('share');
        $url = $share['url'];
        $this->guest();
        $this->travel(2)->minutes();
        $this->get($url)->assertNotFound();
        $this->postJson($url.'/files/'.$file->id.'/prepare')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_collection_prepares_download_in_worker_and_does_not_grant_owner_api_access(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Queue::fake([TelegramOperationJob::class]);
        $owner = User::factory()->create();
        $first = $this->file($owner);
        $second = $this->file($owner, ['name' => 'second.pdf']);
        $third = $this->file($owner, ['name' => 'unshared.pdf']);
        $url = $this->actingAs($owner)->postJson('/shares', $this->payload($first, ['file_ids' => [$first->id, $second->id]]))
            ->assertCreated()->json('share.url');
        $this->guest();
        $this->get($url)->assertOk()->assertSee('second.pdf')->assertDontSee('unshared.pdf');
        $this->postJson($url.'/files/'.$third->id.'/prepare')->assertNotFound();
        $this->postJson($url.'/files/'.$first->id.'/prepare')->assertAccepted();
        $operation = FileOperation::query()->where('file_id', $first->id)->where('operation', 'download')->firstOrFail();
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $operation->id);
        $this->getJson($url.'/files/'.$first->id.'/status')->assertOk()->assertJsonPath('ready', false);
        $this->postJson($url.'/files/'.$first->id.'/download')->assertConflict();
        $this->assertDatabaseHas('file_shares', ['download_count' => 0]);
        $this->get('/files/'.$first->id.'/download')->assertRedirect(route('login'));
    }

    public function test_corrupt_prepared_download_retries_without_delivery_and_keeps_original_checksum(): void
    {
        $owner = User::factory()->create();
        $bytes = 'correct';
        $file = $this->file($owner, ['mime_type' => 'text/plain', 'checksum' => hash('sha256', $bytes)]);
        $driver = new FakeTelegramStorageDriver;
        $driver->contents[$file->telegram_message_id] = 'damaged';
        $this->app->bind(StorageManager::class, fn () => new class($driver) extends StorageManager
        {
            public function __construct(private readonly FakeTelegramStorageDriver $driver) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $this->driver;
            }
        });
        Queue::fake([TelegramOperationJob::class]);
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file, ['download_limit' => 1]))->assertCreated()->json('share');
        $this->guest();
        $path = $share['url'].'/files/'.$file->id;

        $this->postJson($path.'/prepare')->assertAccepted();
        $operation = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')->sole();
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
        $operation->refresh();
        $this->assertSame('retrying', $operation->status->value);
        $this->assertStringContainsString('[download_integrity]', $operation->error);
        $this->assertArrayNotHasKey('downloaded_path', $operation->metadata);
        $this->assertSame([], Storage::disk('local')->files('telegram-download'));
        $this->getJson($path.'/status')->assertExactJson(['ready' => false, 'status' => 'retrying']);
        $this->postJson($path.'/download')->assertConflict();
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 1]);
        $this->postJson($path.'/prepare')->assertAccepted();
        $this->assertDatabaseCount('file_operations', 1);

        $driver->contents[$file->telegram_message_id] = $bytes;
        $this->travelTo($operation->available_at);
        (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));

        $this->assertSame(2, $operation->refresh()->attempts);
        $this->assertSame('completed', $operation->status->value);
        $this->assertSame(hash('sha256', $bytes), $file->refresh()->checksum);
        $this->getJson($path.'/status')->assertExactJson(['ready' => true, 'status' => 'completed']);
        $this->assertSame($bytes, $this->post($path.'/download')->assertOk()->streamedContent());
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 0]);
        Queue::assertPushed(TelegramOperationJob::class, 2);
    }

    public function test_expired_cache_and_disabled_connection_prevent_delivery_without_charging(): void
    {
        $owner = User::factory()->create();
        $file = $this->file($owner, ['mime_type' => 'text/plain']);
        $this->prepared($file);
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file, ['download_limit' => 1]))->assertCreated()->json('share');
        $this->guest();
        $path = $share['url'].'/files/'.$file->id;
        $this->travel(16)->minutes();

        $this->getJson($path.'/status')->assertExactJson(['ready' => false, 'status' => 'completed']);
        $this->postJson($path.'/download')->assertGone();
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 1]);
        $file->connection->update(['status' => 'disabled']);
        Queue::fake([TelegramOperationJob::class]);

        $this->get($share['url'])->assertOk()->assertDontSee($file->name);
        $this->postJson($path.'/prepare')->assertNotFound();
        $this->getJson($path.'/status')->assertNotFound();
        $this->postJson($path.'/download')->assertNotFound();
        $this->getJson($share['url'].'/quota')->assertExactJson(['remaining' => 1]);
        Queue::assertNothingPushed();
    }

    public function test_public_share_errors_are_protected_and_unexpected_failures_are_redacted(): void
    {
        $url = '/s/'.str_repeat('f', 64);
        $this->get($url)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->getJson($url.'/files/1/status')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_public_share_debug_failure_does_not_disclose_sensitive_exception(): void
    {
        config(['app.debug' => true]);
        $this->mock(AccessFileShare::class)->shouldReceive('resolve')->once()
            ->andThrow(new \RuntimeException('private-share-fixture-secret'));
        Log::spy();
        $this->get('/s/'.str_repeat('f', 64))->assertStatus(500)
            ->assertSeeText('Sharing operation failed.')->assertDontSee('private-share-fixture-secret')
            ->assertHeader('Cache-Control', 'no-store, private');
        Log::shouldHaveReceived('error')->once()
            ->with('Sharing operation failed.', ['exception_type' => \RuntimeException::class]);
    }

    public function test_deleting_owner_share_cannot_prepare_or_download(): void
    {
        $owner = User::factory()->create();
        $file = $this->file($owner);
        $share = $this->actingAs($owner)->postJson('/shares', $this->payload($file))->assertCreated()->json('share');
        $this->guest();
        $owner->forceFill(['deletion_requested_at' => now()])->save();
        Queue::fake([TelegramOperationJob::class]);
        $this->get($share['url'])->assertNotFound();
        $this->postJson($share['url'].'/files/'.$file->id.'/prepare')->assertNotFound();
        $this->postJson($share['url'].'/files/'.$file->id.'/download')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_password_attempts_are_throttled(): void
    {
        $owner = User::factory()->create();
        $file = $this->file($owner);
        $url = $this->actingAs($owner)->postJson('/shares', $this->payload($file, ['password' => 'strong-password']))->assertCreated()->json('share.url');
        $this->guest();
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->postJson($url.'/unlock', ['password' => 'wrong-password'])->assertUnprocessable();
        }
        $this->postJson($url.'/unlock', ['password' => 'strong-password'])->assertTooManyRequests();
    }
}
