<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\GuardStorageRetirement;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Drivers\FakeTelegramStorageDriver;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorageCopyTest extends TestCase
{
    use RefreshDatabase;

    private TelegramConnection $source;

    private TelegramConnection $destination;

    private FakeTelegramStorageDriver $sourceDriver;

    private FakeTelegramStorageDriver $destinationDriver;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = TelegramConnection::factory()->connected()->create(['encryption_mode' => 'none']);
        $this->destination = TelegramConnection::factory()->connected()->create(['user_id' => $this->source->user_id, 'encryption_mode' => 'none']);
        $this->sourceDriver = new FakeTelegramStorageDriver;
        $this->destinationDriver = new FakeTelegramStorageDriver;
        $sourceId = $this->source->id;
        $from = $this->sourceDriver;
        $to = $this->destinationDriver;
        $this->app->bind(StorageManager::class, fn () => new class($sourceId, $from, $to) extends StorageManager
        {
            public function __construct(private int $sourceId, private FakeTelegramStorageDriver $from, private FakeTelegramStorageDriver $to) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $connection->id === $this->sourceId ? $this->from : $this->to;
            }
        });
        $this->actingAs($this->source->user);
        $this->headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($this->source->user)['account']];
    }

    private function upload(string $name = 'original.txt'): File
    {
        $response = $this->postJson('/files/upload', ['connection_id' => $this->source->id, 'file' => UploadedFile::fake()->createWithContent($name, 'content proof')])->assertAccepted();

        return File::findOrFail($response->json('file_id'));
    }

    private function payload(File ...$files): array
    {
        return ['connection_id' => $this->destination->id, 'directory_id' => null, 'request_id' => (string) Str::uuid(),
            'entries' => array_map(fn ($file) => ['source_id' => $file->id, 'name' => 'copy-'.$file->name], $files)];
    }

    public function test_cross_account_copy_readback_and_explicit_reversible_retirement(): void
    {
        $source = $this->upload();
        $payload = $this->payload($source);
        $row = $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->json('copies.0');
        $this->assertSame('completed', $row['status']);
        $target = File::findOrFail($row['file_id']);
        $this->assertSame($this->destination->id, $target->telegram_connection_id);
        $this->assertSame($this->destination->telegram_account_id, $target->telegram_account_id);
        $this->assertSame($source->checksum, $target->checksum);
        $this->assertSame('content proof', $this->destinationDriver->contents[$target->telegram_message_id]);
        $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->assertJsonPath('copies.0.id', $row['id']);
        $changed = $payload;
        $changed['entries'][0]['name'] = 'another.txt';
        $this->postJson('/storage-copies', $changed, $this->headers)->assertConflict();
        $path = '/storage-copies/'.$row['id'];
        $this->postJson($path.'/retire', ['verification_id' => 99999, 'confirmed' => true], $this->headers)->assertConflict();
        $this->assertNotSoftDeleted($source);
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->getJson('/storage-copies?batch='.$payload['request_id'], $this->headers)->assertOk()->assertJsonPath('copies.0.readback_completed', true);
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => false], $this->headers)->assertUnprocessable();
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertNoContent();
        $this->assertSoftDeleted($source);
        $this->assertNotSoftDeleted($target);
        $this->assertSame('content proof', $this->sourceDriver->contents[$source->telegram_message_id]);
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('copies.0.source_trashed', true);
        $this->assertSame(1, count(array_filter($this->destinationDriver->calls, fn ($call) => $call['method'] === 'upload')));
    }

    public function test_batch_quota_and_owner_checks_are_atomic(): void
    {
        $a = $this->upload('a.txt');
        $b = $this->upload('b.txt');
        $this->destination->forceFill(['storage_limit_bytes' => $a->size])->save();
        Queue::fake();
        $payload = $this->payload($a, $b);
        $this->postJson('/storage-copies', $payload, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('files', 2);
        Queue::assertNothingPushed();
        $this->postJson('/storage-copies', $payload)->assertForbidden();
        $foreign = TelegramConnection::factory()->connected()->create(['encryption_mode' => 'none']);
        $payload['connection_id'] = $foreign->id;
        $this->postJson('/storage-copies', $payload, $this->headers)->assertUnprocessable();
        $payload['connection_id'] = $this->destination->id;
        $this->destination->forceFill(['storage_limit_bytes' => null, 'encryption_mode' => 'contents'])->save();
        $this->postJson('/storage-copies', $payload, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('files', 2);
    }

    public function test_corrupt_source_never_sends_and_corrupt_destination_cannot_retire(): void
    {
        config(['telegram.worker.max_attempts' => 1]);
        $source = $this->upload();
        $this->sourceDriver->contents[$source->telegram_message_id] = str_repeat('x', $source->size);
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $this->assertSame('failed', $row['status']);
        $this->assertSame([], $this->destinationDriver->calls);
        $this->sourceDriver->contents[$source->telegram_message_id] = 'content proof';
        $this->postJson('/file-operations/'.$row['id'].'/retry')->assertAccepted();
        $target = File::findOrFail($row['file_id']);
        $this->assertSame('uploaded', $target->status->value);
        $this->destinationDriver->contents[$target->telegram_message_id] = str_repeat('z', $target->size);
        $verification = $this->postJson('/storage-copies/'.$row['id'].'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->assertSame('failed', FileOperation::findOrFail($verification)->status->value);
        $this->postJson('/storage-copies/'.$row['id'].'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertConflict();
        $this->assertNotSoftDeleted($source);
    }

    public function test_retirement_rejects_protected_references_and_expired_readback(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson('/shares', [
            'name' => 'Keep original', 'kind' => 'files', 'file_ids' => [$source->id], 'audience' => 'link', 'permission' => 'downloader',
        ])->assertCreated();
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertUnprocessable();
        $this->assertNotSoftDeleted($source);
        $this->travel(16)->minutes();
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertConflict();
        $this->assertNotSoftDeleted($source);
        $other = User::factory()->create();
        $headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($other)['account']];
        $this->actingAs($other)->getJson('/storage-copies', $headers)->assertExactJson(['copies' => []]);
        $this->postJson($path.'/verify', [], $headers)->assertNotFound();
    }

    public function test_destination_revocation_after_reservation_stops_worker_before_download_or_send(): void
    {
        $source = $this->upload();
        Queue::fake();
        config(['telegram.worker.max_attempts' => 1]);
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $this->sourceDriver->calls = [];
        $this->destination->update(['status' => 'disconnected']);
        app()->call([new TelegramOperationJob($row['id']), 'handle']);
        $this->assertSame('failed', FileOperation::findOrFail($row['id'])->status->value);
        $this->assertSame([], $this->sourceDriver->calls);
        $this->assertSame([], $this->destinationDriver->calls);
        $this->assertNotSoftDeleted($source);
    }

    public function test_observed_only_copy_requires_consent_pins_digest_and_never_retires_original(): void
    {
        $source = $this->upload();
        $source->update(['checksum' => null]);
        $payload = $this->payload($source);
        $this->postJson('/storage-copies', $payload, $this->headers)->assertUnprocessable();
        $payload['accept_observed'] = true;
        $row = $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->json('copies.0');
        $this->assertSame('completed', $row['status']);
        $this->assertSame('observed', $row['integrity_origin']);
        $this->assertNull($source->fresh()->checksum);
        $this->assertSame(hash('sha256', 'content proof'), File::findOrFail($row['file_id'])->checksum);
        $this->assertSame(hash('sha256', 'content proof'), FileOperation::findOrFail($row['id'])->metadata['storage_copy']['checksum']);
        $verification = $this->postJson('/storage-copies/'.$row['id'].'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson('/storage-copies/'.$row['id'].'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertUnprocessable();
        $this->assertNotSoftDeleted($source);
    }

    public function test_folder_tree_is_atomic_and_preserves_nested_and_empty_folders(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Root tree', 'path' => 'Root tree']);
        $nested = Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $root->id, 'name' => 'Nested', 'path' => 'Root tree/Nested']);
        Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $nested->id, 'name' => 'Empty', 'path' => 'Root tree/Nested/Empty']);
        $a = $this->upload('a.txt');
        $b = $this->upload('b.txt');
        $a->update(['directory_id' => $root->id]);
        $b->update(['directory_id' => $nested->id]);
        $preview = $this->getJson('/storage-copies/tree/'.$root->id, $this->headers)->assertOk()->assertJsonPath('folders', 3)->json();
        $payload = ['connection_id' => $this->destination->id, 'directory_id' => null, 'request_id' => (string) Str::uuid(), 'source_directory_id' => $root->id, 'tree_fingerprint' => $preview['fingerprint'], 'tree_name' => 'Copied tree'];
        $this->destination->forceFill(['storage_limit_bytes' => $a->size])->save();
        $this->postJson('/storage-copies', $payload, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('directories', 3);
        $this->assertDatabaseCount('files', 2);
        $this->destination->forceFill(['storage_limit_bytes' => null])->save();
        $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->assertJsonCount(2, 'copies');
        $this->assertDatabaseHas('directories', ['path' => 'Copied tree/Nested/Empty', 'user_id' => $owner->id]);
        $target = Directory::query()->where('path', 'Copied tree/Nested')->firstOrFail();
        $this->assertDatabaseHas('files', ['directory_id' => $target->id, 'name' => 'b.txt', 'status' => 'uploaded']);
        $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted();
        $this->assertDatabaseCount('directories', 6);
        $this->assertDatabaseCount('files', 4);
        $a->update(['name' => 'renamed.txt']);
        $payload['request_id'] = (string) Str::uuid();
        $payload['tree_name'] = 'Another tree';
        $this->postJson('/storage-copies', $payload, $this->headers)->assertConflict();
        $this->assertDatabaseCount('directories', 6);
    }

    public function test_relocation_keeps_file_identity_and_existing_share(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $target = File::findOrFail($row['file_id']);
        $path = '/storage-copies/'.$row['id'];
        $this->postJson('/shares', [
            'name' => 'Keep original', 'kind' => 'files', 'file_ids' => [$source->id], 'audience' => 'link', 'permission' => 'downloader',
        ])->assertCreated();
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $request = ['verification_id' => $verification, 'confirmed' => true];
        $this->postJson($path.'/relocate', $request, $this->headers)->assertNoContent();
        $this->postJson($path.'/relocate', $request, $this->headers)->assertNoContent();
        $retained = $source->fresh();
        $this->assertSame($source->uuid, $retained->uuid);
        $this->assertSame($source->name, $retained->name);
        $this->assertSame($target->telegram_connection_id, $retained->telegram_connection_id);
        $this->assertSame($target->telegram_message_id, $retained->telegram_message_id);
        $this->assertDatabaseMissing('files', ['id' => $target->id]);
        $this->assertDatabaseHas('file_share_items', ['file_id' => $source->id]);
        $archive = File::withTrashed()->findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['archived_file_id']);
        $this->assertSoftDeleted($archive);
        $this->assertSame($source->telegram_chat_id, $archive->telegram_chat_id);
        $this->assertSame('content proof', $this->sourceDriver->contents[$archive->telegram_message_id]);
        $this->assertSame($source->size * 2, (int) File::withTrashed()->sum('size'));
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('copies.0.can_purge_archive', true);
        $this->postJson($path.'/retire', $request + ['permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertConflict();
        $newVerification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/retire', ['verification_id' => $newVerification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $this->assertDatabaseMissing('files', ['id' => $archive->id]);
        $this->assertSame($source->size, (int) File::withTrashed()->sum('size'));
        $this->assertDatabaseHas('file_share_items', ['file_id' => $source->id]);
        $this->assertNull($this->sourceDriver->contents[$archive->telegram_message_id]);
        $this->assertSame('content proof', $this->destinationDriver->contents[$retained->telegram_message_id]);
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('copies.0.can_purge_archive', false)->assertJsonPath('copies.0.purge_status', 'completed');
    }

    public function test_verified_permanent_retirement_releases_quota_only_after_confirmation(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $payload = ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true];
        $this->postJson($path.'/retire', $payload, $this->headers)->assertUnprocessable();
        Queue::fake();
        $this->postJson($path.'/retire', $payload + ['permanent_confirmed' => true], $this->headers)->assertNoContent();
        $this->assertSoftDeleted($source);
        $this->assertSame($source->size * 2, (int) File::withTrashed()->sum('size'));
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->assertSame('completed', $purge->fresh()->status->value);
        $this->assertDatabaseMissing('files', ['id' => $source->id]);
        $this->assertSame($source->size, (int) File::withTrashed()->sum('size'));
        $this->assertNull($this->sourceDriver->contents[$source->telegram_message_id]);
        $this->assertNotSoftDeleted(File::findOrFail($row['file_id']));
    }

    public function test_permanent_retirement_rechecks_destination_after_queueing(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        Queue::fake();
        config(['telegram.worker.max_attempts' => 1]);
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->travel(16)->minutes();
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->assertSame('failed', $purge->fresh()->status->value);
        $this->assertSoftDeleted($source);
        $this->assertSame('content proof', $this->sourceDriver->contents[$source->telegram_message_id]);
        $this->assertSame($source->size * 2, (int) File::withTrashed()->sum('size'));
        $this->deleteJson('/files/'.$source->id.'/purge')->assertUnprocessable();
        $this->postJson('/file-operations/'.$purge->id.'/retry')->assertUnprocessable();
        Queue::fake();
        $newVerification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        app()->call([new TelegramOperationJob($newVerification), 'handle']);
        $this->postJson($path.'/retire', ['verification_id' => $newVerification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $newPurge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertNotSame($purge->id, $newPurge->id);
        app()->call([new TelegramOperationJob($newPurge->id), 'handle']);
        $this->assertSame('completed', $newPurge->fresh()->status->value);
        $this->assertNull($this->sourceDriver->contents[$source->telegram_message_id]);
    }

    public function test_uncertain_remote_retirement_is_not_replayed_and_protects_destination(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        Queue::fake();
        $request = ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true];
        $this->postJson($path.'/retire', $request, $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $calls = $this->sourceDriver->calls;
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->assertSame($calls, $this->sourceDriver->calls);
        $this->postJson('/file-operations/'.$purge->id.'/retry')->assertUnprocessable();
        $this->postJson('/file-operations/'.$purge->id.'/cancel')->assertUnprocessable();
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
        $this->postJson($path.'/retire', $request, $this->headers)->assertNoContent();
        $this->assertSame($purge->id, FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertSame($source->size * 2, (int) File::withTrashed()->sum('size'));
    }

    public function test_large_folder_plan_admits_bounded_waves_without_duplicate_reservation(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Large source', 'path' => 'Large source']);
        $parent = $root;
        for ($i = 0; $i < 17; $i++) {
            $name = 'd'.$i;
            $parent = Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $parent->id, 'name' => $name, 'path' => $parent->path.'/'.$name]);
        }
        for ($i = 0; $i < 90; $i++) {
            $name = 'empty-'.$i;
            Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $root->id, 'name' => $name, 'path' => $root->path.'/'.$name]);
        }
        for ($i = 0; $i < 21; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $this->travel(61)->seconds();
            }
            $this->upload('fixture-'.$i.'.txt')->update(['directory_id' => $parent->id]);
        }
        config(['telegram.storage.max_active_operations' => 3]);
        Queue::fake();
        $preview = $this->getJson('/storage-copies/tree/'.$root->id, $this->headers)->assertOk()->assertJsonPath('folders', 108)->json();
        $batch = (string) Str::uuid();
        $payload = ['connection_id' => $this->destination->id, 'directory_id' => null, 'request_id' => $batch, 'source_directory_id' => $root->id, 'tree_fingerprint' => $preview['fingerprint'], 'tree_name' => 'Large copy'];
        $response = $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 3)->assertJsonPath('plans.0.total', 21)->assertJsonCount(3, 'copies');
        $this->assertDatabaseCount('directories', 216);
        $this->assertDatabaseCount('files', 24);
        $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 3);
        $path = '/storage-copies/plans/'.$batch.'/advance';
        $this->postJson($path, ['cursor' => 3], $this->headers)->assertConflict();
        foreach ($response->json('copies') as $row) {
            app()->call([new TelegramOperationJob($row['id']), 'handle']);
        }
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('plans.0.batch', $batch);
        $this->postJson($path, ['cursor' => 4], $this->headers)->assertConflict();
        $next = $this->postJson($path, ['cursor' => 3], $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 6)->assertJsonCount(6, 'copies');
        $this->postJson($path, ['cursor' => 3], $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 6);
        $this->assertDatabaseCount('files', 27);
        for ($cursor = 6; $cursor < 21; $cursor += 3) {
            foreach ($next->json('copies') as $row) {
                if ($row['status'] === 'pending') {
                    app()->call([new TelegramOperationJob($row['id']), 'handle']);
                }
            }
            $next = $this->postJson($path, ['cursor' => $cursor], $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', $cursor + 3);
        }
        $this->assertDatabaseCount('files', 42);
        $this->assertDatabaseCount('directories', 216);
        $next->assertJsonCount(21, 'copies');
        foreach ($next->json('copies') as $row) {
            if ($row['status'] === 'pending') {
                app()->call([new TelegramOperationJob($row['id']), 'handle']);
            }
        }
        $this->getJson('/storage-copies?batch='.$batch, $this->headers)->assertOk()->assertJsonCount(21, 'copies');
        $this->assertSame(21, File::query()->where('telegram_connection_id', $this->destination->id)->where('status', 'uploaded')->count());
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('plans.0.batch', $batch)->assertJsonPath('plans.0.admitted', 21);
        $this->assertDatabaseHas('directories', ['path' => 'Large copy/empty-89']);
        $this->postJson($path, ['cursor' => 21], $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 21);
    }

    public function test_tree_continuation_rejects_changed_layout_and_foreign_owner_then_allows_cancellation(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Source', 'path' => 'Source']);
        $this->upload('first.txt')->update(['directory_id' => $root->id]);
        $this->upload('second.txt')->update(['directory_id' => $root->id]);
        config(['telegram.storage.max_active_operations' => 1]);
        $preview = $this->getJson('/storage-copies/tree/'.$root->id, $this->headers)->assertOk()->json();
        $batch = (string) Str::uuid();
        $payload = ['connection_id' => $this->destination->id, 'directory_id' => null, 'request_id' => $batch, 'source_directory_id' => $root->id, 'tree_fingerprint' => $preview['fingerprint'], 'tree_name' => 'Destination'];
        $row = $this->postJson('/storage-copies', $payload, $this->headers)->assertAccepted()->assertJsonPath('plans.0.admitted', 1)->json('copies.0');
        $path = '/storage-copies/plans/'.$batch;
        $verification = $this->postJson('/storage-copies/'.$row['id'].'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson('/storage-copies/'.$row['id'].'/retire', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertConflict();
        $foreign = User::factory()->create();
        $foreignHeaders = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($foreign)['account']];
        $this->actingAs($foreign)->postJson($path.'/advance', ['cursor' => 1], $foreignHeaders)->assertNotFound();
        $this->postJson($path.'/cancel', ['confirmed' => true], $foreignHeaders)->assertNotFound();
        $this->actingAs($owner);
        Directory::query()->where('user_id', $owner->id)->where('path', 'Destination')->update(['path' => 'Changed']);
        $this->postJson($path.'/advance', ['cursor' => 1], $this->headers)->assertConflict();
        $this->postJson($path.'/cancel', ['confirmed' => false], $this->headers)->assertUnprocessable();
        $this->postJson($path.'/cancel', ['confirmed' => true], $this->headers)->assertNoContent();
        $this->postJson($path.'/advance', ['cursor' => 1], $this->headers)->assertConflict();
        $this->getJson('/storage-copies?batch='.$batch, $this->headers)->assertJsonPath('plans.0.cancelled', true)->assertJsonCount(1, 'copies');
    }

    public function test_observed_retirement_requires_fresh_independent_source_read_and_explicit_consent(): void
    {
        $source = $this->upload();
        $source->update(['checksum' => null]);
        $row = $this->postJson('/storage-copies', $this->payload($source) + ['accept_observed' => true], $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $payload = ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true];
        $this->postJson($path.'/retire', $payload, $this->headers)->assertUnprocessable();
        $this->assertNotSoftDeleted($source);
        $this->sourceDriver->calls = [];
        $this->postJson($path.'/retire', $payload + ['accept_observed_retirement' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertSame('completed', $purge->status->value);
        $this->assertSame(['download', 'delete'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertSame(hash('sha256', 'content proof'), $purge->metadata['storage_retirement']['observed_digest']);
        $this->assertNotNull($purge->metadata['storage_retirement']['source_readback_at']);
        $this->assertSame(0, $purge->reserved_temp_bytes);
        $this->assertDatabaseMissing('files', ['id' => $source->id]);
        $this->assertSame($source->size, (int) File::withTrashed()->sum('size'));
    }

    public function test_observed_retirement_blocks_changed_source_and_releases_temporary_reservation(): void
    {
        $source = $this->upload();
        $source->update(['checksum' => 'invalid legacy digest']);
        $row = $this->postJson('/storage-copies', $this->payload($source) + ['accept_observed' => true], $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->contents[$source->telegram_message_id] = str_repeat('x', $source->size);
        $this->sourceDriver->calls = [];
        config(['telegram.worker.max_attempts' => 1]);
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true, 'accept_observed_retirement' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertSame('failed', $purge->status->value);
        $this->assertSame(['download'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertSame(0, $purge->reserved_temp_bytes);
        $this->assertNull($purge->metadata['storage_retirement']['remote_delete_started_at'] ?? null);
        $this->assertSoftDeleted($source);
        $this->assertSame('invalid legacy digest', $source->fresh()->checksum);
        $this->assertSame($source->size * 2, (int) File::withTrashed()->sum('size'));
    }

    public function test_review_of_uncertain_retirement_only_settles_explicit_remote_absence(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertSame('needs_review', $purge->status->value);
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('copies.0.can_review_retirement', true);
        $this->sourceDriver->calls = [];
        $this->sourceDriver->existsResult = null;
        $this->postJson($path.'/review', ['verification_id' => $verification], $this->headers)->assertNoContent();
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertSame('inconclusive', $purge->fresh()->metadata['storage_retirement']['observation']);
        $this->sourceDriver->existsResult = true;
        $this->postJson($path.'/review', ['verification_id' => $verification], $this->headers)->assertNoContent();
        $this->assertSame('present', $purge->fresh()->metadata['storage_retirement']['observation']);
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertSoftDeleted($source);
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
        $foreign = User::factory()->create();
        $foreignHeaders = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($foreign)['account']];
        $this->actingAs($foreign)->postJson($path.'/review', ['verification_id' => $verification], $foreignHeaders)->assertNotFound();
        $this->actingAs($this->source->user);
        $this->sourceDriver->existsResult = false;
        $this->sourceDriver->contents[$source->telegram_message_id] = null;
        $this->postJson($path.'/review', ['verification_id' => $verification], $this->headers)->assertNoContent();
        $this->assertSame('completed', $purge->fresh()->status->value);
        $this->assertSame('absent', $purge->fresh()->metadata['storage_retirement']['observation']);
        $this->assertSame(['exists', 'exists', 'exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertDatabaseMissing('files', ['id' => $source->id]);
        $this->assertNotSoftDeleted(File::findOrFail($row['file_id']));
        $this->assertSame($source->size, (int) File::withTrashed()->sum('size'));
    }

    public function test_relocation_preserves_workspace_comments_folder_shares_and_unchanged_member_access(): void
    {
        $owner = $this->source->user;
        $directory = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Team', 'path' => 'Team']);
        $source = $this->upload();
        $source->update(['directory_id' => $directory->id]);
        $workspace = $this->postJson('/workspaces', ['name' => 'Team', 'directory_id' => $directory->id, 'connection_id' => $this->source->id])->assertCreated()->json('id');
        $member = User::factory()->create();
        $invite = $this->postJson('/workspaces/'.$workspace.'/members', ['email' => $member->email, 'role' => 'viewer'])->assertAccepted()->json('id');
        $this->actingAs($member)->postJson('/workspaces/invitations/'.$invite.'/respond', ['decision' => 'accept'])->assertNoContent();
        $comments = '/workspaces/'.$workspace.'/files/'.$source->id.'/comments';
        $comment = $this->postJson($comments, ['body' => 'Original comment'])->assertCreated()->json('id');
        $this->actingAs($owner);
        $share = $this->postJson('/shares', ['name' => 'Folder share', 'kind' => 'folder', 'directory_id' => $directory->id, 'audience' => 'link', 'permission' => 'downloader'])->assertCreated()->json('share.url');
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/relocate', ['verification_id' => $verification, 'confirmed' => true], $this->headers)->assertNoContent();
        $archive = File::withTrashed()->findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['archived_file_id']);
        $this->assertSoftDeleted($archive);
        $this->assertNull($archive->directory_id);
        $this->assertSame($directory->id, $source->fresh()->directory_id);
        $this->assertSame($this->destination->id, $source->fresh()->telegram_connection_id);
        $this->actingAs($member)->getJson($comments)->assertOk()->assertJsonPath('comments.0.id', $comment)->assertJsonPath('comments.0.body', 'Original comment');
        $this->actingAs($owner)->postJson($share.'/files/'.$source->id.'/prepare')->assertAccepted();
        $this->postJson($share.'/files/'.$archive->id.'/prepare')->assertNotFound();
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $this->assertDatabaseMissing('files', ['id' => $archive->id]);
        $this->assertDatabaseHas('workspace_file_comments', ['id' => $comment, 'file_id' => $source->id]);
        $this->assertNotSoftDeleted($source);
    }

    private function encryptedFixture(TelegramConnection $connection, string $salt = 'a'): string
    {
        return 'ROXIF001'.str_repeat($salt, 32).pack('JJNN', 7, $connection->id, 1048576, 0).str_repeat($salt, 23);
    }

    private function encryptedPlanSource(): File
    {
        $this->source->update(['encryption_mode' => 'contents']);
        $this->destination->update(['encryption_mode' => 'contents']);
        $bytes = $this->encryptedFixture($this->source);
        $response = $this->postJson('/files/upload', ['connection_id' => $this->source->id, 'encrypted' => true, 'file' => UploadedFile::fake()->createWithContent('encrypted.bin', $bytes)], $this->headers)->assertAccepted();

        return File::findOrFail($response->json('file_id'));
    }

    public function test_encrypted_plan_resumes_exact_upload_and_verification_without_duplicate_publication(): void
    {
        $source = $this->encryptedPlanSource();
        $second = $this->encryptedPlanSource();
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $payload = ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $this->destination->id], ['source_id' => $second->id, 'connection_id' => $this->destination->id]]];
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertCreated()->assertJsonPath('entries.0.status', 'waiting');
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertCreated();
        $bytes = $this->encryptedFixture($this->destination, 'b');
        $upload = fn () => ['connection_id' => $this->destination->id, 'encrypted' => true, 'ciphertext_digest' => hash('sha256', $bytes), 'file' => UploadedFile::fake()->createWithContent('encrypted.bin', $bytes)];
        $this->postJson($path.'/1/upload', $upload(), $this->headers)->assertConflict();
        $receipt = $this->postJson($path.'/0/upload', $upload(), $this->headers)->assertAccepted()->json();
        $this->getJson($path, $this->headers)->assertOk()->assertJsonPath('entries.0.operation_id', $receipt['operation_id'])->assertJsonPath('entries.0.digest', hash('sha256', $bytes));
        $this->postJson($path.'/0/upload', $upload(), $this->headers)->assertAccepted()->assertJsonPath('operation_id', $receipt['operation_id']);
        $this->assertDatabaseCount('files', 3);
        $this->postJson($path.'/0/verify', ['verification_id' => 99999], $this->headers)->assertConflict();
        $verification = $this->postJson('/files/'.$receipt['file_id'].'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertOk()->assertJsonPath('finished', false);
        $this->getJson('/encrypted-copy-plans', $this->headers)->assertJsonPath('plans.0.batch', $batch)->assertJsonPath('plans.0.verified', 1);
        $secondReceipt = $this->postJson($path.'/1/upload', $upload(), $this->headers)->assertAccepted()->json();
        $verification = $this->postJson('/files/'.$secondReceipt['file_id'].'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/1/verify', ['verification_id' => $verification], $this->headers)->assertOk()->assertJsonPath('finished', true);
        $this->assertDatabaseCount('files', 4);
        $this->assertNotSoftDeleted($source);
        $this->assertNotSoftDeleted($second);
    }

    public function test_encrypted_plan_rejects_foreign_changed_cancelled_and_wrong_digest_requests(): void
    {
        $source = $this->encryptedPlanSource();
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $payload = ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $this->destination->id]]];
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertCreated();
        $foreign = User::factory()->create();
        $foreignHeaders = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($foreign)['account']];
        $this->actingAs($foreign)->getJson($path, $foreignHeaders)->assertNotFound();
        $this->postJson($path.'/cancel', ['confirmed' => true], $foreignHeaders)->assertNotFound();
        $this->actingAs($this->source->user);
        $bytes = $this->encryptedFixture($this->destination, 'b');
        $upload = fn () => ['connection_id' => $this->destination->id, 'encrypted' => true, 'ciphertext_digest' => hash('sha256', $bytes), 'file' => UploadedFile::fake()->createWithContent('encrypted.bin', $bytes)];
        $bad = $upload();
        $bad['ciphertext_digest'] = str_repeat('0', 64);
        $this->postJson($path.'/0/upload', $bad, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('files', 1);
        $source->update(['name' => 'changed']);
        $this->postJson($path.'/0/upload', $upload(), $this->headers)->assertConflict();
        $this->postJson($path.'/cancel', ['confirmed' => true], $this->headers)->assertNoContent();
        $this->postJson($path.'/0/upload', $upload(), $this->headers)->assertConflict();
        $this->getJson($path, $this->headers)->assertJsonPath('cancelled', true);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_mixed_tree_copies_all_three_modes_with_durable_receipts_and_empty_folders(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Mixed', 'path' => 'Mixed']);
        $child = Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $root->id, 'name' => 'Nested', 'path' => 'Mixed/Nested']);
        Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $child->id, 'name' => 'Empty', 'path' => 'Mixed/Nested/Empty']);
        $plain = $this->upload('plain.txt');
        $plain->update(['directory_id' => $child->id, 'description' => 'Ordinary description', 'checksum' => null]);
        $destinations = ['none' => $this->destination->id];
        $sources = [$plain];
        $encryptedDestinations = [];
        foreach (['contents', 'contents_and_metadata'] as $mode) {
            $from = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => $mode]);
            $to = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => $mode]);
            $destinations[$mode] = $to->id;
            $encryptedDestinations[$mode] = $to;
            $bytes = $this->encryptedFixture($from);
            $metadata = ['version' => 1, 'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(32))];
            $payload = ['connection_id' => $from->id, 'directory_id' => $child->id, 'encrypted' => true, 'file' => UploadedFile::fake()->createWithContent((string) Str::uuid(), $bytes)];
            if ($mode === 'contents_and_metadata') {
                $payload['protected_metadata'] = $metadata;
            }
            $sources[] = File::findOrFail($this->postJson('/files/upload', $payload, $this->headers)->assertAccepted()->json('file_id'));
        }
        $this->travel(61)->seconds();
        $preview = $this->getJson('/encrypted-copy-plans/tree/'.$root->id, $this->headers)->assertOk()->assertJsonPath('folders', 3)->assertJsonCount(3, 'files')->assertJsonPath('files.0.integrity_origin', 'observed')->assertJsonPath('files.1.integrity_origin', 'original')->json();
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $payload = ['batch' => $batch, 'source_directory_id' => $root->id, 'fingerprint' => $preview['fingerprint'], 'tree_name' => 'Mixed copy', 'destinations' => $destinations];
        $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('directories', 3);
        $payload['accept_observed'] = true;
        $plan = $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertCreated()->assertJsonCount(3, 'entries')->json();
        $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertCreated()->assertJsonPath('batch', $batch);
        $this->postJson('/encrypted-copy-plans/tree', [...$payload, 'accept_observed' => false], $this->headers)->assertConflict();
        $this->assertDatabaseCount('directories', 6);
        $this->assertDatabaseHas('directories', ['path' => 'Mixed copy/Nested/Empty']);
        $this->assertDatabaseCount('files', 3);
        $first = $this->postJson($path.'/0/copy', [], $this->headers)->assertAccepted()->assertJsonPath('entries.0.status', 'completed')->assertJsonPath('entries.0.integrity_origin', 'observed')->assertJsonPath('entries.0.digest', hash('sha256', 'content proof'))->json('entries.0');
        $this->postJson($path.'/0/copy', [], $this->headers)->assertAccepted()->assertJsonPath('entries.0.operation_id', $first['operation_id']);
        $this->assertDatabaseCount('files', 4);
        $target = File::findOrFail($first['file_id']);
        $this->assertNull($plain->fresh()->checksum);
        $this->assertSame(hash('sha256', 'content proof'), $target->checksum);
        $this->assertSame('Ordinary description', $target->description);
        $this->assertSame('Mixed copy/Nested', $target->directory->path);
        $verification = $this->postJson('/files/'.$target->id.'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertOk();
        $this->getJson('/storage-copies', $this->headers)->assertJsonCount(0, 'copies');
        foreach ([1 => 'contents', 2 => 'contents_and_metadata'] as $index => $mode) {
            $bytes = $this->encryptedFixture($encryptedDestinations[$mode], 'b');
            $upload = ['connection_id' => $destinations[$mode], 'directory_id' => $plan['entries'][$index]['directory_id'], 'encrypted' => true,
                'ciphertext_digest' => hash('sha256', $bytes), 'file' => UploadedFile::fake()->createWithContent((string) Str::uuid(), $bytes)];
            if ($mode === 'contents_and_metadata') {
                $upload['protected_metadata'] = ['version' => 1, 'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(32))];
            }
            $receipt = $this->postJson($path.'/'.$index.'/upload', $upload, $this->headers)->assertAccepted()->json();
            $target = File::findOrFail($receipt['file_id']);
            $this->assertSame('Mixed copy/Nested', $target->directory->path);
            $this->assertSame($mode, $target->connection->encryption_mode);
            $verification = $this->postJson('/files/'.$target->id.'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
            $this->postJson($path.'/'.$index.'/verify', ['verification_id' => $verification], $this->headers)->assertOk()->assertJsonPath('finished', $index === 2);
        }
        $this->getJson($path, $this->headers)->assertOk()->assertJsonPath('finished', true);
        $this->assertDatabaseCount('files', 6);
        foreach ($sources as $source) {
            $this->assertNotSoftDeleted($source);
        }
    }

    public function test_mixed_tree_fails_closed_for_changed_empty_folder_and_unconsented_legacy_source(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Source tree', 'path' => 'Source tree']);
        Directory::factory()->create(['user_id' => $owner->id, 'parent_id' => $root->id, 'name' => 'Empty', 'path' => 'Source tree/Empty']);
        $source = $this->upload();
        $source->update(['directory_id' => $root->id, 'checksum' => null]);

        $preview = $this->getJson('/encrypted-copy-plans/tree/'.$root->id, $this->headers)->assertOk()->json();
        $batch = (string) Str::uuid();
        $payload = ['batch' => $batch, 'source_directory_id' => $root->id, 'fingerprint' => $preview['fingerprint'], 'tree_name' => 'Destination tree', 'destinations' => ['none' => $this->destination->id]];
        $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertUnprocessable();
        $this->postJson('/encrypted-copy-plans/tree', $payload + ['accept_observed' => true], $this->headers)->assertCreated();
        Directory::query()->where('user_id', $owner->id)->where('path', 'Destination tree/Empty')->update(['path' => 'Destination tree/Changed']);
        $this->postJson('/encrypted-copy-plans/'.$batch.'/0/copy', [], $this->headers)->assertConflict();
        $this->assertDatabaseCount('files', 1);
    }

    public function test_encrypted_plan_rejects_live_child_of_trashed_or_purging_ancestor(): void
    {
        $source = $this->encryptedPlanSource();
        $owner = $source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id]);
        $child = Directory::factory()->forParent($root)->create();
        $source->update(['directory_id' => $child->id]);
        $batch = (string) Str::uuid();
        $payload = ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $this->destination->id]]];
        $root->forceFill(['purging' => true])->save();
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertNotFound();
        $root->forceFill(['purging' => false])->save();
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertCreated();
        $root->delete();
        $bytes = $this->encryptedFixture($this->destination, 'b');
        $this->postJson('/encrypted-copy-plans/'.$batch.'/0/upload', ['connection_id' => $this->destination->id, 'directory_id' => $child->id, 'encrypted' => true, 'ciphertext_digest' => hash('sha256', $bytes), 'file' => UploadedFile::fake()->createWithContent('encrypted.bin', $bytes)], $this->headers)->assertNotFound();
        $this->assertDatabaseCount('files', 1);
    }

    public function test_folder_purge_does_not_bypass_retirement_or_leave_folder_marked_purging(): void
    {
        $source = $this->upload();
        $folder = Directory::factory()->create(['user_id' => $source->user_id]);
        $source->update(['directory_id' => $folder->id]);
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        Queue::fake();
        config(['telegram.worker.max_attempts' => 1]);
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->travel(16)->minutes();
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->assertSame('failed', $purge->fresh()->status->value);
        $this->deleteJson('/directories/'.$folder->id.'/purge')->assertUnprocessable();
        $this->assertNotSoftDeleted($folder);
        $this->assertFalse($folder->fresh()->purging);
        $this->assertSoftDeleted($source);
        $this->assertSame('content proof', $this->sourceDriver->contents[$source->telegram_message_id]);
    }

    public function test_mixed_legacy_plaintext_digest_is_recovered_after_async_copy_and_cannot_be_substituted(): void
    {
        $owner = $this->source->user;
        $root = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'Legacy', 'path' => 'Legacy']);
        $source = $this->upload();
        $source->update(['directory_id' => $root->id, 'checksum' => 'malformed legacy digest']);
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $preview = $this->getJson('/encrypted-copy-plans/tree/'.$root->id, $this->headers)->assertOk()->assertJsonPath('files.0.integrity_origin', 'observed')->json();
        $payload = ['batch' => $batch, 'source_directory_id' => $root->id, 'fingerprint' => $preview['fingerprint'], 'tree_name' => 'Legacy copy', 'destinations' => ['none' => $this->destination->id], 'accept_observed' => true];
        $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertCreated();
        Queue::fake();
        $receipt = $this->postJson($path.'/0/copy', [], $this->headers)->assertAccepted()->assertJsonPath('entries.0.status', 'pending')->assertJsonPath('entries.0.digest', null)->json('entries.0');
        $this->postJson($path.'/0/copy', [], $this->headers)->assertAccepted()->assertJsonPath('entries.0.operation_id', $receipt['operation_id']);
        $this->assertDatabaseCount('files', 2);
        $this->postJson($path.'/0/verify', ['verification_id' => 99999], $this->headers)->assertUnprocessable();
        app()->call([new TelegramOperationJob($receipt['operation_id']), 'handle']);
        $digest = hash('sha256', 'content proof');
        $this->getJson($path, $this->headers)->assertOk()->assertJsonPath('entries.0.digest', $digest)->assertJsonPath('entries.0.status', 'completed');
        $target = File::findOrFail($receipt['file_id']);
        $verification = $this->postJson('/files/'.$target->id.'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
        app()->call([new TelegramOperationJob($verification), 'handle']);
        // A new valid-looking checksum on the original must not silently change its identity.
        $source->update(['checksum' => $digest]);
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertConflict();
        $source->update(['checksum' => 'malformed legacy digest']);
        // Even a target row with a different valid digest cannot replace the worker's pinned observation.
        $target->update(['checksum' => str_repeat('0', 64)]);
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertConflict();
        $target->update(['checksum' => $digest]);
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertOk()->assertJsonPath('finished', true)->assertJsonPath('entries.0.digest', $digest);
        $this->assertSame('malformed legacy digest', $source->fresh()->checksum);
        $this->assertNotSoftDeleted($source);
        $this->assertSame(2 * $source->size, (int) File::withTrashed()->sum('size'));
    }

    public function test_legacy_protected_tree_observation_is_plan_scoped_and_pinned_before_migration(): void
    {
        config(['telegram.worker.max_attempts' => 1]);
        $source = $this->encryptedPlanSource();
        $root = Directory::factory()->create(['user_id' => $source->user_id]);
        $source->update(['directory_id' => $root->id, 'checksum' => null]);
        $original = $this->sourceDriver->contents[$source->telegram_message_id];
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $preview = $this->getJson('/encrypted-copy-plans/tree/'.$root->id, $this->headers)->assertOk()->assertJsonPath('files.0.integrity_origin', 'observed')->json();
        $payload = ['batch' => $batch, 'source_directory_id' => $root->id, 'fingerprint' => $preview['fingerprint'], 'tree_name' => 'Protected copy', 'destinations' => ['contents' => $this->destination->id]];
        $this->postJson('/encrypted-copy-plans/tree', $payload, $this->headers)->assertUnprocessable();
        $this->assertDatabaseCount('directories', 1);
        $plan = $this->postJson('/encrypted-copy-plans/tree', $payload + ['accept_observed' => true], $this->headers)->assertCreated()->json();
        $bytes = $this->encryptedFixture($this->destination, 'b');
        $upload = ['connection_id' => $this->destination->id, 'directory_id' => $plan['entries'][0]['directory_id'], 'encrypted' => true,
            'file' => UploadedFile::fake()->createWithContent('encrypted.bin', $bytes), 'ciphertext_digest' => hash('sha256', $bytes)];
        $this->postJson($path.'/0/upload', $upload, $this->headers)->assertConflict();
        $read = $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'completed')->json('operation_id');
        $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('operation_id', $read);
        $operation = FileOperation::findOrFail($read);
        $this->assertArrayNotHasKey('integrity_manifest', $operation->metadata);
        $digest = hash('sha256', $original);
        $this->assertSame($digest, $operation->metadata['observed_ciphertext']['sha256']);
        $this->getJson('/files/'.$source->id.'/download?operation_id='.$read, $this->headers)->assertConflict();
        $this->getJson($path.'/0/observed-bytes?operation_id='.$read)->assertForbidden();
        $foreign = User::factory()->create();
        $scope = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($foreign)['account']];
        $this->actingAs($foreign)->getJson($path.'/0/observed-bytes?operation_id='.$read, $scope)->assertNotFound();
        $this->actingAs($source->user);
        $response = $this->get($path.'/0/observed-bytes?operation_id='.$read, $this->headers)->assertOk()
            ->assertHeader('X-Roxi-Observed-Sha256', $digest)->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertSame($original, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->getJson($path, $this->headers)->assertJsonPath('entries.0.observed_source_digest', $digest);
        // The normal download path must remain strict even after observation.
        $this->postJson('/files/'.$source->id.'/prepare-download', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'failed');
        $this->travel(16)->minutes();
        // A same-size altered ciphertext with the same header cannot replace the pinned digest.
        $this->sourceDriver->contents[$source->telegram_message_id] = substr($original, 0, -1).'z';
        $failed = $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'failed')->json('operation_id');
        $this->getJson($path.'/0/observed-bytes?operation_id='.$failed, $this->headers)->assertConflict();
        $this->sourceDriver->contents[$source->telegram_message_id] = $original;
        $newRead = $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'completed')->json('operation_id');
        $this->assertNotSame($read, $newRead);
        $this->getJson($path.'/0/observed-bytes?operation_id='.$read, $this->headers)->assertConflict();
        $this->get($path.'/0/observed-bytes?operation_id='.$newRead, $this->headers)->assertOk()->assertHeader('X-Roxi-Observed-Sha256', $digest);
        $receipt = $this->postJson($path.'/0/upload', $upload, $this->headers)->assertAccepted()->json();
        $target = File::findOrFail($receipt['file_id']);
        $verification = $this->postJson('/files/'.$target->id.'/prepare-download', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->postJson($path.'/0/verify', ['verification_id' => $verification], $this->headers)->assertOk()->assertJsonPath('finished', true)->assertJsonPath('entries.0.observed_source_digest', $digest);
        $this->assertNull($source->fresh()->checksum);
        $this->assertNotSoftDeleted($source);
        $this->assertDatabaseCount('files', 2);
    }

    public function test_legacy_encrypted_batch_rejects_bad_envelope_cancelled_or_wrong_plan_observation(): void
    {
        $source = $this->encryptedPlanSource();
        $source->update(['checksum' => 'invalid historical digest']);
        $batch = (string) Str::uuid();
        $path = '/encrypted-copy-plans/'.$batch;
        $payload = ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $this->destination->id]]];
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertUnprocessable();
        $this->postJson('/encrypted-copy-plans', $payload + ['accept_observed' => true], $this->headers)->assertCreated();
        $this->postJson('/encrypted-copy-plans', $payload, $this->headers)->assertConflict();
        $original = $this->sourceDriver->contents[$source->telegram_message_id];
        $this->sourceDriver->contents[$source->telegram_message_id] = 'Z'.substr($original, 1);
        $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'failed');
        $this->sourceDriver->contents[$source->telegram_message_id] = $original;
        $read = $this->postJson($path.'/0/observe', [], $this->headers)->assertAccepted()->assertJsonPath('status', 'completed')->json('operation_id');
        $second = (string) Str::uuid();
        $this->postJson('/encrypted-copy-plans', [...$payload, 'batch' => $second, 'accept_observed' => true], $this->headers)->assertCreated();
        $this->getJson('/encrypted-copy-plans/'.$second.'/0/observed-bytes?operation_id='.$read, $this->headers)->assertConflict();
        $this->postJson($path.'/cancel', ['confirmed' => true], $this->headers)->assertNoContent();
        $this->postJson($path.'/0/observe', [], $this->headers)->assertConflict();
        $this->getJson($path.'/0/observed-bytes?operation_id='.$read, $this->headers)->assertConflict();
        $this->assertSame('invalid historical digest', $source->fresh()->checksum);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_inconclusive_retirement_retries_only_read_only_probes_and_settles_once(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->assertSame('needs_review', $purge->status->value);
        $this->sourceDriver->calls = [];
        $this->sourceDriver->existsResult = null;
        $request = ['verification_id' => $verification, 'retry_inconclusive' => true];
        $this->postJson($path.'/review', $request, $this->headers)->assertNoContent();
        $this->assertSame('retrying', $purge->fresh()->status->value);
        $this->assertSame(1, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
        $this->getJson('/storage-copies', $this->headers)->assertJsonPath('copies.0.retirement_review_attempts', 1)->assertJsonPath('copies.0.retirement_review_limit', 3)
            ->assertJsonPath('copies.0.retirement_review_next_at', $purge->fresh()->available_at->toIso8601String());
        // Repeated review requests and early duplicate jobs must not reset or consume the budget.
        $this->postJson($path.'/review', $request, $this->headers)->assertNoContent();
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame(['exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertSame(2 * $source->size, (int) File::withTrashed()->sum('size'));
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
        $this->postJson('/file-operations/'.$purge->id.'/cancel')->assertUnprocessable();
        try {
            app(GuardStorageRetirement::class)->connection($source->user_id, $this->source->id);
            $this->fail('Source connection was not protected during remote reconciliation.');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $this->travel(121)->seconds();
        $this->sourceDriver->throwOnNext = new \RuntimeException('network unavailable');
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame('retrying', $purge->fresh()->status->value);
        $this->assertSame(2, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
        $this->travel(241)->seconds();
        $this->sourceDriver->existsResult = false;
        $this->sourceDriver->contents[$source->telegram_message_id] = null;
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame('completed', $purge->fresh()->status->value);
        $this->assertSame('absent', $purge->fresh()->metadata['storage_retirement']['observation']);
        $this->assertSame(3, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
        $this->assertSame($source->size, (int) File::withTrashed()->sum('size'));
        $this->assertDatabaseMissing('files', ['id' => $source->id]);
        app()->call([new TelegramOperationJob($purge->id), 'handle']);
        $this->postJson($path.'/review', $request, $this->headers)->assertNoContent();
        $this->assertSame(['exists', 'exists', 'exists'], array_column($this->sourceDriver->calls, 'method'));
    }

    public function test_inconclusive_retirement_stops_after_budget_and_does_not_repeat_delete_when_present(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $request = ['verification_id' => $verification, 'retry_inconclusive' => true];
        $this->sourceDriver->calls = [];
        $this->sourceDriver->existsResult = null;
        $this->postJson($path.'/review', $request, $this->headers)->assertNoContent();
        $this->travel(121)->seconds();
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->travel(241)->seconds();
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertSame(3, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
        $this->assertArrayNotHasKey('review_requested', $purge->fresh()->metadata['storage_retirement']);
        $this->travel(121)->seconds();
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame(['exists', 'exists', 'exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->sourceDriver->existsResult = true;
        $this->postJson($path.'/review', $request, $this->headers)->assertNoContent();
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertSame('present', $purge->fresh()->metadata['storage_retirement']['observation']);
        $this->assertSame(1, $purge->fresh()->metadata['storage_retirement']['review_attempts']);
        $this->assertSame(['exists', 'exists', 'exists', 'exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertSoftDeleted($source);
        $this->assertSame(2 * $source->size, (int) File::withTrashed()->sum('size'));
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
    }

    public function test_retirement_absence_cannot_settle_if_destination_changes_during_probe(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->sourceDriver->calls = [];
        $this->sourceDriver->existsResult = false;
        $this->sourceDriver->duringRetirementProbe = fn () => File::findOrFail($row['file_id'])->update(['checksum' => str_repeat('0', 64)]);
        $this->postJson($path.'/review', ['verification_id' => $verification, 'retry_inconclusive' => true], $this->headers)->assertNoContent();
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertSoftDeleted($source);
        $this->assertSame(2 * $source->size, (int) File::withTrashed()->sum('size'));
        $this->assertSame(['exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->deleteJson('/files/'.$row['file_id'])->assertUnprocessable();
    }

    public function test_scheduled_retirement_probe_stops_if_destination_readback_expired(): void
    {
        $source = $this->upload();
        $row = $this->postJson('/storage-copies', $this->payload($source), $this->headers)->assertAccepted()->json('copies.0');
        $path = '/storage-copies/'.$row['id'];
        $verification = $this->postJson($path.'/verify', [], $this->headers)->assertAccepted()->json('operation_id');
        $this->sourceDriver->throwOnNext = new \RuntimeException('connection reset by peer');
        $this->postJson($path.'/retire', ['verification_id' => $verification, 'confirmed' => true, 'permanent' => true, 'permanent_confirmed' => true], $this->headers)->assertNoContent();
        $purge = FileOperation::findOrFail(FileOperation::findOrFail($row['id'])->metadata['storage_copy']['purge_operation_id']);
        $this->sourceDriver->calls = [];
        $this->sourceDriver->existsResult = null;
        $this->postJson($path.'/review', ['verification_id' => $verification, 'retry_inconclusive' => true], $this->headers)->assertNoContent();
        $this->travel(16)->minutes();
        $this->sourceDriver->existsResult = false;
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        $this->assertSame('needs_review', $purge->fresh()->status->value);
        $this->assertArrayNotHasKey('review_requested', $purge->fresh()->metadata['storage_retirement']);
        $this->assertSame(['exists'], array_column($this->sourceDriver->calls, 'method'));
        $this->assertSoftDeleted($source);
        $this->assertSame(2 * $source->size, (int) File::withTrashed()->sum('size'));
    }
}
