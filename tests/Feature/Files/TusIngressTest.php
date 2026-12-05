<?php

namespace Tests\Feature\Files;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use App\Domains\Files\Actions\CleanupUserStorage;
use App\Domains\Files\Actions\ForwardResumableUploadPart;
use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\EncryptedFileFormat;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Files\Services\ResumableUploadAdmission;
use App\Domains\Identity\Actions\DeleteUserProfile;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Actions\ManageTelegramConnection;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\NativeIpcRecoveryRequired;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\RuntimeNotAvailable;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
use danog\MadelineProto\FileRedirect;
use danog\MadelineProto\RPCErrorException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Revolt\EventLoop;
use Tests\TestCase;

class TusIngressTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id]);
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true]);
        $this->actingAs($this->owner);
    }

    private function createUpload(int $length = 8, ?int $connection = null, ?string $metadata = null): TestResponse
    {
        return $this->call('POST', '/files/tus', [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_LENGTH' => (string) $length,
            'HTTP_UPLOAD_METADATA' => $metadata ?? 'connection_id '.base64_encode((string) ($connection ?? $this->connection->id)).',filename '.base64_encode('fixture.bin'),
            'CONTENT_LENGTH' => '0',
        ], '');
    }

    private function patchBytes(string $location, int $offset, string $bytes, string $type = 'application/offset+octet-stream'): TestResponse
    {
        return $this->call('PATCH', $location, [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => (string) $offset,
            'CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => (string) strlen($bytes),
        ], $bytes);
    }

    private function headUpload(string $url): TestResponse
    {
        return $this->call('HEAD', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0']);
    }

    private function terminate(string $url): TestResponse
    {
        return $this->call('DELETE', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0']);
    }

    private function spoolPath(ResumableUpload $upload): string
    {
        return Storage::disk('local')->path('tus-spool/'.$upload->id);
    }

    public function test_admission_pause_preserves_existing_ingress_retry_and_cleanup(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $before = $upload->getAttributes();
        $admission = app(ResumableUploadAdmission::class);
        $this->artisan('files:tus-admission', ['action' => 'pause'])->assertSuccessful();
        $this->artisan('files:tus-admission', ['action' => 'pause'])->assertSuccessful();
        $this->assertSame($before, $upload->fresh()->getAttributes());
        $this->assertTrue($admission->paused());
        $this->assertFalse($admission->status()['drained']);
        $this->assertSame(1, $admission->status()['receiving']);
        $this->createUpload()->assertStatus(503)->assertHeader('Roxi-Tus-Admission', 'paused')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('resumable_uploads', 1);
        $this->headUpload($url)->assertNoContent()->assertHeader('Upload-Offset', '4');
        $this->getJson('/files/tus', ['Tus-Resumable' => '1.0.0'])->assertOk()->assertJsonCount(1, 'transfers');
        $this->patchBytes($url, 4, 'efgh')->assertNoContent()->assertHeader('Upload-Offset', '8');
        $upload->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'timeout', 'telegram_attempts' => 5])->save();
        $this->call('POST', $url.'/retry', [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0'], '')->assertNoContent();
        $action = $this->fakePartTransport(fn () => true);
        $claim = $action->claim();
        $this->assertNotNull($claim);
        $this->assertSame(1, $admission->status()['active_leases']);
        $action->forward($claim);
        $this->assertSame('parts_ready', $upload->fresh()->telegram_state);
        $this->assertSame(hash('sha256', 'abcdefgh'), $upload->fresh()->checksum);
        $this->assertFalse($admission->status()['drained']);
        $this->terminate($url)->assertNoContent();
        $this->assertTrue($admission->status()['drained']);
        $this->artisan('files:tus-admission', ['action' => 'resume'])->assertSuccessful();
        $this->assertFalse($admission->paused());
        $this->assertFalse($admission->status()['drained']);
        $next = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->terminate($next)->assertNoContent();
        $this->artisan('files:tus-admission', ['action' => 'invalid'])->assertExitCode(2);
    }

    public function test_admission_pause_rejects_protected_registration_but_preserves_ciphertext(): void
    {
        [$bytes, $data] = $this->protectedFixture();
        $headers = ['Tus-Resumable' => '1.0.0'];
        $url = $this->postJson('/files/tus/register', $data, $headers)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, substr($bytes, 0, 64))->assertNoContent();
        app(ResumableUploadAdmission::class)->setPaused(true);
        $this->postJson('/files/tus/register', $data, $headers)->assertStatus(503)->assertHeader('Roxi-Tus-Admission', 'paused');
        $this->assertDatabaseCount('resumable_uploads', 1);
        $this->headUpload($url)->assertNoContent()->assertHeader('Upload-Offset', '64');
        $this->patchBytes($url, 64, substr($bytes, 64))->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $this->assertSame(hash('sha256', $bytes), $upload->checksum);
        $this->assertSame($bytes, file_get_contents($this->spoolPath($upload).'/payload'));
        $this->terminate($url)->assertNoContent();
        $this->assertTrue(app(ResumableUploadAdmission::class)->status()['drained']);
    }

    public function test_owner_can_retry_exhausted_transport_without_reuploading_or_resetting_checkpoint(): void
    {
        config(['resumable-upload.forward_enabled' => true]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $row->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'timeout',
            'telegram_attempts' => 5, 'telegram_pending_digest' => hash('sha256', 'abcdefgh')])->save();
        $before = $row->fresh();
        $retry = fn () => $this->call('POST', $url.'/retry', [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0'], '');
        $this->actingAs(User::factory()->create());
        $retry()->assertNotFound();
        $this->actingAs($this->owner);
        $row->forceFill(['telegram_error' => 'unauthorized'])->save();
        $retry()->assertConflict();
        $row->forceFill(['telegram_error' => 'timeout', 'telegram_lease_token' => (string) Str::uuid(), 'telegram_lease_expires_at' => now()->addMinute()])->save();
        $retry()->assertConflict();
        $row->forceFill(['telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
        $retry()->assertNoContent()->assertHeader('Upload-Offset', '8')->assertHeader('Roxi-Telegram-State', 'retrying');
        $after = $row->fresh();
        $this->assertSame(0, $after->telegram_attempts);
        $this->assertSame($before->telegram_pending_digest, $after->telegram_pending_digest);
        $this->assertSame($before->telegram_generation, $after->telegram_generation);
        $this->assertTrue($before->expires_at->equalTo($after->expires_at));
        $this->assertSame('abcdefgh', file_get_contents($this->spoolPath($row).'/payload'));
        $retry()->assertConflict();
        $this->terminate($url)->assertNoContent();
    }

    public function test_retry_body_is_bounded_and_reserved_publication_identity_is_preserved(): void
    {
        config(['resumable-upload.forward_enabled' => true]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $row->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'timeout',
            'telegram_attempts' => 5, 'publication_random_id' => 12345])->save();
        $retry = fn (array $headers = [], string $body = '') => $this->call('POST', $url.'/retry', [], [], [],
            ['HTTP_TUS_RESUMABLE' => '1.0.0', ...$headers], $body);
        $retry(['CONTENT_LENGTH' => '999999999'])->assertStatus(413);
        $retry(['CONTENT_LENGTH' => 'invalid'])->assertStatus(413);
        $retry([], 'x')->assertStatus(400);
        $retry(['CONTENT_LENGTH' => '0'], 'x')->assertStatus(400);
        $this->assertSame(5, $row->fresh()->telegram_attempts);
        $row->forceFill(['publication_candidate_message_id' => 123])->save();
        $retry()->assertConflict();
        $row->forceFill(['publication_candidate_message_id' => null, 'publication_started_at' => now()])->save();
        $retry()->assertConflict();
        $row->forceFill(['publication_started_at' => null, 'publication_document_id' => 456])->save();
        $retry()->assertConflict();
        $row->forceFill(['publication_document_id' => null, 'publication_mime' => 'application/octet-stream'])->save();
        $retry()->assertConflict();
        $row->forceFill(['publication_mime' => null])->save();
        $retry()->assertNoContent();
        $this->assertSame(12345, $row->fresh()->publication_random_id);
        $this->assertSame(0, $row->fresh()->telegram_attempts);
        $this->terminate($url)->assertNoContent();
    }

    public function test_retry_rejects_expired_revoked_disabled_and_missing_source(): void
    {
        config(['resumable-upload.forward_enabled' => true]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $row->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'network', 'telegram_attempts' => 5])->save();
        $retry = fn () => $this->call('POST', $url.'/retry', [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0'], '');
        $expiry = $row->expires_at;
        $row->forceFill(['expires_at' => now()->subSecond()])->save();
        $retry()->assertGone();
        $row->forceFill(['expires_at' => $expiry])->save();
        config(['resumable-upload.forward_enabled' => false]);
        $retry()->assertNotFound();
        config(['resumable-upload.forward_enabled' => true, 'resumable-upload.allow_plaintext' => false]);
        $retry()->assertForbidden();
        config(['resumable-upload.allow_plaintext' => true]);
        $chat = $this->connection->chat_id;
        $this->connection->update(['chat_id' => $chat + 1]);
        $retry()->assertConflict();
        $this->connection->update(['chat_id' => $chat]);
        file_put_contents($this->spoolPath($row).'/payload', 'abc');
        $retry()->assertServerError();
        $this->assertSame(5, $row->fresh()->telegram_attempts);
        $this->assertSame('failed', $row->fresh()->telegram_state);
        $this->terminate($url)->assertNoContent();
    }

    public function test_transfer_list_is_owner_scoped_redacted_and_feature_gated(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $list = fn () => $this->getJson('/files/tus', ['Tus-Resumable' => '1.0.0']);
        $list()->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['transfers' => [[
                'id' => $row->id, 'name' => 'fixture.bin', 'encrypted' => false,
                'length' => 8, 'received' => 4, 'acknowledged' => 0,
                'total_acknowledged' => 0, 'parallel' => null, 'publication_confirmed' => false,
                'retry_at' => null, 'actions' => ['retry' => false, 'cancel' => true, 'clear' => false],
                'state' => 'receiving', 'telegram_state' => 'waiting', 'generation' => 1,
                'media_dc' => null, 'redirect_dc' => null,
                'expires_at' => $row->expires_at->toIso8601String(),
            ]], 'truncated' => false]);
        $this->actingAs(User::factory()->create());
        $list()->assertOk()->assertExactJson(['transfers' => [], 'truncated' => false]);
        $this->actingAs($this->owner);
        config(['resumable-upload.enabled' => false]);
        $list()->assertNotFound();
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => false]);
        $list()->assertOk()->assertJsonCount(0, 'transfers');
        config(['resumable-upload.allow_plaintext' => true]);
        $chat = $this->connection->chat_id;
        $this->connection->update(['chat_id' => $chat + 1]);
        $list()->assertOk()->assertJsonCount(0, 'transfers');
        $this->connection->update(['chat_id' => $chat]);
        $expiry = $row->expires_at;
        $row->forceFill(['expires_at' => now()->subSecond()])->save();
        $list()->assertOk()->assertJsonCount(0, 'transfers');
        $row->forceFill(['expires_at' => $expiry])->save();
        $this->getJson('/files/tus')->assertStatus(412);
        $this->terminate($url)->assertNoContent();
    }

    public function test_transfer_list_hides_soft_deleted_destinations_and_expired_receipts(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $record = ResumableUpload::query()->sole();
        $list = fn () => $this->getJson('/files/tus', ['Tus-Resumable' => '1.0.0']);
        $this->connection->delete();
        $list()->assertOk()->assertJsonCount(0, 'transfers');
        $this->headUpload($url)->assertNotFound();
        $this->connection->restore();
        $list()->assertOk()->assertJsonCount(1, 'transfers');
        $record->forceFill(['state' => 'cleaned', 'telegram_state' => 'published',
            'publication_started_at' => now()->subDays(2), 'expires_at' => now()->subSecond()])->save();
        $list()->assertOk()->assertJsonCount(0, 'transfers');
        $record->forceFill(['state' => 'received', 'telegram_state' => 'needs_review'])->save();
        $list()->assertOk()->assertJsonCount(1, 'transfers');
    }

    public function test_hardlinked_spool_rejects_http_read_write_and_cleanup_until_repaired(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $spool = $this->spoolPath($record);
        $alias = dirname($spool).'/fixture-link';
        link($spool.'/payload', $alias);
        try {
            $this->headUpload($url)->assertServerError()->assertContent('');
            $this->patchBytes($url, 4, 'efgh')->assertServerError();
            $this->assertSame(4, $record->fresh()->offset);
            $this->assertSame('abcd', file_get_contents($alias));
            $this->terminate($url)->assertServerError();
            $this->assertSame('abcd', file_get_contents($alias));
        } finally {
            unlink($alias);
        }
        $this->assertDatabaseHas('resumable_uploads', ['id' => $record->id]);
    }

    public function test_transfer_list_never_returns_protected_metadata_or_transport_secrets(): void
    {
        config(['resumable-upload.allow_encrypted' => true]);
        $this->connection->forceFill(['encryption_mode' => 'contents_and_metadata'])->save();
        $row = ResumableUpload::factory()->create([
            'telegram_connection_id' => $this->connection->id,
            'filename' => 'sensitive-name', 'encryption_mode' => 'contents_and_metadata',
            'upload_metadata' => 'secret', 'encryption_header' => 'secret-header',
            'expected_sha256' => str_repeat('a', 64),
        ]);
        $row->forceFill(['telegram_file_id' => 12345, 'telegram_lease_token' => (string) Str::uuid()])->save();
        $this->getJson('/files/tus', ['Tus-Resumable' => '1.0.0'])->assertOk()
            ->assertExactJson(['transfers' => [[
                'id' => $row->id, 'name' => null, 'encrypted' => true,
                'length' => 1024, 'received' => 0, 'acknowledged' => 0,
                'total_acknowledged' => 0, 'parallel' => null, 'publication_confirmed' => false,
                'retry_at' => null, 'actions' => ['retry' => false, 'cancel' => true, 'clear' => false],
                'state' => 'receiving', 'telegram_state' => 'waiting', 'generation' => 1,
                'media_dc' => null, 'redirect_dc' => null,
                'expires_at' => $row->expires_at->toIso8601String(),
            ]], 'truncated' => false]);
    }

    public function test_create_head_patch_resume_and_terminate(): void
    {
        $this->call('OPTIONS', '/files/tus')->assertNoContent()->assertHeader('Tus-Version', '1.0.0');
        $created = $this->createUpload()->assertCreated()->assertHeader('Upload-Offset', '0')->assertHeader('Tus-Resumable', '1.0.0');
        $record = ResumableUpload::query()->sole();
        $url = $created->headers->get('Location');
        $this->assertSame('/files/tus/'.$record->id, $url);
        $this->assertNotNull($this->connection->fresh()->encryption_locked_at);
        $this->headUpload($url)->assertNoContent()->assertHeader('Upload-Length', '8')->assertHeader('Upload-Offset', '0')
            ->assertHeader('Upload-Metadata', $record->upload_metadata);
        $this->patchBytes($url, 0, 'abcd')->assertNoContent()->assertHeader('Upload-Offset', '4');
        $this->patchBytes($url, 0, 'abcd')->assertConflict();
        $this->headUpload($url)->assertHeader('Upload-Offset', '4');
        $this->patchBytes($url, 4, 'efgh')->assertNoContent()->assertHeader('Upload-Offset', '8');
        $this->assertSame('received', $record->fresh()->state);
        $this->assertSame('abcdefgh', file_get_contents($this->spoolPath($record).'/payload'));
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->terminate($url)->assertNoContent();
        $this->headUpload($url)->assertNotFound();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($record));
    }

    public function test_database_offset_wins_after_uncommitted_spool_checkpoint(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        PipelinedUploadSpool::open($this->spoolPath($record))->append(4, 'bad!');
        $this->headUpload($url)->assertHeader('Upload-Offset', '4');
        $this->patchBytes($url, 4, 'efgh')->assertNoContent()->assertHeader('Upload-Offset', '8');
        $this->assertSame('abcdefgh', file_get_contents($this->spoolPath($record).'/payload'));
    }

    public function test_missing_committed_bytes_fail_closed(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        file_put_contents($this->spoolPath($record).'/payload', 'ab');
        $this->headUpload($url)->assertServerError();
        $this->patchBytes($url, 4, 'efgh')->assertServerError();
        $this->assertSame(4, $record->fresh()->offset);
        $this->terminate($url)->assertNoContent();
    }

    public function test_foreign_owner_cannot_read_write_delete_or_create_for_connection(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->actingAs(User::factory()->create());
        $this->headUpload($url)->assertNotFound();
        $this->patchBytes($url, 0, 'abcd')->assertNotFound();
        $this->terminate($url)->assertNotFound();
        $this->createUpload()->assertNotFound();
        $this->assertSame(0, ResumableUpload::query()->sole()->offset);
    }

    public function test_stale_browser_scope_cannot_create_read_mutate_or_retire_own_reservation(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $wrong = app(OfflineScope::class)->forUser(User::factory()->create())['account'];
        $headers = ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_X_ROXIFILE_OFFLINE_SCOPE' => $wrong];
        $this->call('GET', '/files/tus', [], [], [], $headers)->assertConflict()->assertHeader('Cache-Control', 'no-store, private');
        $this->call('POST', '/files/tus', [], [], [], [...$headers, 'HTTP_UPLOAD_LENGTH' => '8',
            'HTTP_UPLOAD_METADATA' => 'connection_id '.base64_encode((string) $this->connection->id).',filename '.base64_encode('fixture.bin')], '')->assertConflict();
        $this->call('HEAD', $url, [], [], [], $headers)->assertConflict();
        $this->call('PATCH', $url, [], [], [], [...$headers, 'HTTP_UPLOAD_OFFSET' => '4',
            'CONTENT_TYPE' => 'application/offset+octet-stream', 'CONTENT_LENGTH' => '4'], 'efgh')->assertConflict();
        $this->call('POST', $url.'/retry', [], [], [], $headers, '')->assertConflict();
        $this->call('DELETE', $url, [], [], [], $headers)->assertConflict();
        $this->assertDatabaseCount('resumable_uploads', 1);
        $this->assertSame(4, $record->fresh()->offset);
        $this->assertSame('abcd', file_get_contents($this->spoolPath($record).'/payload'));
        $this->terminate($url)->assertNoContent();
    }

    public function test_nonempty_or_encoded_control_requests_cannot_retire_a_reservation(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $headers = ['HTTP_TUS_RESUMABLE' => '1.0.0'];
        $this->call('DELETE', $url, [], [], [], [...$headers, 'CONTENT_LENGTH' => '4'], 'body')->assertBadRequest();
        $this->call('DELETE', $url, [], [], [], [...$headers, 'HTTP_CONTENT_ENCODING' => 'gzip'], '')->assertBadRequest();
        $this->assertSame('receiving', $record->fresh()->state);
        $this->assertSame('abcd', file_get_contents($this->spoolPath($record).'/payload'));
        $this->terminate($url)->assertNoContent();
    }

    public function test_revoked_destination_after_claim_does_not_dispatch_native_rpc(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send', 'sendWindow', 'publication')->never();
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertNotNull($claim);
        $this->connection->update(['status' => 'disabled']);
        $action->forward($claim);
        $record->refresh();
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertNull($record->publication_started_at);
        $this->assertSame('abcdefgh', file_get_contents($this->spoolPath($record).'/payload'));
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->terminate($url)->assertNoContent();
    }

    public function test_flags_and_protected_destinations_fail_closed(): void
    {
        config(['resumable-upload.enabled' => false]);
        $this->createUpload()->assertNotFound();
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => false]);
        $this->createUpload()->assertForbidden();
        config(['resumable-upload.allow_plaintext' => true]);
        $this->connection->update(['encryption_mode' => 'contents']);
        $this->createUpload()->assertConflict();
        $this->assertDatabaseCount('resumable_uploads', 0);
    }

    public function test_version_content_type_bounds_and_metadata_are_validated(): void
    {
        $this->call('POST', '/files/tus')->assertStatus(412)->assertHeader('Tus-Version', '1.0.0');
        $this->createUpload(0)->assertBadRequest();
        $this->createUpload(8, metadata: 'connection_id '.base64_encode((string) $this->connection->id).',filename '.base64_encode('../fixture'))->assertBadRequest();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefghi')->assertStatus(413);
        $this->patchBytes($url, 0, 'abcd', 'text/plain')->assertStatus(415);
        $this->headUpload($url)->assertHeader('Upload-Offset', '0');
    }

    public function test_ingress_reservation_counts_towards_existing_quota_and_global_admission(): void
    {
        config(['telegram.storage.max_user_bytes' => 10, 'resumable-upload.max_global_bytes' => 10]);
        $url = $this->createUpload(8)->assertCreated()->headers->get('Location');
        $this->createUpload(3)->assertConflict();
        $this->post('/files/upload', ['connection_id' => $this->connection->id,
            'file' => UploadedFile::fake()->createWithContent('legacy.txt', 'abc')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('files', 0);
        $other = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $other->id]);
        $this->actingAs($other)->createUpload(3, $connection->id)->assertStatus(507);
        $this->actingAs($this->owner)->terminate($url)->assertNoContent();
        $this->actingAs($other)->createUpload(3, $connection->id)->assertCreated();
    }

    public function test_expired_upload_cleanup_removes_spool_and_reservation_even_when_disabled(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $this->travel(25)->hours();
        $this->headUpload($url)->assertStatus(410);
        config(['resumable-upload.enabled' => false]);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($record));
    }

    public function test_maximum_patch_size_and_length_are_bounded(): void
    {
        $size = PipelinedUploadSpool::MAX_CHUNK_BYTES;
        $url = $this->createUpload($size + 1)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', $size + 1))->assertStatus(413);
        $this->headUpload($url)->assertHeader('Upload-Offset', '0');
        $this->patchBytes($url, 0, str_repeat('a', $size))->assertNoContent()->assertHeader('Upload-Offset', (string) $size);
        $this->patchBytes($url, $size, 'z')->assertNoContent()->assertHeader('Upload-Offset', (string) ($size + 1));
        $this->terminate($url)->assertNoContent();
    }

    public function test_directory_ownership_and_destination_identity_are_rechecked(): void
    {
        $foreign = Directory::factory()->create(['user_id' => User::factory()->create()->id]);
        $metadata = 'connection_id '.base64_encode((string) $this->connection->id).',filename '.base64_encode('fixture.bin').',directory_id '.base64_encode((string) $foreign->id);
        $this->createUpload(metadata: $metadata)->assertNotFound();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->connection->update(['chat_id' => $this->connection->chat_id + 1]);
        $this->headUpload($url)->assertConflict();
        $this->patchBytes($url, 0, 'abcd')->assertConflict();
        $this->terminate($url)->assertNoContent();
    }

    public function test_cleanup_failure_retains_reservation_until_safe_to_remove(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcd')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $unrelated = $this->spoolPath($record).'/unexpected';
        file_put_contents($unrelated, 'fixture');
        $this->terminate($url)->assertServerError();
        $this->assertSame('retiring', $record->fresh()->state);
        $this->assertSame('fixture', file_get_contents($unrelated));
        $this->headUpload($url)->assertStatus(410);
        unlink($unrelated);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($record));
    }

    public function test_connection_deletion_refuses_to_abandon_a_reserved_upload(): void
    {
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        try {
            app(ManageTelegramConnection::class)->delete($this->connection);
            $this->fail('Connection deletion bypassed the ingress reservation.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame('Cancel resumable uploads before deleting this connection.', $error->getMessage());
        }
        $this->assertNotNull($this->connection->fresh());
        $this->terminate($url)->assertNoContent();
    }

    /** @return array{string, array<string, mixed>} */
    private function protectedFixture(int $size = 23, string $mode = 'contents_and_metadata'): array
    {
        config(['resumable-upload.allow_encrypted' => true, 'resumable-upload.allow_plaintext' => false]);
        $this->connection->update(['encryption_mode' => $mode]);
        $header = 'ROXIF001'.random_bytes(32).pack('JJNN', $size, $this->connection->id, 1048576, 0);
        $bytes = $header.random_bytes($size + 16 * max(1, (int) ceil($size / 1048576)));
        $data = ['connection_id' => $this->connection->id, 'filename' => 'opaque-fixture',
            'length' => strlen($bytes), 'encryption_header' => base64_encode($header), 'expected_sha256' => hash('sha256', $bytes)];
        if ($mode === 'contents_and_metadata') {
            $data['protected_metadata'] = ['version' => 1, 'salt' => base64_encode(random_bytes(32)),
                'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(60000))];
        }

        return [$bytes, $data];
    }

    public function test_protected_registration_resumes_same_ciphertext_with_large_metadata_and_verifies_digest(): void
    {
        [$bytes, $data] = $this->protectedFixture();
        $url = $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '1.0.0'])->assertCreated()->headers->get('Location');
        $record = ResumableUpload::query()->sole();
        $this->assertSame($data['protected_metadata'], $record->protected_metadata);
        $this->assertSame('contents_and_metadata', $record->encryption_mode);
        $this->assertArrayNotHasKey('protected_metadata', $record->toArray());
        $this->headUpload($url)->assertNoContent()->assertHeaderMissing('Upload-Metadata');
        $this->patchBytes($url, 0, substr($bytes, 0, 7))->assertNoContent()->assertHeader('Upload-Offset', '7');
        $this->patchBytes($url, 7, 'not matching')->assertUnprocessable();
        $this->patchBytes($url, 7, substr($bytes, 7, 64))->assertNoContent()->assertHeader('Upload-Offset', '71');
        $this->headUpload($url)->assertHeader('Upload-Offset', '71');
        $this->patchBytes($url, 71, str_repeat('x', strlen($bytes) - 71))->assertStatus(460);
        $this->assertSame('receiving', $record->fresh()->state);
        $this->assertNull($record->fresh()->checksum);
        $this->headUpload($url)->assertHeader('Upload-Offset', '71');
        $this->patchBytes($url, 71, substr($bytes, 71))->assertNoContent();
        $this->assertSame('received', $record->fresh()->state);
        $this->assertSame($data['expected_sha256'], $record->fresh()->checksum);
        $this->assertSame($bytes, file_get_contents($this->spoolPath($record).'/payload'));
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->terminate($url)->assertNoContent();
    }

    public function test_protected_registration_rejects_invalid_wire_contract_without_reservation(): void
    {
        [, $data] = $this->protectedFixture();
        $this->postJson('/files/tus/register', $data)->assertStatus(412);
        $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '0.2.0'])->assertStatus(412);
        foreach (['Content-Encoding' => 'gzip', 'Upload-Defer-Length' => '1', 'Upload-Concat' => 'partial'] as $name => $value) {
            $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '1.0.0', $name => $value])->assertBadRequest();
        }
        $headers = ['HTTP_TUS_RESUMABLE' => '1.0.0', 'CONTENT_TYPE' => 'application/json'];
        $this->call('POST', '/files/tus/register', [], [], [], $headers, '{"broken"')->assertBadRequest();
        $this->call('POST', '/files/tus/register', [], [], [], $headers, '[]')->assertBadRequest();
        $this->call('POST', '/files/tus/register', [], [], [], [...$headers, 'CONTENT_LENGTH' => '131073'], '{}')->assertStatus(413);
        $this->call('POST', '/files/tus/register', [], [], [], [...$headers, 'CONTENT_LENGTH' => '3'], '{}')->assertBadRequest();
        $this->assertDatabaseCount('resumable_uploads', 0);
    }

    public function test_protected_domain_errors_never_flash_or_expose_request_data_with_html_accept(): void
    {
        [, $data] = $this->protectedFixture();
        config(['app.debug' => true]);
        $marker = 'private-fixture-marker';
        $data['filename'] = $marker;
        $this->mock(EncryptedFileFormat::class, function ($mock) use ($marker): void {
            $mock->shouldReceive('inspectHeader')->twice()
                ->andThrow(new \InvalidArgumentException($marker));
        });
        $headers = ['HTTP_TUS_RESUMABLE' => '1.0.0', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'];
        $this->call('POST', '/files/tus/register', [], [], [], $headers, json_encode($data, JSON_THROW_ON_ERROR))
            ->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private')->assertContent('');
        $this->assertNull(session()->getOldInput('filename'));
        $this->assertNull(session()->getOldInput('protected_metadata'));
        $this->call('POST', '/files/tus/register', [], [], [], [...$headers, 'HTTP_ACCEPT' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR))
            ->assertUnprocessable()->assertContent('');
        $this->assertDatabaseCount('resumable_uploads', 0);
    }

    public function test_protected_registration_rejects_foreign_header_plaintext_metadata_and_disabled_gate(): void
    {
        [$bytes, $data] = $this->protectedFixture();
        config(['resumable-upload.allow_encrypted' => false]);
        $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '1.0.0'])->assertNotFound();
        config(['resumable-upload.allow_encrypted' => true]);
        $this->postJson('/files/tus/register', [...$data, 'filename' => 'private.pdf'], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $this->postJson('/files/tus/register', [...$data, 'plaintext_mime' => 'application/pdf'], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $this->postJson('/files/tus/register', [...$data, 'name' => 'secret'], ['Tus-Resumable' => '1.0.0'])->assertBadRequest();
        $this->postJson('/files/tus/register', [...$data, 'protected_metadata' => null], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $this->postJson('/files/tus/register', [...$data, 'length' => strlen($bytes) + 1], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $badHeader = 'ROXIF001'.random_bytes(32).pack('JJNN', 23, $this->connection->id + 1, 1048576, 0);
        $this->postJson('/files/tus/register', [...$data, 'encryption_header' => base64_encode($badHeader)], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $this->actingAs(User::factory()->create());
        $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '1.0.0'])->assertNotFound();
        $this->assertDatabaseCount('resumable_uploads', 0);
    }

    public function test_encrypted_empty_plaintext_is_admitted_and_contents_only_rejects_protected_metadata(): void
    {
        [$bytes, $data] = $this->protectedFixture(0, 'contents');
        $this->assertSame(80, strlen($bytes));
        $this->postJson('/files/tus/register', [...$data, 'protected_metadata' => ['version' => 1,
            'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)),
            'ciphertext' => base64_encode(random_bytes(20))]], ['Tus-Resumable' => '1.0.0'])->assertUnprocessable();
        $url = $this->postJson('/files/tus/register', [...$data, 'filename' => 'empty.txt', 'plaintext_mime' => 'text/plain'], ['Tus-Resumable' => '1.0.0'])->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, $bytes)->assertNoContent()->assertHeader('Upload-Offset', '80');
        $record = ResumableUpload::query()->sole();
        $this->assertSame('text/plain', $record->plaintext_mime);
        $this->assertSame(hash('sha256', $bytes), $record->checksum);
    }

    public function test_ciphertext_header_is_checked_before_committing_and_when_reopening(): void
    {
        [$bytes, $data] = $this->protectedFixture();
        $url = $this->postJson('/files/tus/register', $data, ['Tus-Resumable' => '1.0.0'])->assertCreated()->headers->get('Location');
        $record = ResumableUpload::query()->sole();
        $this->patchBytes($url, 0, 'plaintext')->assertUnprocessable();
        $this->assertDirectoryDoesNotExist($this->spoolPath($record));
        $this->patchBytes($url, 0, substr($bytes, 0, 64))->assertNoContent();
        file_put_contents($this->spoolPath($record).'/payload', str_repeat('x', 64));
        $this->headUpload($url)->assertServerError();
        $this->patchBytes($url, 64, substr($bytes, 64))->assertServerError();
        $this->assertSame(64, $record->fresh()->offset);
        $this->terminate($url)->assertNoContent();
    }

    public function test_tus_checksum_extension_rejects_wrong_checksum_without_advancing(): void
    {
        $this->call('OPTIONS', '/files/tus')->assertNoContent()->assertHeader('Tus-Checksum-Algorithm', 'sha1,sha256')
            ->assertHeader('Tus-Extension', 'creation,expiration,termination,checksum');
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $patch = fn (int $offset, string $bytes, string $checksum) => $this->call('PATCH', $url, [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => (string) $offset, 'HTTP_UPLOAD_CHECKSUM' => $checksum,
            'CONTENT_TYPE' => 'application/offset+octet-stream', 'CONTENT_LENGTH' => (string) strlen($bytes),
        ], $bytes);
        $patch(0, 'abcd', 'md5 '.base64_encode(md5('abcd', true)))->assertBadRequest();
        $patch(0, 'abcd', 'sha256 '.base64_encode(hash('sha256', 'wrong', true)))->assertStatus(460);
        $this->headUpload($url)->assertHeader('Upload-Offset', '0');
        $patch(0, 'abcd', 'sha1 '.base64_encode(sha1('abcd', true)))->assertNoContent();
        $patch(4, 'efgh', 'sha256 '.base64_encode(hash('sha256', 'efgh', true)))->assertNoContent();
        $this->assertSame(hash('sha256', 'abcdefgh'), ResumableUpload::query()->sole()->checksum);
    }

    private function enableForwarding(): void
    {
        config(['resumable-upload.forward_enabled' => true]);
        $this->connection->update(['telegram_account_id' => TelegramAccount::factory()->system()->create()->id]);
    }

    private function fakePartTransport(callable $send): ForwardResumableUploadPart
    {
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->andReturnUsing(function ($connection, $prepare) use ($send) {
            $request = $prepare(123456, -4, str_repeat('a', 64));

            return $send($request);
        });

        return app(ForwardResumableUploadPart::class);
    }

    public function test_weighted_forward_capacity_skips_saturated_accounts_and_recovers_expired_leases(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 4,
            'resumable-upload.max_global_parts' => 8, 'resumable-upload.reserved_global_parts' => 2,
            'resumable-upload.max_account_parts' => 5, 'resumable-upload.reserved_account_parts' => 1]);
        $other = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id,
            'telegram_account_id' => TelegramAccount::factory()->system()->create()->id]);
        $make = fn ($connection) => ResumableUpload::factory()->create(['telegram_connection_id' => $connection->id,
            'length' => 4 * PipelinedUploadSpool::PART_BYTES, 'offset' => 4 * PipelinedUploadSpool::PART_BYTES,
            'state' => 'received']);
        $first = $make($this->connection);
        $blocked = $make($this->connection);
        $third = $make($other);
        $first->forceFill(['updated_at' => now()->subMinutes(3)])->save();
        $blocked->forceFill(['updated_at' => now()->subMinutes(2)])->save();
        $third->forceFill(['updated_at' => now()->subMinute()])->save();
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertSame($first->id, $claim['id']);
        $this->assertSame(4, $first->fresh()->telegram_lease_slots);
        $this->assertSame($third->id, $action->claim()['id']);
        $this->assertSame(2, $third->fresh()->telegram_lease_slots);
        $this->assertNull($action->claim());
        $this->assertSame(0, $blocked->fresh()->telegram_attempts);
        $this->assertNull($blocked->fresh()->telegram_lease_token);
        $this->travel(121)->seconds();
        $replacement = $action->claim();
        $this->assertSame($blocked->id, $replacement['id']);
        $this->assertSame(4, $blocked->fresh()->telegram_lease_slots);
        $this->assertGreaterThan($first->fresh()->telegram_claim_order, $blocked->fresh()->telegram_claim_order);
        $this->assertArrayNotHasKey('telegram_lease_slots', $blocked->fresh()->toArray());
    }

    public function test_tus_dispatch_rotates_owners_before_files_and_new_ingress_does_not_count_as_service(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 1]);
        $other = TelegramConnection::factory()->connected()->create([
            'telegram_account_id' => $this->connection->telegram_account_id,
        ]);
        $make = fn ($connection, $age) => ResumableUpload::factory()->create([
            'telegram_connection_id' => $connection->id, 'length' => 8, 'offset' => 8, 'state' => 'received',
            'updated_at' => now()->subMinutes($age),
        ]);
        $first = $make($this->connection, 4);
        $second = $make($this->connection, 3);
        $third = $make($other, 2);
        $action = app(ForwardResumableUploadPart::class);
        $this->assertSame($first->id, $action->claim()['id']);
        $this->assertGreaterThan(0, $first->fresh()->telegram_dispatch_order);
        $this->assertSame(0, $second->fresh()->telegram_dispatch_order);
        $this->assertSame($third->id, $action->claim()['id']);
        $this->assertGreaterThan($first->fresh()->telegram_dispatch_order, $third->fresh()->telegram_dispatch_order);
        $this->assertSame($second->id, $action->claim()['id']);
        $this->assertGreaterThan($third->fresh()->telegram_dispatch_order, $second->fresh()->telegram_dispatch_order);
    }

    public function test_forward_window_never_exceeds_reserved_width_and_dispatches_oldest_unserved_upload(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 4,
            'resumable-upload.max_global_parts' => 3, 'resumable-upload.reserved_global_parts' => 1,
            'resumable-upload.max_account_parts' => 3, 'resumable-upload.reserved_account_parts' => 1]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $firstUrl = $this->createUpload(3 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($firstUrl, 0, str_repeat('a', 3 * $part))->assertNoContent();
        $first = ResumableUpload::query()->sole();
        $secondUrl = $this->createUpload($part)->assertCreated()->headers->get('Location');
        $this->patchBytes($secondUrl, 0, str_repeat('b', $part))->assertNoContent();
        $second = ResumableUpload::query()->whereKeyNot($first->id)->sole();
        $first->forceFill(['updated_at' => now()->subMinute()])->save();
        $calls = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $transport->shouldReceive('sendWindow')->once()->andReturnUsing(function ($connection, $run) use (&$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use (&$calls) {
                $calls[] = $args['file_part'];

                return true;
            });
        });
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertSame($first->id, $claim['id']);
        $this->assertSame(2, $first->fresh()->telegram_lease_slots);
        // Increasing configured width after claim must never enlarge its permit.
        config(['resumable-upload.parallel_parts' => 8]);
        $action->forward($claim);
        sort($calls);
        $this->assertSame([0, 1], $calls);
        $this->assertSame(2 * $part, $first->fresh()->telegram_acked_bytes);
        $this->assertNull($first->fresh()->telegram_lease_token);
        // New ingress/metadata updates do not alter the persisted dispatch order.
        $second->forceFill(['updated_at' => now()->addMinute()])->save();
        $this->assertSame($second->id, $action->claim()['id']);
    }

    public function test_continuous_new_ingress_does_not_jump_a_previously_served_ready_upload(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(2 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', 2 * $part))->assertNoContent();
        $older = ResumableUpload::query()->sole();
        $action = $this->fakePartTransport(fn () => true);
        $action->forward($action->claim());
        $this->assertSame($part, $older->fresh()->telegram_acked_bytes);
        $this->assertNull($older->fresh()->telegram_lease_token);
        $newUrl = $this->createUpload($part)->assertCreated()->headers->get('Location');
        $this->patchBytes($newUrl, 0, str_repeat('b', $part))->assertNoContent();
        $newer = ResumableUpload::query()->whereKeyNot($older->id)->sole();
        $this->assertGreaterThan($older->fresh()->telegram_claim_order, $newer->telegram_claim_order);
        $this->assertSame($older->id, $action->claim()['id']);
    }

    public function test_publication_competes_fairly_for_capacity_and_reserves_one_slot(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.publication_enabled' => true, 'resumable-upload.parallel_parts' => 4,
            'resumable-upload.max_global_parts' => 3, 'resumable-upload.reserved_global_parts' => 2,
            'resumable-upload.max_account_parts' => 3, 'resumable-upload.reserved_account_parts' => 2]);
        $ready = ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id,
            'length' => 8, 'offset' => 8, 'state' => 'received']);
        $ready->forceFill(['telegram_state' => 'parts_ready', 'telegram_acked_bytes' => 8, 'telegram_started_at' => now(),
            'updated_at' => now()->subMinute()])->save();
        $waiting = ResumableUpload::factory()->create(['telegram_connection_id' => $this->connection->id,
            'length' => 8, 'offset' => 8, 'state' => 'received']);
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertSame($ready->id, $claim['id']);
        $this->assertTrue($claim['publication']);
        $this->assertSame(1, $ready->fresh()->telegram_lease_slots);
        $this->assertNull($action->claim());
        $this->assertSame(0, $waiting->fresh()->telegram_attempts);
        $this->travel(121)->seconds();
        $this->assertSame($waiting->id, $action->claim()['id']);
    }

    public function test_adaptive_music_downshifts_next_window_without_shrinking_lease_and_flag_off_restores_fixed_width(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 4, 'resumable-upload.music_aware_adaptive_enabled' => true]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(9 * $part)->assertCreated()->headers->get('Location');
        for ($offset = 0; $offset < 9 * $part; $offset += $part) {
            $this->patchBytes($url, $offset, str_repeat('a', $part))->assertNoContent();
        }
        $row = ResumableUpload::query()->sole();
        $activity = new PersonalSessionActivity;
        $music = null;
        $calls = [];
        $slots = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $transport->shouldReceive('sendWindow')->times(3)->andReturnUsing(function ($connection, $run) use ($activity, $row, &$music, &$calls, &$slots) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($activity, $row, &$music, &$calls, &$slots) {
                $calls[] = $args['file_part'];
                $slots[] = $row->fresh()->telegram_lease_slots;
                if ($args['file_part'] === 0) {
                    $music = $activity->retainMusic();
                }

                return true;
            }, $activity);
        });
        $action = app(ForwardResumableUploadPart::class);
        try {
            $action->forward($action->claim());
            $this->assertSame([0, 1, 2, 3], $calls, 'Already admitted work must settle.');
            $this->assertSame(4 * $part, $row->fresh()->telegram_acked_bytes);
            $action->forward($action->claim());
            $this->assertSame([0, 1, 2, 3, 4], $calls);
            $this->assertSame(5 * $part, $row->fresh()->telegram_acked_bytes);
            config(['resumable-upload.music_aware_adaptive_enabled' => false]);
            $action->forward($action->claim());
            $this->assertSame(range(0, 8), $calls);
            $this->assertSame(array_fill(0, 9, 4), $slots);
            $this->assertSame('parts_ready', $row->fresh()->telegram_state);
            $this->assertSame(9 * $part, $row->fresh()->telegram_acked_bytes);
            $this->assertSame($row->fresh()->telegram_source_digests, $row->fresh()->telegram_part_digests);
            $this->assertDatabaseCount('resumable_upload_parts', 0);
        } finally {
            $music?->__invoke();
        }
        $this->terminate($url)->assertNoContent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_v2_music_width_two_then_one_preserves_lease_and_flag_rollback(bool $v3): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 4, 'resumable-upload.music_aware_adaptive_enabled' => true,
            'resumable-upload.music_latency_adaptive_enabled' => true, 'resumable-upload.music_resilient_adaptive_enabled' => $v3]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(8 * $part)->assertCreated()->headers->get('Location');
        for ($offset = 0; $offset < 8 * $part; $offset += $part) {
            $this->patchBytes($url, $offset, str_repeat('x', $part))->assertNoContent();
        }
        $row = ResumableUpload::query()->sole();
        $activity = new PersonalSessionActivity;
        $signal = $activity->musicLatency();
        for ($i = 0; $i < 2; $i++) {
            $id = $signal->begin(true, 0);
            $signal->firstByte($id);
            $signal->finish($id, true, 0);
        }
        $music = $activity->retainMusic();
        $calls = [];
        $slots = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $transport->shouldReceive('sendWindow')->times(4)->andReturnUsing(function ($connection, $run) use ($activity, $row, &$calls, &$slots, $signal) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($row, &$calls, &$slots, $signal) {
                $calls[] = $args['file_part'];
                $slots[] = $row->fresh()->telegram_lease_slots;
                if ($args['file_part'] === 0) {
                    $signal->finish($signal->begin(false, 0), false, 0);
                }

                return true;
            }, $activity);
        });
        $action = app(ForwardResumableUploadPart::class);
        try {
            $action->forward($action->claim());
            $this->assertSame([0, 1], $calls);
            $action->forward($action->claim());
            $this->assertSame([0, 1, 2], $calls);
            config(['resumable-upload.music_latency_adaptive_enabled' => false]);
            $action->forward($action->claim());
            $this->assertSame([0, 1, 2, 3], $calls);
            config(['resumable-upload.music_aware_adaptive_enabled' => false,
                'resumable-upload.music_latency_adaptive_enabled' => true, 'resumable-upload.music_resilient_adaptive_enabled' => $v3]);
            $action->forward($action->claim());
            $this->assertSame(range(0, 7), $calls);
            $this->assertSame(array_fill(0, 8, 4), $slots);
            $this->assertSame('parts_ready', $row->fresh()->telegram_state);
            $this->assertSame(8 * $part, $row->fresh()->telegram_acked_bytes);
            $this->assertSame($row->fresh()->telegram_source_digests, $row->fresh()->telegram_part_digests);
            $this->assertDatabaseCount('resumable_upload_parts', 0);
        } finally {
            $music();
        }
        $this->terminate($url)->assertNoContent();
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([true, true, true])]
    public function test_parallel_window_preserves_out_of_order_ack_and_resumes_only_missing_part(bool $adaptive, bool $v2, bool $v3): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 3, 'resumable-upload.music_aware_adaptive_enabled' => $adaptive,
            'resumable-upload.music_latency_adaptive_enabled' => $v2, 'resumable-upload.music_resilient_adaptive_enabled' => $v3]);
        $activity = $adaptive ? new PersonalSessionActivity : null;
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(3 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', $part).str_repeat('b', $part).str_repeat('c', $part))->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $calls = [];
        $active = 0;
        $peak = 0;
        $attempt = 0;
        $allDispatched = new DeferredFuture;
        $observed = null;
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $transport->shouldReceive('sendWindow')->twice()->andReturnUsing(function ($connection, $run) use (&$calls, &$active, &$peak, &$attempt, $row, $part, $allDispatched, &$observed, $activity) {
            $attempt++;

            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use (&$calls, &$active, &$peak, &$attempt, $row, $part, $allDispatched, &$observed) {
                $index = $args['file_part'];
                $calls[] = [$args['file_id'], $index, hash('sha256', $args['bytes'])];
                $active++;
                $peak = max($peak, $active);
                try {
                    if ($attempt === 1) {
                        $limit = new TimeoutCancellation(5);
                        if ($active === 3 && ! $allDispatched->isComplete()) {
                            $allDispatched->complete();
                        }
                        $allDispatched->getFuture()->await($limit);
                        if ($index === 0) {
                            // Wait for durable later ACKs, not for a guessed SQL
                            // execution time. All three RPCs must overlap.
                            do {
                                $acknowledged = DB::table('resumable_upload_parts')->where('upload_id', $row->id)->where('acknowledged', true)->count();
                                if ($acknowledged !== 2) {
                                    \Amp\delay(0.005, cancellation: $limit);
                                }
                            } while ($acknowledged !== 2);
                            $current = $row->fresh();
                            $observed = [
                                'acked' => $current->telegram_acked_bytes,
                                'later_acks' => $acknowledged,
                                'leased' => $current->telegram_lease_token !== null,
                                'ledger_parts' => DB::table('resumable_upload_parts')->where('upload_id', $row->id)->count() + intdiv($current->telegram_acked_bytes, $part),
                            ];

                            throw new TimeoutException('Remote timeout');
                        }
                    }

                    return true;
                } finally {
                    $active--;
                }
            }, $activity);
        });
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertNotNull($claim);
        $this->assertNull($action->claim());
        $action->forward($claim);
        $this->assertSame(3, $peak);
        $this->assertSame(0, $active);
        $this->assertSame(['acked' => 0, 'later_acks' => 2, 'leased' => true, 'ledger_parts' => 3], $observed, 'Later ACKs must be durable before the first part times out.');
        $this->assertSame('retrying', $row->fresh()->telegram_state);
        $this->assertSame(0, $row->fresh()->telegram_acked_bytes);
        $this->assertSame(3, count($row->fresh()->telegram_source_digests));
        $this->assertDatabaseCount('resumable_upload_parts', 3);
        $this->travel(6)->seconds();
        // Runtime downgrade to width 1 must still consume the outstanding
        // ledger rather than forgetting already acknowledged later parts.
        if (! $adaptive) {
            config(['resumable-upload.parallel_parts' => 1]);
        } else {
            $this->assertSame(1, $activity->adaptiveWindow(str_repeat('a', 64), 3, $v2, $v3)->admit(3, false));
        }
        $retry = $action->claim();
        $this->assertSame($adaptive ? 3 : 1, $row->fresh()->telegram_lease_slots);
        $action->forward($retry);
        $this->assertSame([0, 1, 2, 0], array_column($calls, 1));
        $this->assertSame($calls[0], $calls[3]);
        $this->assertSame('parts_ready', $row->fresh()->telegram_state);
        $this->assertSame(3 * $part, $row->fresh()->telegram_acked_bytes);
        $this->assertSame($row->fresh()->telegram_source_digests, $row->fresh()->telegram_part_digests);
        $this->assertDatabaseCount('resumable_upload_parts', 0);
        $this->terminate($url)->assertNoContent();
    }

    public function test_parallel_window_does_not_send_uncommitted_tail_or_release_lease_before_drain(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 4]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(3 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', 2 * $part + 17))->assertNoContent();
        $row = ResumableUpload::query()->sole();
        $calls = [];
        $secondDispatched = new DeferredFuture;
        $cancelled = new DeferredFuture;
        $observed = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('sendWindow')->once()->andReturnUsing(function ($connection, $run) use ($row, &$calls, $url, $secondDispatched, $cancelled, &$observed) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($row, &$calls, $url, $secondDispatched, $cancelled, &$observed) {
                $index = $args['file_part'];
                $calls[] = $index;
                $limit = new TimeoutCancellation(5);
                if ($index === 0) {
                    $secondDispatched->getFuture()->await($limit);
                    $response = $this->terminate($url);
                    $observed['cancel_status'] = $response->getStatusCode();
                    $observed['state'] = $row->fresh()->state;
                    $observed['source_after_cancel'] = is_file($this->spoolPath($row).'/payload');
                    $cancelled->complete();
                } else {
                    $secondDispatched->complete();
                    $cancelled->getFuture()->await($limit);
                    $observed['lease_during_drain'] = $row->fresh()->telegram_lease_token !== null;
                    $observed['source_during_drain'] = is_file($this->spoolPath($row).'/payload');
                }

                return true;
            });
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $this->assertSame([0, 1], $calls);
        $this->assertSame(['cancel_status' => 204, 'state' => 'retiring', 'source_after_cancel' => true, 'lease_during_drain' => true, 'source_during_drain' => true], $observed);
        $this->assertSame(0, $row->fresh()->telegram_acked_bytes);
        $this->assertNull($row->fresh()->telegram_lease_token);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDatabaseCount('resumable_upload_parts', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($row));
    }

    public function test_detached_parallel_rpc_retains_capacity_and_cancelled_spool_until_drain(): void
    {
        $this->freezeTime();
        $this->enableForwarding();
        config(['resumable-upload.parallel_parts' => 2,
            'resumable-upload.max_global_parts' => 2, 'resumable-upload.reserved_global_parts' => 0,
            'resumable-upload.max_account_parts' => 2, 'resumable-upload.reserved_account_parts' => 0]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(2 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', 2 * $part))->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $otherUrl = $this->createUpload(8)->assertCreated()->headers->get('Location');
        $this->patchBytes($otherUrl, 0, 'abcdefgh')->assertNoContent();
        $other = ResumableUpload::query()->whereKeyNot($upload->id)->sole();
        $started = new DeferredFuture;
        $remote = new DeferredFuture;
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('sendWindow')->once()->andReturnUsing(function ($connection, $run, $deadline) use ($started, $remote) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($started, $remote, $deadline) {
                if ($args['file_part'] === 0) {
                    $settle = $deadline->retainIpcCall();
                    \Amp\async(function () use ($remote, $settle): void {
                        try {
                            $remote->getFuture()->await();
                        } finally {
                            $settle();
                        }
                    })->ignore();
                    $started->complete();
                    // Model the caller timing out while its underlying future
                    // remains alive. Keep the actual part checkpoint intact.
                    throw new TimeoutException('Detached IPC fixture.');
                }

                return true;
            });
        });
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertSame($upload->id, $claim['id']);
        $originalExpiry = $upload->fresh()->telegram_lease_expires_at;
        $this->travel(100)->seconds();
        $watcher = EventLoop::repeat(0.1, static fn () => null);
        $previousStop = RoxiEventHandler::$stopRequested;
        RoxiEventHandler::$stopRequested = true;
        $work = \Amp\async(fn () => $action->forward($claim));
        try {
            $limit = new TimeoutCancellation(5);
            $started->getFuture()->await($limit);
            do {
                $limit->throwIfRequested();
                $current = $upload->fresh();
                if ($current->telegram_lease_expires_at?->gt($originalExpiry)) {
                    break;
                }
                \Amp\delay(0.005);
            } while (true);
            $this->assertFalse($work->isComplete());
            $this->assertSame($claim['token'], $current->telegram_lease_token);
            $this->assertSame(2, $current->telegram_lease_slots);
            $this->assertNull($action->claim());
            $this->assertSame(0, $other->fresh()->telegram_attempts);
            $this->terminate($url)->assertNoContent();
            // The original lease has now expired but its drain renewal has not.
            $this->travel(21)->seconds();
            app(ManageResumableUpload::class)->expire($upload->id);
            $this->assertSame('retiring', $upload->fresh()->state);
            $this->assertFileExists($this->spoolPath($upload).'/payload');
            $this->assertNull($action->claim());
            $this->assertSame(0, $upload->fresh()->telegram_acked_bytes);
        } finally {
            try {
                $remote->complete(true);
                $work->await(new TimeoutCancellation(5));
            } finally {
                EventLoop::cancel($watcher);
                RoxiEventHandler::$stopRequested = $previousStop;
            }
        }
        $this->assertNull($upload->fresh()->telegram_lease_token);
        $this->assertSame(0, $upload->fresh()->telegram_acked_bytes, 'Detached success must not ACK cancelled data.');
        $this->assertSame($other->id, $action->claim()['id']);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertNull($upload->fresh());
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
    }

    public function test_detached_drain_cannot_release_or_ack_a_replacement_lease(): void
    {
        $this->freezeTime();
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $remote = new DeferredFuture;
        $started = new DeferredFuture;
        $requests = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare, $deadline) use ($remote, $started, &$requests) {
            $requests[] = $prepare(123456, -4, str_repeat('a', 64));
            $settle = $deadline->retainIpcCall();
            \Amp\async(function () use ($remote, $settle): void {
                try {
                    $remote->getFuture()->await();
                } finally {
                    $settle();
                }
            })->ignore();
            $started->complete();
            throw new TimeoutException('Detached IPC fixture.');
        });
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare) use (&$requests) {
            $requests[] = $prepare(123456, -4, str_repeat('a', 64));

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $originalExpiry = $upload->fresh()->telegram_lease_expires_at;
        $this->travel(100)->seconds();
        $watcher = EventLoop::repeat(0.1, static fn () => null);
        $work = \Amp\async(fn () => $action->forward($claim));
        try {
            $limit = new TimeoutCancellation(5);
            $started->getFuture()->await($limit);
            do {
                $limit->throwIfRequested();
                $current = $upload->fresh();
                if ($current->telegram_lease_expires_at?->gt($originalExpiry)) {
                    break;
                }
                \Amp\delay(0.005);
            } while (true);
            // Simulate process/DB heartbeat loss with time advanced beyond
            // the renewed ownership grace. No remote response is fabricated.
            $this->travel(31)->seconds();
            $replacement = $action->claim();
            $this->assertNotNull($replacement);
            $this->assertNotSame($claim['token'], $replacement['token']);
        } finally {
            try {
                $remote->complete(true);
                $work->await(new TimeoutCancellation(5));
            } finally {
                EventLoop::cancel($watcher);
            }
        }
        $this->assertSame($replacement['token'], $upload->fresh()->telegram_lease_token);
        $this->assertSame(2, $upload->fresh()->telegram_attempts);
        $this->assertSame(0, $upload->fresh()->telegram_acked_bytes);
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        $action->forward($replacement);
        $this->assertSame($requests[0], $requests[1]);
        $this->assertSame('parts_ready', $upload->fresh()->telegram_state);
        $this->assertSame(8, $upload->fresh()->telegram_acked_bytes);
    }

    public function test_worker_forwards_only_db_committed_full_parts_before_ingress_finishes(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $first = random_bytes($part);
        $last = random_bytes(17);
        $url = $this->createUpload($part + 17)->assertCreated()->assertHeader('Roxi-Telegram-Offset', '0')->headers->get('Location');
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;

            return true;
        });
        $this->patchBytes($url, 0, substr($first, 0, 64))->assertNoContent();
        $record = ResumableUpload::query()->sole();
        PipelinedUploadSpool::open($this->spoolPath($record))->append(64, substr($first, 64));
        $this->assertNull($action->claim(), 'Ahead-of-DB checkpoint exposed.');
        $this->patchBytes($url, 64, substr($first, 64))->assertNoContent();
        $claim = $action->claim();
        $this->assertNotNull($claim);
        $this->assertNull($action->claim());
        $action->forward($claim);
        $record->refresh();
        $this->assertSame($part, $record->telegram_acked_bytes);
        $this->assertSame('receiving', $record->state);
        $this->assertSame([$first], array_column(array_column($calls, 'args'), 'bytes'));
        $this->assertSame([hash('sha256', $first)], $record->telegram_part_digests);
        $this->assertNull($action->claim());
        $this->headUpload($url)->assertHeader('Roxi-Telegram-Offset', (string) $part)->assertHeader('Roxi-Telegram-State', 'waiting');
        $id = $record->telegram_file_id;
        $this->patchBytes($url, $part, $last)->assertNoContent();
        $action->forward($action->claim());
        $this->assertSame($id, $calls[1]['args']['file_id']);
        $this->assertSame(1, $calls[1]['args']['file_part']);
        $this->assertSame($last, $calls[1]['args']['bytes']);
        $this->assertSame('upload.saveFilePart', $calls[1]['method']);
        $this->assertSame('parts_ready', $record->fresh()->telegram_state);
        $this->assertSame($part + 17, $record->fresh()->telegram_acked_bytes);
        $this->assertSame($part + 17, app(TransferMeasurement::class)->snapshot()['bytes']['upload']);
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->assertFileExists($this->spoolPath($record).'/payload');
    }

    public function test_tus_personal_approved_fallback_allows_claim_without_resetting_ingress(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test']);
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $personal = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $record = ResumableUpload::factory()->create([
            'telegram_connection_id' => $personal->id, 'length' => 8, 'offset' => 8, 'state' => 'received',
        ]);
        $manager = $this->mock(PersonalTelegramRuntimeManager::class);
        $manager->shouldReceive('knownProxy')->with(\Mockery::on(fn ($account) => $account->is($personal->account)))
            ->andReturn(['proxy' => $primary->proxyConfig()]);
        $health = app(TransferRouteHealth::class);
        $scope = $health->personalSelection($personal->account, ['proxy' => $primary->proxyConfig()], true)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $health->failure($scope, 'flood_wait', 5);
        $action = app(ForwardResumableUploadPart::class);
        $this->assertNull($action->claim());
        $this->assertSame(0, $record->fresh()->telegram_attempts);
        $this->travel(5)->seconds();
        $claim = $action->claim();
        $this->assertSame($record->id, $claim['id']);
        $this->assertSame(8, $record->fresh()->offset);
        $this->assertSame(0, $record->fresh()->telegram_acked_bytes);
        $this->assertSame(1, $record->fresh()->telegram_attempts);
    }

    public function test_tus_route_circuit_skips_blocked_account_and_claims_healthy_account_without_extra_attempts(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $personal = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal,
        ]);
        $first = ResumableUpload::factory()->create([
            'telegram_connection_id' => $this->connection->id, 'length' => 8, 'offset' => 8, 'state' => 'received',
            'updated_at' => now()->subMinutes(2),
        ]);
        $other = ResumableUpload::factory()->create([
            'telegram_connection_id' => $personal->id, 'length' => 8, 'offset' => 8, 'state' => 'received',
        ]);
        $scope = $health->scope($this->connection);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }

        $claim = app(ForwardResumableUploadPart::class)->claim();

        $this->assertSame($other->id, $claim['id']);
        $this->assertSame(0, $first->fresh()->telegram_attempts);
        $this->assertNull($first->fresh()->telegram_lease_token);
        $this->assertSame(1, $other->fresh()->telegram_attempts);
        $this->assertSame('closed', app(AdaptiveWorkerCapacity::class)->state());
    }

    public function test_adaptive_circuit_from_real_tus_failure_preserves_durable_retry_and_resumes_after_cooldown(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['resumable-upload.parallel_parts' => 1, 'telegram.worker.transfer_budget' => 12]);
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $scheduler = app(WorkerTransferScheduler::class);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $attempt = 0;
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$attempt, &$calls) {
            $calls[] = $request;
            if (++$attempt <= 3) {
                throw new TimeoutException('Fixture transport timeout.');
            }

            return true;
        });
        foreach ([5, 10, 20] as $delay) {
            $reservation = $scheduler->acquireTus();
            $this->assertNotNull($reservation);
            $claim = $action->claim($reservation['width']);
            $this->assertNotNull($claim);
            $action->forward($claim);
            $reservation['release']();
            $upload = ResumableUpload::query()->sole();
            $this->assertSame('retrying', $upload->telegram_state);
            $this->assertSame(0, $upload->telegram_acked_bytes);
            $this->assertNull($upload->telegram_lease_token);
            if ($attempt < 3) {
                $this->travel($delay + 1)->seconds();
            }
        }
        $routeHealth = app(TransferRouteHealth::class);
        $scope = $routeHealth->scope($this->connection);
        $this->assertSame('closed', $policy->state());
        $this->assertFalse($routeHealth->allows($scope));
        $this->assertNull($action->claim());
        $this->assertSame(3, ResumableUpload::query()->sole()->telegram_attempts);
        $this->travel(31)->seconds();
        $reservation = $scheduler->acquireTus();
        $this->assertSame(1, $reservation['width']);
        $action->forward($action->claim($reservation['width']));
        $reservation['release']();
        $upload = ResumableUpload::query()->sole();
        $this->assertSame('parts_ready', $upload->telegram_state);
        $this->assertSame(8, $upload->telegram_acked_bytes);
        $this->assertSame($calls[0], $calls[3]);
        $this->assertTrue($scheduler->isIdle());
    }

    public function test_lost_ack_retries_exact_part_and_id_only_after_delay(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;
            if (count($calls) === 1) {
                throw new TimeoutException('Lost part acknowledgement.');
            }

            return true;
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('retrying', $record->telegram_state);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertSame(hash('sha256', 'abcdefgh'), $record->telegram_pending_digest);
        $this->assertNull($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame('parts_ready', $record->fresh()->telegram_state);
        $this->assertSame(0, $record->fresh()->telegram_attempts);
    }

    public function test_expired_lease_fences_old_result_and_reclaims_same_pending_part(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;
            if (count($calls) === 1) {
                $this->travel(121)->seconds();
            }

            return true;
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertNotNull($record->telegram_pending_digest);
        $action->forward($action->claim());
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame('parts_ready', $record->fresh()->telegram_state);
    }

    public function test_termination_retires_but_does_not_remove_spool_while_part_is_in_flight(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $record = ResumableUpload::query()->sole();
        $action = $this->fakePartTransport(function () use ($url, $record) {
            $this->terminate($url)->assertNoContent();
            $this->assertFileExists($this->spoolPath($record).'/payload');

            return true;
        });
        $action->forward($action->claim());
        $this->assertSame('retiring', $record->fresh()->state);
        $this->assertSame(0, $record->fresh()->telegram_acked_bytes);
        $this->assertNull($action->claim());
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($record));
    }

    public function test_backpressure_keeps_offset_and_allows_progress_after_ack(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.backlog_bytes' => 4 * 1024 * 1024]);
        $limit = PipelinedUploadSpool::MAX_CHUNK_BYTES;
        $url = $this->createUpload($limit + 1)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('a', $limit))->assertNoContent();
        $this->patchBytes($url, $limit, 'b')->assertStatus(503)->assertHeader('Retry-After', '3');
        $this->headUpload($url)->assertHeader('Upload-Offset', (string) $limit);
        $action = $this->fakePartTransport(fn () => true);
        $action->forward($action->claim());
        $this->patchBytes($url, $limit, 'b')->assertNoContent();
    }

    public function test_large_source_is_bounded_by_backpressure_and_published_with_exact_parts(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $chunk = PipelinedUploadSpool::MAX_CHUNK_BYTES;
        $length = 50 * 1024 * 1024 + 17;
        $total = intdiv($length - 1, $part) + 1;
        config(['resumable-upload.parallel_parts' => 4, 'resumable-upload.music_aware_adaptive_enabled' => true,
            'resumable-upload.music_latency_adaptive_enabled' => true, 'resumable-upload.music_resilient_adaptive_enabled' => true,
            'resumable-upload.publication_enabled' => true, 'resumable-upload.backlog_bytes' => $chunk,
            'resumable-upload.max_global_bytes' => $length, 'telegram.storage.max_user_bytes' => 2 * $length,
            'telegram.storage.max_temp_user_bytes' => 2 * $length]);
        $url = $this->createUpload($length)->assertCreated()->headers->get('Location');
        $upload = ResumableUpload::query()->sole();
        $this->createUpload(8)->assertStatus(507);
        $activity = new PersonalSessionActivity;
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $calls = [];
        $transport->shouldReceive('sendWindow')->andReturnUsing(function ($connection, $run) use ($activity, $part, $chunk, $length, $total, &$calls, $upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($part, $chunk, $length, $total, &$calls, $upload) {
                $index = $args['file_part'];
                $this->assertSame('upload.saveBigFilePart', $method);
                $this->assertSame($total, $args['file_total_parts']);
                $this->assertSame($index, count($calls));
                $this->assertSame(str_repeat(chr(65 + intdiv($index * $part, $chunk)), min($part, $length - $index * $part)), $args['bytes']);
                $this->assertLessThanOrEqual(4, DB::table('resumable_upload_parts')->where('upload_id', $upload->id)->count());
                $calls[] = hash('sha256', $args['bytes']);

                return true;
            }, $activity);
        });
        $action = app(ForwardResumableUploadPart::class);
        $hash = hash_init('sha256');
        $baseline = memory_get_usage(true);
        memory_reset_peak_usage();
        for ($offset = 0; $offset < $length;) {
            $bytes = str_repeat(chr(65 + intdiv($offset, $chunk)), min($chunk, $length - $offset));
            hash_update($hash, $bytes);
            $this->patchBytes($url, $offset, $bytes)->assertNoContent();
            $offset += strlen($bytes);
            unset($bytes);
            if ($offset === $chunk) {
                $this->patchBytes($url, $offset, 'x')->assertStatus(503)->assertHeader('Retry-After', '3');
                $this->headUpload($url)->assertHeader('Upload-Offset', (string) $offset);
            }
            for ($guard = 0; $upload->fresh()->telegram_acked_bytes < $offset && $guard < 8; $guard++) {
                $claim = $action->claim();
                $this->assertNotNull($claim);
                $action->forward($claim);
            }
            $this->assertSame($offset, $upload->fresh()->telegram_acked_bytes);
        }
        $digest = hash_final($hash);
        $this->assertSame($digest, $upload->fresh()->checksum);
        $this->assertSame($calls, $upload->fresh()->telegram_part_digests);
        $this->assertCount($total, $calls);
        $this->assertSame('parts_ready', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('resumable_upload_parts', 0);
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use ($upload, $total, $length) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($upload, $total, $length) {
                if ($method === 'messages.uploadMedia') {
                    $this->assertSame('inputFileBig', $args['media']['file']['_']);
                    $this->assertSame($total, $args['media']['file']['parts']);

                    return $this->publicationDocument($length);
                }
                $this->assertSame('messages.sendMedia', $method);

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
        $file = File::query()->sole();
        $manifest = app(PreparedDownloadIntegrity::class)->manifest($file);
        $this->assertSame($digest, $manifest['sha256']);
        $this->assertSame($calls, $manifest['blocks']);
        $this->assertSame('upload', $manifest['origin']);
        $this->assertLessThanOrEqual(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline, 'Local PHP allocation growth must stay below the source size.');
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertSame('cleaned', $upload->fresh()->state);
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
        $next = $this->createUpload(8)->assertCreated()->headers->get('Location');
        $this->terminate($next)->assertNoContent();
    }

    public function test_route_change_during_an_adaptive_window_restarts_without_mixing_generations(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        config(['resumable-upload.parallel_parts' => 2, 'resumable-upload.music_aware_adaptive_enabled' => true,
            'resumable-upload.music_latency_adaptive_enabled' => true, 'resumable-upload.music_resilient_adaptive_enabled' => true]);
        $url = $this->createUpload(3 * $part)->assertCreated()->headers->get('Location');
        $bytes = str_repeat('a', $part).str_repeat('b', $part).str_repeat('c', $part);
        $this->patchBytes($url, 0, $bytes)->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $activity = new PersonalSessionActivity;
        $calls = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->never();
        $transport->shouldReceive('sendWindow')->times(3)->andReturnUsing(function ($connection, $run) use (&$calls, $activity) {
            $route = str_repeat($connection->proxy_bypass ? 'b' : 'a', 64);

            return $run(123456, -4, $route, function ($method, $args) use (&$calls, $route) {
                $calls[] = ['id' => $args['file_id'], 'index' => $args['file_part'], 'digest' => hash('sha256', $args['bytes']), 'route' => $route];
                if (count($calls) === 1) {
                    // Simulate changing the connection's proxy settings while
                    // the old authorized window is still running.
                    $this->connection->update(['proxy_bypass' => true]);
                }

                return true;
            }, $activity);
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $this->assertSame(2 * $part, $upload->fresh()->telegram_acked_bytes);
        $oldId = $upload->fresh()->telegram_file_id;
        $action->forward($action->claim());
        $this->assertSame(2, $upload->fresh()->telegram_generation);
        $this->assertSame('route_changed', $upload->fresh()->telegram_generation_reason);
        $this->assertNotSame($oldId, $upload->fresh()->telegram_file_id);
        $action->forward($action->claim());
        $this->assertSame([0, 1, 0, 1, 2], array_column($calls, 'index'));
        $this->assertSame($calls[0]['digest'], $calls[2]['digest']);
        $this->assertSame($calls[1]['digest'], $calls[3]['digest']);
        $this->assertSame([$oldId, $oldId], array_column(array_slice($calls, 0, 2), 'id'));
        $this->assertSame(array_fill(0, 3, $upload->fresh()->telegram_file_id), array_column(array_slice($calls, 2), 'id'));
        $this->assertSame('parts_ready', $upload->fresh()->telegram_state);
        $this->assertSame(hash('sha256', $bytes), $upload->fresh()->checksum);
        $this->assertSame($bytes, file_get_contents($this->spoolPath($upload).'/payload'));
        $this->assertDatabaseCount('resumable_upload_parts', 0);
        $this->terminate($url)->assertNoContent();
    }

    public function test_worker_consumer_uses_a_bounded_slot_and_respects_disabled_gate(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = 0;
        $this->fakePartTransport(function () use (&$calls) {
            $calls++;

            return true;
        });
        // The consumer checks the shared queue first; use a Redis fake pop
        // without contacting a live queue.
        Queue::shouldReceive('connection')->with('redis')->andReturnSelf();
        Queue::shouldReceive('pop')->andReturn(null);
        $consumer = app(TelegramQueueConsumer::class);
        config(['resumable-upload.forward_enabled' => false]);
        $consumer->tick();
        $this->assertTrue($consumer->isDrained());
        config(['resumable-upload.forward_enabled' => true]);
        $consumer->tick();
        $consumer->tick();
        $this->assertFalse($consumer->isDrained());
        \Amp\delay(0.01);
        $this->assertSame(1, $calls);
        $this->assertTrue($consumer->isDrained());
        $this->assertSame('parts_ready', ResumableUpload::query()->sole()->telegram_state);
    }

    public function test_scheduler_alternates_queue_and_tus_with_a_single_coordinator_and_releases_capacity(): void
    {
        $this->enableForwarding();
        config(['telegram.worker.max_concurrent_operations' => 1, 'telegram.worker.transfer_budget' => 5]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $scheduler = app(WorkerTransferScheduler::class);
        $order = [];
        $this->fakePartTransport(function () use (&$order, $scheduler) {
            $this->assertSame(1, $scheduler->usage()['tus']);
            $order[] = 'tus';

            return true;
        });
        $queue = \Mockery::mock(Job::class);
        $queue->shouldReceive('fire')->twice()->andReturnUsing(function () use (&$order, $scheduler): void {
            $this->assertSame(1, $scheduler->usage()['queue']);
            $order[] = 'queue';
        });
        Queue::shouldReceive('connection')->with('redis')->twice()->andReturnSelf();
        Queue::shouldReceive('pop')->twice()->andReturn($queue);
        $consumer = app(TelegramQueueConsumer::class);
        foreach (['queue', 'tus', 'queue'] as $expected) {
            $consumer->tick();
            $this->assertFalse($consumer->isDrained());
            \Amp\delay(0.01);
            $this->assertTrue($consumer->isDrained());
            $this->assertSame($expected, end($order));
            $this->assertTrue($scheduler->isIdle());
        }
        $this->assertSame(['queue', 'tus', 'queue'], $order);
        $this->assertSame('parts_ready', ResumableUpload::query()->sole()->telegram_state);
    }

    public function test_scheduler_caps_durable_tus_claim_width_under_bridge_and_queue_load(): void
    {
        $this->enableForwarding();
        config(['telegram.worker.transfer_budget' => 6, 'resumable-upload.parallel_parts' => 8]);
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload(2 * $part)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('x', 2 * $part))->assertNoContent();
        $scheduler = app(WorkerTransferScheduler::class);
        $releases = [
            $scheduler->acquire($scheduler::DOWNLOAD, 1),
            $scheduler->acquire($scheduler::DOWNLOAD, 2),
            $scheduler->acquire($scheduler::MUSIC, 1),
            $scheduler->acquireQueue(),
        ];
        $reservation = $scheduler->acquireTus();
        $this->assertSame(1, $reservation['width']);
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim($reservation['width']);
        $this->assertNotNull($claim);
        $this->assertSame(1, ResumableUpload::query()->sole()->telegram_lease_slots);
        $this->assertSame(503, $scheduler->acquire($scheduler::DOWNLOAD, 3));
        $upload = $scheduler->acquire($scheduler::UPLOAD, 1);
        $this->assertInstanceOf(\Closure::class, $upload);
        $this->assertSame(6, array_sum($scheduler->usage()));
        // This fixture only claims; expiry remains the durable recovery path.
        foreach ([...$releases, $upload, $reservation['release']] as $release) {
            $release();
        }
        $this->assertTrue($scheduler->isIdle());
        $this->assertNotNull(ResumableUpload::query()->sole()->telegram_lease_token);
    }

    public function test_big_file_part_uses_known_total_parts_and_does_not_wait_for_full_source(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $length = 10 * 1024 * 1024 + 17;
        $url = $this->createUpload($length)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('x', $part))->assertNoContent();
        $action = $this->fakePartTransport(function ($request) use ($part) {
            $this->assertSame('upload.saveBigFilePart', $request['method']);
            $this->assertSame(21, $request['args']['file_total_parts']);
            $this->assertSame(0, $request['args']['file_part']);
            $this->assertSame($part, strlen($request['args']['bytes']));

            return true;
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame($part, $record->telegram_acked_bytes);
        $this->assertSame('receiving', $record->state);
    }

    public function test_changed_route_cannot_reuse_previous_telegram_generation(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload($part + 1)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('x', $part))->assertNoContent();
        $calls = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->andReturnUsing(function ($connection, $prepare) use (&$calls) {
            $calls[] = $prepare(123456, count($calls) === 0 ? -4 : -2, str_repeat(count($calls) === 0 ? 'a' : 'b', 64));

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $this->patchBytes($url, $part, 'z')->assertNoContent();
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame(2, $record->telegram_generation);
        $this->assertSame('route_changed', $record->telegram_generation_reason);
        $this->assertNotSame($calls[0]['args']['file_id'], $calls[1]['args']['file_id']);
        $this->assertSame(0, $calls[1]['args']['file_part']);
        $this->assertSame($calls[0]['args']['bytes'], $calls[1]['args']['bytes']);
        $this->assertSame(-2, $calls[1]['dc']);
        $this->assertSame($part, $record->telegram_acked_bytes);
        $this->headUpload($url)->assertHeader('Upload-Offset', (string) ($part + 1))
            ->assertHeader('Roxi-Telegram-Generation', '2');
        $action->forward($action->claim());
        $this->assertSame($calls[1]['args']['file_id'], $calls[2]['args']['file_id']);
        $this->assertSame(1, $calls[2]['args']['file_part']);
        $this->assertSame('parts_ready', $record->fresh()->telegram_state);
        $this->assertFileExists($this->spoolPath($record).'/payload');
    }

    public function test_pending_part_digest_prevents_replaying_mutated_source_bytes(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = 0;
        $action = $this->fakePartTransport(function () use (&$calls) {
            $calls++;
            throw new TimeoutException('Lost part acknowledgement.');
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        file_put_contents($this->spoolPath($record).'/payload', '12345678');
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame(1, $calls);
        $this->assertSame('failed', $record->fresh()->telegram_state);
        $this->assertSame(0, $record->fresh()->telegram_acked_bytes);
        $this->assertSame(hash('sha256', 'abcdefgh'), $record->fresh()->telegram_pending_digest);
    }

    public function test_lost_worker_ownership_cannot_acknowledge_part_or_release_live_lease(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $action = null;
        $action = $this->fakePartTransport(function () use (&$action) {
            $action->invalidate();

            return true;
        });
        $claim = $action->claim();
        $action->forward($claim);
        $record = ResumableUpload::query()->sole();
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertSame($claim['token'], $record->telegram_lease_token);
        $this->assertNull($action->claim());
    }

    public function test_worker_retains_checkpoint_on_telegram_media_redirect(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;
            if (count($calls) === 1) {
                throw new FileRedirect(-2);
            }

            return true;
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('retrying', $record->telegram_state);
        $this->assertSame('route_redirected', $record->telegram_error);
        $this->assertSame(-4, $record->telegram_dc);
        $this->assertSame(-2, $record->telegram_redirect_dc);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertSame(hash('sha256', 'abcdefgh'), $record->telegram_pending_digest);
        $this->assertNull($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $record->refresh();
        $this->assertSame('parts_ready', $record->telegram_state);
        $this->assertSame(2, $record->telegram_generation);
        $this->assertSame(-2, $calls[1]['dc']);
        $this->assertNotSame($calls[0]['args']['file_id'], $calls[1]['args']['file_id']);
        $this->assertSame($calls[0]['args']['bytes'], $calls[1]['args']['bytes']);
        $this->assertSame([hash('sha256', 'abcdefgh')], $record->telegram_source_digests);
        $this->assertFileExists($this->spoolPath($record).'/payload');
    }

    public function test_preferred_media_dc_redirect_restarts_generation_and_retains_source(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['telegram.transfer_media_dc_mode' => 'preferred', 'telegram.transfer_media_dc_preference' => 'DC 2']);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->twice()->andReturnUsing(function ($connection, $prepare) use (&$calls) {
            $calls[] = $prepare(123456, -2, str_repeat('a', 64));
            if (count($calls) === 1) {
                throw new FileRedirect(-4);
            }

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('retrying', $record->telegram_state);
        $this->assertSame(-4, $record->telegram_redirect_dc);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $record->refresh();
        $this->assertSame('parts_ready', $record->telegram_state);
        $this->assertSame(2, $record->telegram_generation);
        $this->assertSame(-4, $record->telegram_dc);
        $this->assertSame(-4, $calls[1]['dc']);
        $this->assertNotSame($calls[0]['args']['file_id'], $calls[1]['args']['file_id']);
        $this->assertSame($calls[0]['args']['bytes'], $calls[1]['args']['bytes']);
        $this->assertSame([hash('sha256', 'abcdefgh')], $record->telegram_source_digests);
        $this->assertNull($record->telegram_lease_token);
    }

    public function test_explicit_media_dc_pin_rejects_redirect_without_replaying_or_losing_source(): void
    {
        $this->enableForwarding();
        config(['telegram.transfer_media_dc' => 'DC 2']);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare) {
            $request = $prepare(123456, -2, str_repeat('a', 64));
            $this->assertSame(-2, $request['dc']);

            throw new FileRedirect(-4);
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('failed', $record->telegram_state);
        $this->assertSame('media_dc_pin_conflict', $record->telegram_error);
        $this->assertSame(-2, $record->telegram_dc);
        $this->assertSame(1, $record->telegram_generation);
        $this->assertNull($record->telegram_redirect_dc);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertSame(hash('sha256', 'abcdefgh'), $record->telegram_pending_digest);
        $this->assertSame('abcdefgh', file_get_contents($this->spoolPath($record).'/payload'));
        $this->assertNull($record->telegram_lease_token);
        $this->assertNull($action->claim());
    }

    public function test_delayed_worker_does_not_get_a_fresh_rpc_deadline_after_claim(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $this->mock(MadelineProtoPartTransport::class)->shouldNotReceive('send');
        $action = app(ForwardResumableUploadPart::class);
        $claim = $action->claim();
        $this->assertNotNull($claim);
        // Model a delayed consumer fiber without waiting in wall time.
        $claim['deadline']->__unserialize(['expires_at' => hrtime(true) - 1]);
        $action->forward($claim);
        $record = ResumableUpload::query()->sole();
        $this->assertSame('retrying', $record->telegram_state);
        $this->assertSame('timeout', $record->telegram_error);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertNull($record->telegram_file_id);
        $this->assertNull($record->telegram_lease_token);
    }

    public function test_repeated_worker_crashes_exhaust_attempt_budget_without_losing_source(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['resumable-upload.max_part_attempts' => 2]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $this->mock(MadelineProtoPartTransport::class)->shouldNotReceive('send');
        $action = app(ForwardResumableUploadPart::class);
        $first = $action->claim();
        $this->assertNotNull($first);
        $this->travel(121)->seconds();
        $second = $action->claim();
        $this->assertNotNull($second);
        $this->assertNotSame($first['token'], $second['token']);
        $this->travel(121)->seconds();
        $this->assertNull($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('failed', $record->telegram_state);
        $this->assertSame('attempts_exhausted', $record->telegram_error);
        $this->assertSame(2, $record->telegram_attempts);
        $this->assertSame(8, $record->offset);
        $this->assertSame(0, $record->telegram_acked_bytes);
        $this->assertFileExists($this->spoolPath($record).'/payload');
        $this->assertNull($record->telegram_lease_token);
    }

    public function test_expired_ready_generation_replays_after_worker_crash_and_exhausts_restart_budget(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['resumable-upload.generation_max_age_seconds' => 60, 'resumable-upload.max_generation_restarts' => 1]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;

            return true;
        });
        $action->forward($action->claim());
        $this->assertNull($action->claim());
        $this->travel(61)->seconds();
        $abandoned = $action->claim();
        $this->assertNotNull($abandoned);
        $this->assertNull($action->claim());
        $this->travel(121)->seconds();
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('parts_ready', $record->telegram_state);
        $this->assertSame(2, $record->telegram_generation);
        $this->assertSame('generation_expired', $record->telegram_generation_reason);
        $this->assertNotSame($calls[0]['args']['file_id'], $calls[1]['args']['file_id']);
        $this->assertSame($calls[0]['args']['bytes'], $calls[1]['args']['bytes']);
        $this->travel(61)->seconds();
        $action->forward($action->claim());
        $this->assertCount(2, $calls);
        $this->assertSame('failed', $record->fresh()->telegram_state);
        $this->assertSame('generation_exhausted', $record->fresh()->telegram_error);
        $this->assertSame(8, $record->fresh()->offset);
        $this->assertFileExists($this->spoolPath($record).'/payload');
    }

    public function test_generation_replay_rejects_mutated_previous_part(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        config(['resumable-upload.generation_max_age_seconds' => 60]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = 0;
        $action = $this->fakePartTransport(function () use (&$calls) {
            $calls++;

            return true;
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        file_put_contents($this->spoolPath($record).'/payload', '12345678');
        $this->travel(61)->seconds();
        $action->forward($action->claim());
        $this->assertSame(1, $calls);
        $this->assertSame('failed', $record->fresh()->telegram_state);
        $this->assertSame(1, $record->fresh()->telegram_generation);
        $this->assertSame([hash('sha256', 'abcdefgh')], $record->fresh()->telegram_source_digests);
    }

    public function test_generation_does_not_restart_when_authenticated_identity_changes(): void
    {
        $this->enableForwarding();
        $part = PipelinedUploadSpool::PART_BYTES;
        $url = $this->createUpload($part + 1)->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, str_repeat('x', $part))->assertNoContent();
        $calls = 0;
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->andReturnUsing(function ($connection, $prepare) use (&$calls) {
            $prepare($calls === 0 ? 123456 : 654321, -4, str_repeat('a', 64));
            $calls++;

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $this->patchBytes($url, $part, 'z')->assertNoContent();
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame(1, $calls);
        $this->assertSame('failed', $record->telegram_state);
        $this->assertSame(1, $record->telegram_generation);
        $this->assertSame(123456, $record->telegram_self_id);
        $this->assertSame($part, $record->telegram_acked_bytes);
    }

    public function test_invalid_redirect_is_not_replayed(): void
    {
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $action = $this->fakePartTransport(function () {
            throw new FileRedirect(999);
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('failed', $record->telegram_state);
        $this->assertNull($record->telegram_redirect_dc);
        $this->assertSame(1, $record->telegram_generation);
        $this->assertNull($action->claim());
    }

    public function test_missing_remote_part_starts_new_generation_but_invalid_part_count_fails(): void
    {
        $this->enableForwarding();
        $this->freezeTime();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $calls = [];
        $action = $this->fakePartTransport(function ($request) use (&$calls) {
            $calls[] = $request;
            throw RPCErrorException::make(count($calls) === 1 ? 'FILE_PART_0_MISSING' : 'FILE_PARTS_INVALID', 400, '');
        });
        $action->forward($action->claim());
        $record = ResumableUpload::query()->sole();
        $this->assertSame('retrying', $record->telegram_state);
        $this->assertSame('part_missing', $record->telegram_recovery_reason);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $record->refresh();
        $this->assertSame('failed', $record->telegram_state);
        $this->assertSame(2, $record->telegram_generation);
        $this->assertSame('part_missing', $record->telegram_generation_reason);
        $this->assertNotSame($calls[0]['args']['file_id'], $calls[1]['args']['file_id']);
        $this->assertSame($calls[0]['args']['bytes'], $calls[1]['args']['bytes']);
        $this->assertNull($action->claim());
    }

    private function readyPublication(string $bytes = 'abcdefgh'): array
    {
        $this->enableForwarding();
        config(['resumable-upload.publication_enabled' => true]);
        $url = $this->createUpload(strlen($bytes))->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, $bytes)->assertNoContent();
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->andReturnUsing(function ($connection, $prepare) {
            $prepare(123456, -4, str_repeat('a', 64));

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());

        return [$url, ResumableUpload::query()->sole(), $action, $transport];
    }

    private function publicationDocument(int $length): array
    {
        return ['_' => 'messageMediaDocument', 'document' => ['_' => 'document', 'id' => 741,
            'access_hash' => 123, 'file_reference' => 'fixture-reference', 'size' => $length]];
    }

    private function publicationMessage(ResumableUpload $upload, int $id = 97): array
    {
        return ['_' => 'message', 'id' => $id, 'out' => true, 'peer_id' => $upload->telegram_chat_id,
            'message' => 'RoxiFile transfer: '.$upload->id, 'media' => $this->publicationDocument($upload->length)];
    }

    public function test_finalization_verifies_source_and_publishes_one_file_and_operation(): void
    {
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $calls = [];
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use (&$calls, $upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args, $dc) use (&$calls, $upload) {
                $calls[] = $method;
                if ($method === 'messages.uploadMedia') {
                    $this->assertSame(4, $dc);
                    $this->assertSame(md5('abcdefgh'), $args['media']['file']['md5_checksum']);
                    $this->assertSame($upload->telegram_file_id, $args['media']['file']['id']);
                    $this->assertNull($upload->fresh()->publication_started_at);

                    return $this->publicationDocument(8);
                }
                $this->assertSame('messages.sendMedia', $method);
                $this->assertSame($upload->fresh()->publication_random_id, $args['random_id']);
                $this->assertNotNull($upload->fresh()->publication_started_at);
                $this->assertSame(741, $args['media']['id']['id']);
                $this->assertSame('RoxiFile transfer: '.$upload->id, $args['message']);

                return ['updates' => [['_' => 'updateNewChannelMessage', 'message' => $this->publicationMessage($upload)]]];
            });
        });
        $claim = $action->claim();
        $this->assertTrue($claim['publication']);
        $this->assertNull($action->claim());
        $action->forward($claim);
        $upload->refresh();
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia'], $calls);
        $this->assertSame('published', $upload->telegram_state);
        $file = File::query()->sole();
        $this->assertSame($upload->id, $file->uuid);
        $this->assertSame($file->id, $upload->publication_file_id);
        $this->assertSame(97, $file->telegram_message_id);
        $this->assertSame(hash('sha256', 'abcdefgh'), $file->checksum);
        $this->assertSame('uploaded', $file->status->value);
        $op = FileOperation::query()->sole();
        $this->assertSame('completed', $op->status->value);
        $this->assertSame($file->id, $op->file_id);
        $this->assertNull($action->claim());
        $action->forward($claim);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
        $this->headUpload($url)->assertHeader('Roxi-Telegram-State', 'published')->assertHeader('Roxi-Spool-Released', '0');
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        config(['telegram.storage.max_user_bytes' => 16, 'telegram.storage.max_temp_user_bytes' => 8]);
        $this->createUpload(1)->assertConflict();
        config(['telegram.storage.max_temp_user_bytes' => 16]);
        $next = $this->createUpload(8)->assertCreated()->headers->get('Location');
        $this->terminate($next)->assertNoContent();
        $this->terminate($url)->assertNoContent();
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
    }

    public function test_preferred_publication_migration_requests_recovery_before_send(): void
    {
        [$url, $upload, $action, $transport] = $this->readyPublication();
        config(['telegram.transfer_media_dc_mode' => 'preferred', 'telegram.transfer_media_dc_preference' => 'DC 4']);
        $calls = [];
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use (&$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use (&$calls) {
                $calls[] = $method;
                $media = $this->publicationDocument(8);
                $media['document']['dc_id'] = 2;

                return $media;
            });
        });
        $action->forward($action->claim());
        $upload->refresh();
        $this->assertSame(['messages.uploadMedia'], $calls);
        $this->assertSame('retrying', $upload->telegram_state);
        $this->assertSame(-2, $upload->telegram_redirect_dc);
        $this->assertNull($upload->publication_started_at);
        $this->assertNull($upload->telegram_lease_token);
        $this->assertDatabaseCount('files', 0);
        $this->assertFileExists($this->spoolPath($upload).'/payload');
    }

    public function test_pinned_publication_preflight_rejects_document_on_another_dc_before_send(): void
    {
        [$url, $upload, $action, $transport] = $this->readyPublication();
        config(['telegram.transfer_media_dc' => 'DC 4']);
        $calls = [];
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use (&$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use (&$calls) {
                $calls[] = $method;
                $media = $this->publicationDocument(8);
                $media['document']['dc_id'] = 2;

                return $media;
            });
        });
        $action->forward($action->claim());
        $upload->refresh();
        $this->assertSame(['messages.uploadMedia'], $calls);
        $this->assertSame('failed', $upload->telegram_state);
        $this->assertSame('media_dc_pin_conflict', $upload->telegram_error);
        $this->assertNull($upload->publication_started_at);
        $this->assertNull($upload->publication_file_id);
        $this->assertSame(1, $upload->telegram_generation);
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('file_operations', 0);
        $this->assertNull($action->claim());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_lost_publication_ack_reconciles_exact_remote_message_without_second_send(bool $paused): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $admission = app(ResumableUploadAdmission::class);
        $admission->setPaused($paused);
        $calls = [];
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use (&$calls, $upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use (&$calls, $upload) {
                $calls[] = $method;
                if ($method === 'messages.uploadMedia') {
                    return $this->publicationDocument(8);
                }
                if ($method === 'messages.sendMedia') {
                    throw new TimeoutException('Remote accepted but response lost.');
                }
                $wrong = $this->publicationMessage($upload, 99);
                $wrong['peer_id'] = 99999;
                $wrongDoc = $this->publicationMessage($upload, 100);
                $wrongDoc['media']['document']['id'] = 999;

                return ['messages' => [$wrong, $wrongDoc, $this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $upload->refresh();
        $id = $upload->publication_random_id;
        $this->assertSame('reconciling', $upload->telegram_state);
        $this->assertNotNull($upload->publication_started_at);
        $this->assertSame(1, $admission->status()['uncertain']);
        $this->assertFalse($admission->status()['drained']);
        $this->assertDatabaseCount('files', 0);
        $this->terminate($url)->assertConflict();
        $this->assertNull($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia', 'messages.search'], $calls);
        $this->assertSame($id, $upload->fresh()->publication_random_id);
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
        $this->assertSame(1, $admission->status()['cleanup']);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertSame(1, $admission->status()['receipts']);
        $this->assertSame($paused, $admission->status()['drained']);
        $this->headUpload($url)->assertNoContent()->assertHeader('Roxi-Spool-Released', '1');
        $this->terminate($url)->assertNoContent();
    }

    public function test_stuck_fenced_publication_requests_controlled_worker_recovery_and_preserves_checkpoint(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        config(['resumable-upload.auto_dirty_recovery_enabled' => true,
            'resumable-upload.auto_stuck_recovery_enabled' => true,
            'resumable-upload.ipc_drain_max_seconds' => 5,
            'resumable-upload.part_timeout_seconds' => 10,
            'telegram.worker.drain_seconds' => 60]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $routeHealth = app(TransferRouteHealth::class);
        $scope = $routeHealth->scope($this->connection->fresh());
        $this->assertNotNull($scope);
        $routeHealth->failure($scope, 'timeout');
        $routeHealth->failure($scope, 'timeout');
        $this->assertTrue($routeHealth->allows($scope));
        $root = sys_get_temp_dir().'/roxi-stuck-drain-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $session = $root.'/'.hash('sha256', 'fixture');
        $activity = new PersonalSessionActivity(
            new PersonalSessionFence($session));
        $remote = new DeferredFuture;
        $started = new DeferredFuture;
        $settled = new DeferredFuture;
        $calls = [];
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run, $deadline) use ($activity, $remote, $started, $settled, &$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use ($activity, $remote, $started, $settled, $deadline, &$calls) {
                $calls[] = $method;
                if ($method === 'messages.uploadMedia') {
                    return $this->publicationDocument(8);
                }
                $release = $activity->retainNativeCall();
                $settle = $deadline->retainIpcCall($activity);
                \Amp\async(function () use ($remote, $release, $settle, $settled): void {
                    try {
                        $remote->getFuture()->await();
                    } finally {
                        $release();
                        $settle();
                        $settled->complete();
                    }
                })->ignore();
                $started->complete();
                throw new TimeoutException('Stuck fenced IPC fixture.');
            });
        });
        Queue::shouldReceive('connection')->with('redis')->once()->andReturnSelf();
        Queue::shouldReceive('pop')->once()->andReturn(null);
        $health = $this->mock(WorkerHealth::class);
        $health->shouldReceive('recordError')->once()->with(\Mockery::type(NativeIpcRecoveryRequired::class));
        $consumer = app(TelegramQueueConsumer::class);
        $oldStop = RoxiEventHandler::$stopRequested;
        RoxiEventHandler::$stopRequested = false;
        $watcher = EventLoop::repeat(0.1, static fn () => null);
        try {
            try {
                $consumer->tick();
                $started->getFuture()->await(new TimeoutCancellation(2));
                $before = $upload->fresh();
                $this->assertNotNull($before->publication_started_at);
                $this->assertNotNull($before->telegram_lease_token);
                $this->assertFalse($routeHealth->allows($scope), 'A stalled RPC must affect route health before its IPC future settles.');
                $this->assertFalse($consumer->recoveryRequested());
                $this->assertFalse($consumer->shouldExit());
                $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
                $limit = new TimeoutCancellation(8);
                while (! $consumer->recoveryRequested()) {
                    \Amp\delay(0.02, cancellation: $limit);
                }
                $this->assertTrue($consumer->isStopping());
                $this->assertTrue($consumer->shouldExit());
                $this->assertTrue(RoxiEventHandler::$stopRequested);
                $consumer->tick(); // no additional queue pop
                $after = $upload->fresh();
                $this->assertSame($before->telegram_lease_token, $after->telegram_lease_token);
                $this->assertGreaterThanOrEqual(now()->timestamp + 90, $after->telegram_lease_expires_at->timestamp);
                $this->assertSame($before->publication_random_id, $after->publication_random_id);
                $this->assertSame($before->publication_started_at->timestamp, $after->publication_started_at->timestamp);
                $this->assertSame(['messages.uploadMedia', 'messages.sendMedia'], $calls);
                $this->assertDatabaseCount('files', 0);
                $this->assertFileExists($this->spoolPath($upload).'/payload');
                $this->terminate($url)->assertConflict();
                $this->assertNull($action->claim());
            } finally {
                try {
                    $remote->complete(true);
                    $settled->getFuture()->await(new TimeoutCancellation(2));
                } finally {
                    EventLoop::cancel($watcher);
                    RoxiEventHandler::$stopRequested = $oldStop;
                }
            }
            $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'), 'Late settlement cleared the dirty marker.');
            $this->assertNotNull($upload->fresh()->telegram_lease_token);
            $this->assertDatabaseCount('files', 0);
            $this->expectException(RuntimeNotAvailable::class);
            $activity->enter();
        } finally {
            unlink($session.'.roxi-activity');
            unlink($session.'.roxi-owner.lock');
            rmdir($root);
        }
    }

    public function test_detached_publication_keeps_lease_and_reconciles_without_resending_after_drain(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $calls = [];
        $started = new DeferredFuture;
        $remote = new DeferredFuture;
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run, $deadline) use (&$calls, $upload, $started, $remote) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use (&$calls, $upload, $started, $remote, $deadline) {
                $calls[] = $method;
                if ($method === 'messages.uploadMedia') {
                    return $this->publicationDocument(8);
                }
                if ($method === 'messages.sendMedia') {
                    $settle = $deadline->retainIpcCall();
                    \Amp\async(function () use ($remote, $settle): void {
                        try {
                            $remote->getFuture()->await();
                        } finally {
                            $settle();
                        }
                    })->ignore();
                    $started->complete();
                    throw new TimeoutException('Detached publication fixture.');
                }

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $claim = $action->claim();
        $this->assertSame($upload->id, $claim['id']);
        $originalExpiry = $upload->fresh()->telegram_lease_expires_at;
        $this->travel(100)->seconds();
        $watcher = EventLoop::repeat(0.1, static fn () => null);
        $work = \Amp\async(fn () => $action->forward($claim));
        try {
            $limit = new TimeoutCancellation(5);
            $started->getFuture()->await($limit);
            do {
                $limit->throwIfRequested();
                $current = $upload->fresh();
                if ($current->telegram_lease_expires_at?->gt($originalExpiry)) {
                    break;
                }
                \Amp\delay(0.005);
            } while (true);
            $this->assertFalse($work->isComplete());
            $this->assertNotNull($current->publication_started_at);
            $this->assertSame($claim['token'], $current->telegram_lease_token);
            $this->assertSame(1, $current->telegram_lease_slots);
            $random = $current->publication_random_id;
            $this->travel(21)->seconds();
            $this->assertNull($action->claim());
            $this->terminate($url)->assertConflict();
            $this->assertDatabaseCount('files', 0);
            $this->assertFileExists($this->spoolPath($upload).'/payload');
        } finally {
            try {
                $remote->complete(true);
                $work->await(new TimeoutCancellation(5));
            } finally {
                EventLoop::cancel($watcher);
            }
        }
        $this->assertSame('reconciling', $upload->fresh()->telegram_state);
        $this->assertNull($upload->fresh()->telegram_lease_token);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia', 'messages.search'], $calls);
        $this->assertSame($random, $upload->fresh()->publication_random_id);
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
    }

    public function test_ambiguous_search_never_publishes_again_and_retains_source_after_expiry(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        config(['resumable-upload.max_part_attempts' => 1]);
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use ($upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($upload) {
                return match ($method) {
                    'messages.uploadMedia' => $this->publicationDocument(8),
                    'messages.sendMedia' => throw new TimeoutException('Lost reply'),
                    'messages.search' => ['messages' => [$this->publicationMessage($upload), $this->publicationMessage($upload, 98)]],
                    default => throw new \RuntimeException('Unexpected RPC'),
                };
            });
        });
        $action->forward($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('needs_review', $upload->fresh()->telegram_state);
        $this->assertNull($action->claim());
        $this->travel(25)->hours();
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        $this->assertDatabaseCount('resumable_uploads', 1);
        $this->assertDatabaseCount('files', 0);
        $this->terminate($url)->assertConflict();
    }

    public function test_preflight_missing_parts_recovers_before_send_using_same_random_id(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use ($upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($upload) {
                if ($method === 'messages.uploadMedia') {
                    if ($upload->fresh()->telegram_generation === 1) {
                        throw RPCErrorException::make('FILE_PART_0_MISSING', 400, '');
                    }

                    return $this->publicationDocument(8);
                }
                $this->assertSame('messages.sendMedia', $method);

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $upload->refresh();
        $id = $upload->publication_random_id;
        $old = $upload->telegram_file_id;
        $this->assertSame('retrying', $upload->telegram_state);
        $this->assertNull($upload->publication_started_at);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame(2, $upload->fresh()->telegram_generation);
        $this->assertNotSame($old, $upload->fresh()->telegram_file_id);
        $action->forward($action->claim());
        $this->assertSame($id, $upload->fresh()->publication_random_id);
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_corrupted_source_cannot_reach_publication_rpc(): void
    {
        [$url, $upload, $action, $transport] = $this->readyPublication();
        file_put_contents($this->spoolPath($upload).'/payload', '12345678');
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) {
            return $run(123456, -4, str_repeat('a', 64), function () {
                $this->fail('Corrupt bytes reached remote publication.');
            });
        });
        $action->forward($action->claim());
        $this->assertSame('failed', $upload->fresh()->telegram_state);
        $this->assertNull($upload->fresh()->publication_started_at);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_short_send_response_is_only_a_hint_and_is_persisted_for_recovery(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $calls = [];
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use (&$calls, $upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use (&$calls, $upload) {
                $calls[] = $method;
                if ($method === 'messages.uploadMedia') {
                    return $this->publicationDocument(8);
                }
                if ($method === 'messages.sendMedia') {
                    return ['_' => 'updateShortSentMessage', 'id' => 97];
                }
                $this->assertContains($method, ['messages.getMessages', 'channels.getMessages']);
                $this->assertSame([97], $args['id']);
                $this->assertSame(97, $upload->fresh()->publication_candidate_message_id);
                if (count($calls) === 3) {
                    throw new TimeoutException('Direct lookup interrupted.');
                }

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $this->assertSame('reconciling', $upload->fresh()->telegram_state);
        $this->assertSame(97, $upload->fresh()->publication_candidate_message_id);
        $this->assertDatabaseCount('files', 0);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertSame(1, count(array_filter($calls, fn ($method) => $method === 'messages.sendMedia')));
        $this->assertDatabaseCount('files', 1);
    }

    public function test_big_file_publication_uses_input_file_big_and_exact_total_parts(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.publication_enabled' => true]);
        $length = 10 * 1024 * 1024 + 17;
        $url = $this->createUpload($length)->assertCreated()->headers->get('Location');
        $offset = 0;
        while ($offset < $length) {
            $bytes = str_repeat('x', min(PipelinedUploadSpool::MAX_CHUNK_BYTES, $length - $offset));
            $this->patchBytes($url, $offset, $bytes)->assertNoContent();
            $offset += strlen($bytes);
        }
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->times(21)->andReturnUsing(function ($connection, $prepare) {
            $request = $prepare(123456, -4, str_repeat('a', 64));
            $this->assertSame('upload.saveBigFilePart', $request['method']);
            $this->assertSame(21, $request['args']['file_total_parts']);

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        for ($i = 0; $i < 21; $i++) {
            $action->forward($action->claim());
        }
        $upload = ResumableUpload::query()->sole();
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use ($upload, $length) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($upload, $length) {
                if ($method === 'messages.uploadMedia') {
                    $file = $args['media']['file'];
                    $this->assertSame('inputFileBig', $file['_']);
                    $this->assertSame(21, $file['parts']);
                    $this->assertArrayNotHasKey('md5_checksum', $file);

                    return $this->publicationDocument($length);
                }
                $this->assertSame('messages.sendMedia', $method);

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
    }

    private function publishedFixture(): array
    {
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use ($upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use ($upload) {
                return match ($method) {
                    'messages.uploadMedia' => $this->publicationDocument(8),
                    'messages.sendMedia' => ['messages' => [$this->publicationMessage($upload)]],
                    default => throw new \RuntimeException('Unexpected fixture RPC.'),
                };
            });
        });
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);

        return [$url, $upload->fresh(), $action];
    }

    public function test_published_cleanup_releases_all_temporary_quota_and_preserves_receipt_until_expiry(): void
    {
        $this->freezeTime();
        [$url, $upload, $action] = $this->publishedFixture();
        config(['telegram.storage.max_user_bytes' => 16, 'telegram.storage.max_temp_user_bytes' => 8,
            'telegram.storage.max_active_operations' => 1, 'resumable-upload.max_global_bytes' => 8]);
        $this->createUpload(1)->assertConflict();
        config(['resumable-upload.enabled' => false, 'resumable-upload.publication_enabled' => false]);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertSame('cleaned', $upload->fresh()->state);
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
        $this->assertNull($upload->fresh()->telegram_source_digests);
        $this->assertDatabaseCount('files', 1);
        $this->assertDatabaseCount('file_operations', 1);
        $expiry = $upload->fresh()->expires_at->toIso8601String();
        $this->travel(1)->hours();
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertSame($expiry, $upload->fresh()->expires_at->toIso8601String());
        config(['resumable-upload.enabled' => true, 'resumable-upload.publication_enabled' => true]);
        $this->headUpload($url)->assertNoContent()->assertHeader('Roxi-Telegram-State', 'published')
            ->assertHeader('Roxi-Spool-Released', '1')->assertHeader('Upload-Offset', '8');
        $this->patchBytes($url, 8, 'x')->assertConflict();
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
        $this->assertNull($action->claim());
        $other = User::factory()->create();
        $this->actingAs($other)->headUpload($url)->assertNotFound();
        $this->terminate($url)->assertNotFound();
        $next = $this->actingAs($this->owner)->createUpload(8)->assertCreated()->headers->get('Location');
        $this->terminate($next)->assertNoContent();
        $this->travel(24)->hours();
        $this->headUpload($url)->assertStatus(410);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->headUpload($url)->assertNotFound();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_published_cleanup_retries_partial_disk_retirement_and_does_not_follow_links(): void
    {
        [$url, $upload] = $this->publishedFixture();
        $path = $this->spoolPath($upload);
        $unrelated = Storage::disk('local')->path('cleanup-sentinel-'.$upload->id);
        file_put_contents($unrelated, 'keep');
        chmod($unrelated, 0600);
        try {
            symlink($unrelated, $path.'/checkpoint-'.str_repeat('a', 24));
            $this->artisan('files:cleanup-resumable-uploads')->assertFailed();
            $this->assertSame('received', $upload->fresh()->state);
            $this->assertSame('abcdefgh', file_get_contents($path.'/payload'));
            $this->assertSame('keep', file_get_contents($unrelated));
            unlink($path.'/checkpoint-'.str_repeat('a', 24));
            link($unrelated, $path.'/checkpoint-'.str_repeat('b', 24));
            $this->artisan('files:cleanup-resumable-uploads')->assertFailed();
            $this->assertSame('received', $upload->fresh()->state);
            $this->assertFileExists($path.'/payload');
            unlink($path.'/checkpoint-'.str_repeat('b', 24));

            // Simulate process death after unlinking a subset of the spool.
            unlink($path.'/payload');
            $this->headUpload($url)->assertHeader('Roxi-Telegram-State', 'published');
            $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
            $this->assertDirectoryDoesNotExist($path);
            $this->assertSame('cleaned', $upload->fresh()->state);
            $this->assertSame('keep', file_get_contents($unrelated));
            $this->assertDatabaseCount('files', 1);
            $this->assertDatabaseCount('file_operations', 1);
        } finally {
            unlink($unrelated);
        }
    }

    public function test_cleanup_retries_after_directory_already_removed_before_database_commit(): void
    {
        [$url, $upload] = $this->publishedFixture();
        $path = $this->spoolPath($upload);
        foreach (['payload', 'checkpoint', 'writer.lock'] as $name) {
            unlink($path.'/'.$name);
        }
        rmdir($path);
        $this->assertSame('received', $upload->fresh()->state);
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->headUpload($url)->assertHeader('Roxi-Spool-Released', '1');
        $this->terminate($url)->assertNoContent();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_account_cleanup_waits_for_active_part_lease_before_removing_identity(): void
    {
        $this->freezeTime();
        $this->enableForwarding();
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $this->assertNotNull(app(ForwardResumableUploadPart::class)->claim());
        app(DeleteUserProfile::class)->requestDeletion($this->owner);
        $cleanup = app(CleanupUserStorage::class);
        $this->assertFalse($cleanup->handle($this->owner->fresh()));
        $this->assertSame('retiring', $upload->fresh()->state);
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        $this->assertNotNull($this->owner->fresh());
        $this->travel(121)->seconds();
        $this->assertTrue($cleanup->handle($this->owner->fresh()));
        $this->assertNull($this->owner->fresh());
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
    }

    public function test_manual_review_of_uncertain_publication_during_account_deletion_is_read_only(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $this->artisan('files:reconcile-resumable-upload', ['upload' => $upload->id])->assertFailed();
        config(['resumable-upload.max_part_attempts' => 1]);
        $calls = [];
        $transport->shouldReceive('publication')->times(3)->andReturnUsing(function ($connection, $run) use ($upload, &$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use ($upload, &$calls) {
                $calls[] = $method;

                return match ($method) {
                    'messages.uploadMedia' => $this->publicationDocument(8),
                    'messages.sendMedia' => throw new TimeoutException('Remote result uncertain'),
                    'messages.search' => ['messages' => count($calls) === 3 ? [] : [$this->publicationMessage($upload)]],
                    'messages.getHistory' => ['messages' => []],
                    default => throw new \RuntimeException('Unexpected RPC.'),
                };
            });
        });
        $action->forward($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('needs_review', $upload->fresh()->telegram_state);
        $random = $upload->fresh()->publication_random_id;
        app(ResumableUploadAdmission::class)->setPaused(true);
        $this->assertSame(1, app(ResumableUploadAdmission::class)->status()['needs_review']);
        $this->assertFalse(app(ResumableUploadAdmission::class)->status()['drained']);
        app(DeleteUserProfile::class)->requestDeletion($this->owner);
        $cleanup = app(CleanupUserStorage::class);
        $this->assertFalse($cleanup->handle($this->owner->fresh()));
        $this->assertFileExists($this->spoolPath($upload).'/payload');
        $this->assertNotNull($this->connection->fresh());
        config(['resumable-upload.publication_enabled' => false]);
        $this->artisan('files:reconcile-resumable-upload', ['upload' => $upload->id])->assertFailed();
        config(['resumable-upload.publication_enabled' => true]);
        $this->artisan('files:reconcile-resumable-upload', ['upload' => $upload->id])->assertSuccessful();
        $this->artisan('files:reconcile-resumable-upload', ['upload' => $upload->id])->assertFailed();
        $action->forward($action->claim());
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia', 'messages.search', 'messages.getHistory', 'messages.search'], $calls);
        $this->assertSame($random, $upload->fresh()->publication_random_id);
        $this->assertSame('published', $upload->fresh()->telegram_state);
        Queue::fake([TelegramOperationJob::class]);
        $this->assertFalse($cleanup->handle($this->owner->fresh()));
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->assertDirectoryDoesNotExist($this->spoolPath($upload));
        $this->assertSame('deleting', File::withTrashed()->sole()->status->value);
        Queue::assertPushed(TelegramOperationJob::class);
    }

    public function test_cleaned_receipt_does_not_block_normal_connection_file_removal_guard(): void
    {
        [$url, $upload] = $this->publishedFixture();
        $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
        $this->assertSame('cleaned', $upload->fresh()->state);
        try {
            app(ManageTelegramConnection::class)->delete($this->connection);
            $this->fail('Existing published files still require removal confirmation.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('This connection still has file records', $error->getMessage());
        }
        $this->assertDatabaseCount('files', 1);
        $this->headUpload($url)->assertHeader('Roxi-Spool-Released', '1');
    }

    public function test_reconciliation_checks_bounded_destination_history_when_search_is_empty(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        $calls = [];
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use ($upload, &$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($upload, &$calls) {
                $calls[] = $method;
                if ($method === 'messages.getHistory') {
                    $this->assertSame(100, $args['limit']);
                    $this->assertSame($upload->telegram_chat_id, $args['peer']);

                    return ['messages' => [$this->publicationMessage($upload)]];
                }

                return match ($method) {
                    'messages.uploadMedia' => $this->publicationDocument(8),
                    'messages.sendMedia' => throw new TimeoutException('Remote result uncertain'),
                    'messages.search' => ['messages' => []],
                    default => throw new \RuntimeException('Unexpected fixture RPC.'),
                };
            });
        });
        $action->forward($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia', 'messages.search', 'messages.getHistory'], $calls);
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_saved_messages_reconciliation_accepts_exact_self_peer_without_outgoing_flag(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        // Keep real destination authorization consistent with the checkpoint.
        $this->connection->update(['chat_id' => 123456]);
        $upload->forceFill(['telegram_chat_id' => 123456])->save();
        $transport->shouldReceive('publication')->twice()->andReturnUsing(function ($connection, $run) use ($upload) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use ($upload) {
                if ($method === 'messages.uploadMedia') {
                    return $this->publicationDocument(8);
                }
                if ($method === 'messages.sendMedia') {
                    throw new TimeoutException('Remote result uncertain');
                }
                $message = $this->publicationMessage($upload);
                $message['out'] = false;
                $message['peer_id'] = ['_' => 'peerUser', 'user_id' => 123456];
                $foreign = $message;
                $foreign['id'] = 999;
                $foreign['from_id'] = ['_' => 'peerUser', 'user_id' => 987654];
                $foreign['out'] = true; // An explicit foreign sender cannot be rescued by the outgoing flag.

                return ['messages' => [$foreign, $message]];
            });
        });
        $action->forward($action->claim());
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertSame(97, File::query()->sole()->telegram_message_id);
    }

    public function test_session_busy_deferral_preserves_part_attempt_budget_and_source(): void
    {
        $this->freezeTime();
        $this->enableForwarding();
        config(['resumable-upload.max_part_attempts' => 2]);
        $url = $this->createUpload()->assertCreated()->headers->get('Location');
        $this->patchBytes($url, 0, 'abcdefgh')->assertNoContent();
        $upload = ResumableUpload::query()->sole();
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare) {
            $prepare(123456, -4, str_repeat('a', 64));
            throw new TimeoutException('QA first network attempt.');
        });
        $transport->shouldReceive('send')->times(4)->andThrow(new PersonalSessionBusy);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare) {
            $prepare(123456, -4, str_repeat('a', 64));

            return true;
        });
        $action = app(ForwardResumableUploadPart::class);
        $action->forward($action->claim());
        $upload->refresh();
        $id = $upload->telegram_file_id;
        $digest = $upload->telegram_pending_digest;
        $this->assertSame(1, $upload->telegram_attempts);
        for ($i = 0; $i < 4; $i++) {
            $this->travel(6)->seconds();
            $action->forward($action->claim());
            $upload->refresh();
            $this->assertSame('retrying', $upload->telegram_state);
            $this->assertSame('session_busy', $upload->telegram_error);
            $this->assertSame(1, $upload->telegram_attempts);
            $this->assertSame($id, $upload->telegram_file_id);
            $this->assertSame($digest, $upload->telegram_pending_digest);
            $this->assertSame(8, $upload->offset);
            $this->assertSame(0, $upload->telegram_acked_bytes);
            $this->assertNull($upload->telegram_lease_token);
        }
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('parts_ready', $upload->fresh()->telegram_state);
        $this->assertSame($id, $upload->fresh()->telegram_file_id);
        $this->assertSame([$digest], $upload->fresh()->telegram_part_digests);
    }

    public function test_publication_busy_deferrals_preserve_send_marker_and_reconciliation_budget(): void
    {
        $this->freezeTime();
        [$url, $upload, $action, $transport] = $this->readyPublication();
        config(['resumable-upload.max_part_attempts' => 2]);
        $calls = [];
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use (&$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use (&$calls) {
                $calls[] = $method;

                return match ($method) {
                    'messages.uploadMedia' => $this->publicationDocument(8),
                    'messages.sendMedia' => throw new TimeoutException('Remote result uncertain'),
                    default => throw new \RuntimeException('Unexpected RPC.'),
                };
            });
        });
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use (&$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use (&$calls) {
                $calls[] = $method;
                $this->assertContains($method, ['messages.search', 'messages.getHistory']);

                return ['messages' => []];
            });
        });
        $transport->shouldReceive('publication')->times(4)->andThrow(new PersonalSessionBusy);
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use ($upload, &$calls) {
            return $run(123456, -4, str_repeat('a', 64), function ($method) use ($upload, &$calls) {
                $calls[] = $method;
                $this->assertSame('messages.search', $method);

                return ['messages' => [$this->publicationMessage($upload)]];
            });
        });
        $action->forward($action->claim());
        $upload->refresh();
        $random = $upload->publication_random_id;
        $document = $upload->publication_document_id;
        $this->assertNotNull($upload->publication_started_at);
        $this->assertSame(0, $upload->publication_attempts);
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $upload->refresh();
        $this->assertSame(1, $upload->publication_attempts);
        for ($i = 0; $i < 4; $i++) {
            $this->travel(6)->seconds();
            $action->forward($action->claim());
            $upload->refresh();
            $this->assertSame('reconciling', $upload->telegram_state);
            $this->assertSame('session_busy', $upload->telegram_error);
            $this->assertSame(1, $upload->publication_attempts);
            $this->assertSame($random, $upload->publication_random_id);
            $this->assertSame($document, $upload->publication_document_id);
            $this->assertNotNull($upload->publication_started_at);
            $this->assertNull($upload->telegram_lease_token);
            $this->assertDatabaseCount('files', 0);
        }
        $this->travel(6)->seconds();
        $action->forward($action->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $this->assertSame($random, $upload->fresh()->publication_random_id);
        $this->assertSame(['messages.uploadMedia', 'messages.sendMedia', 'messages.search', 'messages.getHistory', 'messages.search'], $calls);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_encrypted_migration_tus_resumes_exact_offset_and_links_publication_receipt_atomically(): void
    {
        $this->enableForwarding();
        config(['resumable-upload.publication_enabled' => true, 'resumable-upload.allow_encrypted' => true]);
        $this->connection->update(['encryption_mode' => 'contents']);
        $from = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'contents']);
        $sourceHeader = 'ROXIF001'.str_repeat('a', 32).pack('JJNN', 7, $from->id, 1048576, 0);
        $sourceBytes = $sourceHeader.str_repeat('a', 23);
        $source = File::factory()->uploaded()->create(['user_id' => $this->owner->id, 'telegram_connection_id' => $from->id,
            'telegram_account_id' => $from->telegram_account_id, 'telegram_chat_id' => $from->chat_id, 'telegram_message_id' => 101,
            'encryption_header' => base64_encode($sourceHeader), 'size' => strlen($sourceBytes), 'checksum' => hash('sha256', $sourceBytes), 'description' => 'preserve']);
        $scope = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($this->owner)['account']];
        $headers = [...$scope, 'Tus-Resumable' => '1.0.0'];
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $candidate = $this->postJson('/encrypted-copy-plans', ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $this->connection->id]]], $scope)->assertCreated()->json('entries.0.tus_candidate');
        $header = 'ROXIF001'.str_repeat('b', 32).pack('JJNN', 7, $this->connection->id, 1048576, 0);
        $bytes = $header.str_repeat('b', 23);
        $registration = ['length' => strlen($bytes), 'connection_id' => $this->connection->id, 'directory_id' => null, 'filename' => 'fixture.bin',
            'encryption_header' => base64_encode($header), 'expected_sha256' => hash('sha256', $bytes), 'protected_metadata' => null, 'plaintext_mime' => 'text/plain'];
        $this->postJson($path.'/0/tus', $registration, $headers)->assertCreated()->assertJsonPath('entries.0.tus_id', $candidate);
        $url = '/files/tus/'.$candidate;
        $this->patchBytes($url, 0, substr($bytes, 0, 40))->assertNoContent()->assertHeader('Upload-Offset', '40');
        $this->getJson($path, $scope)->assertOk()->assertJsonPath('entries.0.tus_offset', 40);
        $this->postJson($path.'/0/tus', $registration, $headers)->assertCreated()->assertJsonPath('entries.0.tus_offset', 40);
        $this->postJson($path.'/0/tus', [...$registration, 'expected_sha256' => str_repeat('0', 64)], $headers)->assertConflict();
        $this->postJson($path.'/0/upload', ['connection_id' => $this->connection->id, 'encrypted' => true, 'ciphertext_digest' => hash('sha256', $bytes),
            'file' => UploadedFile::fake()->createWithContent('fixture.bin', $bytes)], $scope)->assertConflict();
        $this->assertDatabaseCount('resumable_uploads', 1);
        $this->assertDatabaseCount('files', 1);
        $foreign = User::factory()->create();
        $foreignScope = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($foreign)['account'], 'Tus-Resumable' => '1.0.0'];
        $this->actingAs($foreign)->postJson($path.'/0/tus', $registration, $foreignScope)->assertNotFound();
        $this->actingAs($this->owner);
        $this->headUpload($url)->assertNoContent()->assertHeader('Upload-Offset', '40');
        $this->patchBytes($url, 40, substr($bytes, 40))->assertNoContent()->assertHeader('Upload-Offset', (string) strlen($bytes));
        $upload = ResumableUpload::query()->sole();
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('send')->once()->andReturnUsing(function ($connection, $prepare) {
            $prepare(123456, -4, str_repeat('a', 64));

            return true;
        });
        $transport->shouldReceive('publication')->once()->andReturnUsing(function ($connection, $run) use ($upload) {
            return $run(123456, -4, str_repeat('a', 64), fn ($method, $args, $dc) => $method === 'messages.uploadMedia'
                ? $this->publicationDocument($upload->length)
                : ['updates' => [['_' => 'updateNewChannelMessage', 'message' => $this->publicationMessage($upload)]]]);
        });
        $worker = app(ForwardResumableUploadPart::class);
        $worker->forward($worker->claim());
        $worker->forward($worker->claim());
        $this->assertSame('published', $upload->fresh()->telegram_state);
        $target = File::query()->where('uuid', $candidate)->sole();
        $operation = FileOperation::query()->where('file_id', $target->id)->sole();
        $this->assertSame('preserve', $target->description);
        $this->assertSame(hash('sha256', $bytes), $target->checksum);
        $this->assertSame(['batch' => $batch, 'index' => 0], $operation->metadata['encrypted_copy_plan']);
        $this->getJson($path, $scope)->assertJsonPath('entries.0.operation_id', $operation->id)->assertJsonPath('entries.0.file_id', $target->id);
        $this->terminate($url)->assertNoContent();
        $this->assertDatabaseCount('resumable_uploads', 0);
        $this->getJson($path, $scope)->assertJsonPath('entries.0.operation_id', $operation->id)->assertJsonPath('entries.0.status', 'completed');
        $this->assertNotSoftDeleted($source);
    }
}
