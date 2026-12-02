<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\ManageTelegramConnection;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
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
}
