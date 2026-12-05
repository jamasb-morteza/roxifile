<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Data\StorageCopyData;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\EncryptedFileFormat;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageEncryptedCopyPlans
{
    public function __construct(private readonly PreparedDownloadIntegrity $integrity, private readonly UploadFile $uploads, private readonly DownloadFile $downloads, private readonly ManageStorageCopies $copies, private readonly ManageResumableUpload $tus) {}

    private function plans(User $owner): Builder
    {
        return DB::table('encrypted_copy_plans')->where('user_id', $owner->id);
    }

    private function get(User $owner, string $batch, bool $lock = false): object
    {
        $plan = $this->plans($owner)->where('batch', $batch)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_if($plan === null, 404);

        return $plan;
    }

    private function entries(object $plan): array
    {
        return json_decode($plan->entries, true, flags: JSON_THROW_ON_ERROR);
    }

    private function sourceIdentity(File $file): string
    {
        return hash('sha256', json_encode([$this->integrity->source($file), $file->directory_id, $file->directory?->path, $file->name, $file->description, $file->tags()->orderBy('tags.id')->pluck('tags.id')->all(), $file->metadata, $this->connectionIdentity($file->connection)], JSON_THROW_ON_ERROR));
    }

    private function connectionIdentity(TelegramConnection $connection): string
    {
        // Password changes may preserve the vault key; require an unchanged
        // destination envelope rather than guessing that a replacement is safe.
        return hash('sha256', json_encode([$connection->id, $connection->telegram_account_id, $connection->chat_id, $connection->encryption_mode, $connection->vault_envelope], JSON_THROW_ON_ERROR));
    }

    private function source(User $owner, int $id, bool $allowObserved = false): File
    {
        $file = File::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($id);
        abort_unless($this->eligible($owner, $file, $allowObserved), 422, 'Invalid migration source.');
        $this->folder($owner, $file->directory_id);

        return $file;
    }

    private function eligible(User $owner, File $file, bool $allowObserved = false): bool
    {
        return $file->status === FileStatus::Uploaded && ! isset($file->metadata['reconciliation'])
            && $file->size > 0 && ($this->hasOriginalChecksum($file) || $allowObserved)
            && $file->telegram_message_id > 0 && $file->connection !== null && $file->connection->user_id === $owner->id
            && $file->connection->status === TelegramConnectionStatus::Connected
            && (($file->connection->encryption_mode === 'none' && $file->encryption_header === null)
                || (in_array($file->connection->encryption_mode, ['contents', 'contents_and_metadata'], true) && is_string($file->encryption_header) && $file->size >= 80 && $this->validEncryptedHeader($file)))
            && $file->telegram_account_id === $file->connection->telegram_account_id && $file->telegram_chat_id === $file->connection->chat_id;
    }

    private function validEncryptedHeader(File $file): bool
    {
        try {
            $header = base64_decode($file->encryption_header, true);

            return app(EncryptedFileFormat::class)->inspectHeader($header, $file->size, $file->telegram_connection_id) === $file->encryption_header;
        } catch (ValidationException) {
            return false;
        }
    }

    private function hasOriginalChecksum(File $file): bool
    {
        return is_string($file->checksum) && preg_match('/^[a-f0-9]{64}$/D', $file->checksum) === 1;
    }

    private function folder(User $owner, ?int $id): ?Directory
    {
        $folder = null;
        $seen = [];
        while ($id !== null) {
            abort_if(isset($seen[$id]) || count($seen) >= 256, 409, 'Invalid folder hierarchy.');
            $seen[$id] = true;
            $current = Directory::query()->where('user_id', $owner->id)->where('purging', false)->lockForUpdate()->findOrFail($id);
            $folder ??= $current;
            $id = $current->parent_id;
        }

        return $folder;
    }

    private function destination(User $owner, File $source, int $id): TelegramConnection
    {
        $connection = TelegramConnection::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($id);
        abort_unless($connection->id !== $source->telegram_connection_id && $connection->chat_id !== null
            && $connection->chat_id !== $source->telegram_chat_id && $connection->telegram_account_id !== null
            && $connection->status === TelegramConnectionStatus::Connected && $connection->encryption_mode === $source->connection->encryption_mode
            && ($source->connection->method !== TelegramMethod::Bot || $source->size <= 20 * 1024 ** 2)
            && $source->size <= min((int) config('telegram.storage.max_upload_kib', 204800) * 1024, $connection->method === TelegramMethod::Bot ? 20 * 1024 ** 2 : PHP_INT_MAX), 422, 'Invalid encrypted destination.');

        return $connection;
    }

    public function create(User $user, string $batch, array $requested, bool $acceptObserved = false): array
    {
        $requested = array_map(fn ($entry) => ['source_id' => (int) $entry['source_id'], 'connection_id' => (int) $entry['connection_id']], $requested);
        $payload = hash('sha256', json_encode($acceptObserved ? [$requested, true] : $requested, JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($user, $batch, $requested, $payload, $acceptObserved): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $previous = $this->plans($owner)->where('batch', $batch)->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload, $payload), 409);

                return;
            }
            abort_if($this->plans($owner)->where('cancelled', false)->where('finished', false)->count() >= 20, 422, 'Finish or cancel an existing encrypted copy plan.');
            $entries = [];
            foreach ($requested as $entry) {
                $source = $this->source($owner, (int) $entry['source_id'], $acceptObserved);
                $destination = $this->destination($owner, $source, (int) $entry['connection_id']);
                abort_unless($source->connection->encryption_mode !== 'none', 422, 'Select protected files or use the mixed tree migration.');
                $entries[] = $this->entry($source, $destination, $source->directory_id, $source->directory?->path);

            }
            $this->plans($owner)->insert(['user_id' => $owner->id, 'batch' => $batch, 'payload' => $payload, 'entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        });

        return $this->show($user, $batch);
    }

    private function entry(File $source, TelegramConnection $destination, ?int $directoryId, ?string $directoryPath): array
    {
        return [
            'source_id' => $source->id, 'source_identity' => $this->sourceIdentity($source),
            'source_connection_id' => $source->telegram_connection_id, 'connection_id' => $destination->id,
            'destination_identity' => $this->connectionIdentity($destination), 'directory_id' => $directoryId,
            'directory_path' => $directoryPath, 'size' => $source->size, 'mode' => $destination->encryption_mode,
            'operation_id' => null, 'file_id' => null, 'digest' => null, 'verified_at' => null,
            'integrity_origin' => $this->hasOriginalChecksum($source) ? 'original' : 'observed',
            'tus_candidate' => $destination->encryption_mode === 'none' ? null : (string) Str::uuid(),
        ];
    }

    public function previewTree(User $user, int $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $tree = $this->copies->tree($owner, $id, fn ($file) => $this->eligible($owner, $file, true));

            return [
                'fingerprint' => $tree['fingerprint'], 'name' => $tree['directories']->first()->name,
                'folders' => $tree['directories']->count(),
                'files' => $tree['files']->map(fn ($file) => ['id' => $file->id, 'size' => $file->size,
                    'source_connection_id' => $file->telegram_connection_id, 'mode' => $file->connection->encryption_mode,
                    'integrity_origin' => $this->hasOriginalChecksum($file) ? 'original' : 'observed'])->all(),
            ];
        });
    }

    public function createTree(User $user, string $batch, int $rootId, string $fingerprint, string $name, array $destinations, bool $acceptObserved = false): array
    {
        ksort($destinations);
        $payload = hash('sha256', json_encode([$rootId, $fingerprint, $name, $destinations, ...($acceptObserved ? [true] : [])], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($user, $batch, $rootId, $fingerprint, $name, $destinations, $payload, $acceptObserved): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $previous = $this->plans($owner)->where('batch', $batch)->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload, $payload), 409);

                return;
            }
            abort_if($this->plans($owner)->where('cancelled', false)->where('finished', false)->count() >= 20, 422, 'Finish or cancel an existing migration.');
            $tree = $this->copies->tree($owner, $rootId, fn ($file) => $this->eligible($owner, $file, $acceptObserved));
            abort_unless(hash_equals($tree['fingerprint'], $fingerprint), 409, 'Source tree changed.');
            $connections = [];
            foreach ($tree['files'] as $source) {
                $mode = $source->connection->encryption_mode;
                abort_unless(isset($destinations[$mode]), 422, 'Choose a destination for each encryption mode.');
                $connections[$source->id] = $this->destination($owner, $source, (int) $destinations[$mode]);
            }
            // All folders are created atomically, before any file is admitted.
            $layout = $this->copies->duplicateTree($owner, $tree, new StorageCopyData(0, null, $batch, [], sourceDirectoryId: $rootId, treeName: $name));
            $paths = collect($layout['folders'])->keyBy('id');
            $entries = [];
            foreach ($tree['files'] as $index => $source) {
                $folderId = $layout['entries'][$index]['directory_id'];
                $entries[] = $this->entry($source, $connections[$source->id], $folderId, $paths[$folderId]['path']);
            }
            $this->plans($owner)->insert(['user_id' => $owner->id, 'batch' => $batch, 'payload' => $payload, 'entries' => json_encode($entries, JSON_THROW_ON_ERROR),
                'tree_context' => json_encode(['name' => $name, 'folders' => $layout['folders']], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        });

        return $this->show($user, $batch);
    }

    private function assertLayout(User $owner, object $plan): void
    {
        if ($plan->tree_context === null) {
            return;
        }
        $layout = json_decode($plan->tree_context, true, flags: JSON_THROW_ON_ERROR);
        $folders = Directory::query()->where('user_id', $owner->id)->where('purging', false)
            ->whereIn('id', array_column($layout['folders'], 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($layout['folders'] as $expected) {
            $folder = $folders->get($expected['id']);
            abort_unless($folder !== null && $folder->path === $expected['path'] && $folder->parent_id === $expected['parent_id'], 409, 'Destination tree changed.');
        }
    }

    private function assertEntry(User $owner, array $entry): File
    {
        $source = $this->source($owner, $entry['source_id'], ($entry['integrity_origin'] ?? 'original') === 'observed');
        $destination = $this->destination($owner, $source, $entry['connection_id']);
        $folder = $this->folder($owner, $entry['directory_id']);
        abort_unless($this->sourceIdentity($source) === $entry['source_identity'] && $this->connectionIdentity($destination) === $entry['destination_identity']
            && $folder?->path === $entry['directory_path'], 409, 'Migration source or destination changed.');

        return $source;
    }

    public function copyPlaintext(User $user, string $batch, int $index): array
    {
        DB::transaction(function () use ($user, $batch, $index): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $plan = $this->get($owner, $batch, true);
            $entries = $this->entries($plan);
            $entry = $entries[$index] ?? null;
            abort_unless($entry !== null && $entry['mode'] === 'none', 422);
            if ($entry['operation_id'] !== null) {
                return;
            }
            $this->nextEntry($plan, $index);
            $this->assertLayout($owner, $plan);
            $source = $this->assertEntry($owner, $entry);
            $operation = $this->copies->reserveMixedEntry($owner, new StorageCopyData($entry['connection_id'], $entry['directory_id'], (string) Str::uuid(),
                [['source_id' => $source->id, 'name' => $source->name]], acceptObserved: ($entry['integrity_origin'] ?? 'original') === 'observed'), $batch, $index);
            $file = $operation->file;
            $entries[$index]['operation_id'] = $operation->id;
            $entries[$index]['file_id'] = $file->id;
            $entries[$index]['digest'] = $file->checksum;
            $entries[$index]['target_header'] = null;
            $entries[$index]['target_metadata'] = $this->targetMetadata($file);
            $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });

        return $this->show($user, $batch);
    }

    private function receiptDigest(array $entry, ?FileOperation $operation, string $batch, int $index): ?string
    {
        if (($entry['integrity_origin'] ?? 'original') !== 'observed' || $entry['mode'] !== 'none') {
            return $entry['digest'];
        }
        if ($entry['mode'] !== 'none' || $operation === null || $operation->operation !== FileOperationType::Copy
            || $operation->status !== FileOperationStatus::Completed || $operation->file_id !== $entry['file_id']
            || ($operation->metadata['encrypted_copy_plan']['batch'] ?? null) !== $batch
            || ($operation->metadata['encrypted_copy_plan']['index'] ?? null) !== $index
            || ($operation->metadata['source_file_id'] ?? null) !== $entry['source_id']
            || ($operation->metadata['storage_copy']['origin'] ?? null) !== 'observed') {
            return null;
        }
        $digest = $operation->metadata['storage_copy']['checksum'] ?? null;
        if (! is_string($digest) || ! preg_match('/^[a-f0-9]{64}$/D', $digest)
            || ($entry['digest'] !== null && ! hash_equals($entry['digest'], $digest))) {
            return null;
        }

        return $digest;
    }

    private function targetMetadata(File $file): string
    {
        return hash('sha256', json_encode([$file->name, $file->description, $file->tags()->orderBy('tags.id')->pluck('tags.id')->all(), $file->metadata['protected_metadata'] ?? null, $file->metadata['plaintext_mime'] ?? null], JSON_THROW_ON_ERROR));
    }

    public function listing(User $owner): array
    {
        return $this->plans($owner)->orderByRaw('CASE WHEN finished = false AND cancelled = false THEN 0 ELSE 1 END')->latest('updated_at')->limit(20)->get()->map(fn ($plan) => ['batch' => $plan->batch, 'finished' => (bool) $plan->finished, 'cancelled' => (bool) $plan->cancelled, 'total' => count($this->entries($plan)), 'verified' => count(array_filter($this->entries($plan), fn ($entry) => $entry['verified_at'] !== null))])->all();
    }

    public function show(User $owner, string $batch): array
    {
        return $this->serialize($owner, $this->get($owner, $batch));
    }

    private function serialize(User $owner, object $plan): array
    {
        $entries = $this->entries($plan);
        $operations = FileOperation::query()->where('user_id', $owner->id)->whereIn('id', array_filter(array_column($entries, 'operation_id')))->get()->keyBy('id');
        $uploads = ResumableUpload::query()->where('user_id', $owner->id)->whereIn('id', array_filter(array_column($entries, 'tus_id')))->get()->keyBy('id');

        return ['batch' => $plan->batch, 'cancelled' => (bool) $plan->cancelled, 'finished' => (bool) $plan->finished,
            'tree_name' => $plan->tree_context === null ? null : json_decode($plan->tree_context, true, flags: JSON_THROW_ON_ERROR)['name'],
            'entries' => array_map(function (array $entry, int $index) use ($operations, $uploads, $plan): array {
                $operation = $operations->get($entry['operation_id']);
                $upload = $uploads->get($entry['tus_id'] ?? null);

                return [
                    ...array_intersect_key($entry, array_flip(['source_id', 'source_connection_id', 'connection_id', 'directory_id', 'size', 'mode', 'operation_id', 'file_id', 'digest', 'verified_at', 'tus_id', 'tus_candidate'])),
                    'integrity_origin' => $entry['integrity_origin'] ?? 'original',
                    'observed_source_digest' => $entry['observed_source_digest'] ?? null,
                    'digest' => $this->receiptDigest($entry, $operation, $plan->batch, $index),
                    'tus_offset' => $upload?->offset, 'tus_state' => $upload?->telegram_state, 'tus_expires_at' => $upload?->expires_at?->toIso8601String(),
                    'status' => $entry['operation_id'] === null ? (isset($entry['tus_id']) ? ($upload === null ? 'missing' : 'tus') : 'waiting') : ($operation?->status->value ?? 'missing'),
                ];
            }, $entries, array_keys($entries))];
    }

    private function nextEntry(object $plan, int $index): array
    {
        abort_if($plan->cancelled || $plan->finished, 409, 'Plan is closed.');
        $entries = $this->entries($plan);
        abort_unless(isset($entries[$index]), 404);
        foreach (array_slice($entries, 0, $index) as $entry) {
            abort_if($entry['verified_at'] === null, 409, 'Finish the previous file first.');
        }

        return $entries[$index];
    }

    private function observationContext(string $batch, int $index, array $entry, File $source): array
    {
        abort_unless(($entry['integrity_origin'] ?? 'original') === 'observed' && $entry['mode'] !== 'none', 422);

        return ['batch' => $batch, 'index' => $index, 'source' => $this->integrity->source($source),
            'expected_digest' => $entry['observed_source_digest'] ?? null];
    }

    public function observe(User $user, string $batch, int $index): FileOperation
    {
        $operation = DB::transaction(function () use ($user, $batch, $index): FileOperation {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $plan = $this->get($owner, $batch, true);
            $entry = $this->nextEntry($plan, $index);
            abort_if($entry['verified_at'] !== null, 409);
            $this->assertLayout($owner, $plan);
            $source = $this->assertEntry($owner, $entry);
            $context = $this->observationContext($batch, $index, $entry, $source);
            $operation = $this->downloads->handle($source, deferDispatch: true, observation: $context);
            $entries = $this->entries($plan);
            $entries[$index]['observation_id'] = $operation->id;
            $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $operation;
        });

        return $operation->refresh();
    }

    public function observedBytes(User $user, string $batch, int $index, int $operationId): FileOperation
    {
        return DB::transaction(function () use ($user, $batch, $index, $operationId): FileOperation {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $plan = $this->get($owner, $batch, true);
            $entry = $this->nextEntry($plan, $index);
            abort_unless($entry['verified_at'] === null && ($entry['observation_id'] ?? null) === $operationId, 409);
            $this->assertLayout($owner, $plan);
            $source = $this->assertEntry($owner, $entry);
            $context = $this->observationContext($batch, $index, $entry, $source);
            $operation = $this->downloads->preparedObservation($source, $operationId, $context);
            abort_unless($operation !== null, 409, 'Prepare the exact legacy ciphertext again.');
            $entries = $this->entries($plan);
            $entries[$index]['observed_source_digest'] = $operation->metadata['observed_ciphertext']['sha256'];
            $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $operation;
        });
    }

    private function requireObservation(array $entry): void
    {
        if (($entry['integrity_origin'] ?? 'original') === 'observed' && $entry['mode'] !== 'none') {
            abort_unless(is_string($entry['observed_source_digest'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $entry['observed_source_digest']), 409, 'Prepare legacy ciphertext before uploading.');
        }
    }

    /** Register exactly one native TUS reservation for a planned encrypted entry. */
    public function registerTus(User $owner, string $batch, int $index, CreateResumableUploadData $data): array
    {
        abort_unless(config('resumable-upload.enabled') && config('resumable-upload.forward_enabled')
            && config('resumable-upload.publication_enabled') && config('resumable-upload.allow_encrypted'), 404);
        $candidate = $this->entries($this->get($owner, $batch))[$index]['tus_candidate'] ?? null;
        abort_unless(is_string($candidate) && Str::isUuid($candidate), 409, 'This plan has no TUS candidate.');
        $fingerprint = hash('sha256', json_encode([$data->length, $data->connectionId, $data->directoryId, $data->filename,
            $data->encryptionHeader, $data->expectedSha256, $data->protectedMetadata, $data->plaintextMime], JSON_THROW_ON_ERROR));
        $this->tus->create($owner, $data,
            existing: function () use ($owner, $batch, $index, $data, $fingerprint): ?ResumableUpload {
                $plan = $this->get($owner, $batch, true);
                $entry = $this->entries($plan)[$index] ?? null;
                abort_if($entry === null, 404);
                abort_unless($entry['mode'] !== 'none' && $data->connectionId === $entry['connection_id']
                    && $data->directoryId === $entry['directory_id'] && $data->length === $entry['size'], 422);
                if (isset($entry['tus_id'])) {
                    abort_unless(hash_equals($entry['tus_fingerprint'], $fingerprint), 409, 'Use the existing TUS receipt.');

                    return ResumableUpload::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($entry['tus_id']);
                }
                $this->nextEntry($plan, $index);
                abort_if($entry['operation_id'] !== null, 409);
                $this->assertLayout($owner, $plan);
                $this->assertEntry($owner, $entry);
                $this->requireObservation($entry);

                return null;
            },
            onReserved: function (ResumableUpload $upload) use ($owner, $batch, $index, $fingerprint): void {
                $plan = $this->get($owner, $batch, true);
                $entries = $this->entries($plan);
                $entry = $entries[$index];
                $entries[$index]['tus_id'] = $upload->id;
                $entries[$index]['tus_fingerprint'] = $fingerprint;
                $entries[$index]['digest'] = $upload->expected_sha256;
                $entries[$index]['target_header'] = $upload->encryption_header;
                if ($entry['mode'] === 'contents') {
                    $source = $this->assertEntry($owner, $entry);
                    $entries[$index]['ordinary_description'] = $source->description;
                    $entries[$index]['ordinary_tags'] = $source->tags()->where('tags.user_id', $owner->id)->pluck('tags.id')->all();
                }
                $upload->forceFill(['migration_context' => ['batch' => $batch, 'index' => $index]])->save();
                $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }, reservationId: $candidate);

        return $this->show($owner, $batch);
    }

    /** Called under the existing native publication owner/upload transaction.
     * Even a cancelled plan retains an already confirmed remote receipt.
     */
    public function recordTusPublication(ResumableUpload $upload, File $file, FileOperation $operation): void
    {
        $context = $upload->migration_context;
        if ($context === null) {
            return;
        }
        $owner = User::query()->findOrFail($upload->user_id);
        $plan = $this->get($owner, $context['batch'], true);
        $entries = $this->entries($plan);
        $index = $context['index'];
        $entry = $entries[$index] ?? null;
        if ($entry === null || ($entry['tus_id'] ?? null) !== $upload->id || $entry['operation_id'] !== null
            || $entry['digest'] !== $file->checksum || $entry['target_header'] !== $file->encryption_header
            || $file->telegram_connection_id !== $entry['connection_id'] || $file->directory_id !== $entry['directory_id']) {
            throw new \RuntimeException('Migration publication receipt does not match the reservation.');
        }
        if ($entry['mode'] === 'contents') {
            $file->update(['description' => $entry['ordinary_description'] ?? null]);
            $file->tags()->sync(DB::table('tags')->where('user_id', $owner->id)->whereIn('id', $entry['ordinary_tags'] ?? [])->pluck('id')->all());
        }
        $entries[$index]['operation_id'] = $operation->id;
        $entries[$index]['file_id'] = $file->id;
        $entries[$index]['target_metadata'] = $this->targetMetadata($file);
        unset($entries[$index]['ordinary_description'], $entries[$index]['ordinary_tags']);
        $operation->update(['metadata' => [...$operation->metadata, 'encrypted_copy_plan' => $context]]);
        $this->plans($owner)->where('batch', $context['batch'])->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    public function upload(User $owner, string $batch, int $index, UploadFileData $data, string $digest): FileOperation
    {
        // The atomic reservation callback locks the plan with the same owner
        // lock as UploadFile. A lost response is recovered from the plan, not
        // by publishing another file with a different random ciphertext.
        $plan = $this->get($owner, $batch);
        $entry = $this->entries($plan)[$index] ?? null;
        abort_if($entry === null, 404);
        abort_if(isset($entry['tus_id']), 409, 'Use the existing TUS receipt.');
        abort_unless($entry['mode'] !== 'none' && $data->encrypted && $data->connection->id === $entry['connection_id'] && $data->directoryId === $entry['directory_id'] && $data->file->getSize() === $entry['size'], 422);
        if ($entry['operation_id'] !== null) {
            abort_unless(hash_equals($entry['digest'], $digest), 409, 'Use the existing upload receipt.');

            return FileOperation::query()->where('user_id', $owner->id)->findOrFail($entry['operation_id']);
        }
        $this->nextEntry($plan, $index);

        return $this->uploads->handle($owner, $data,
            authorizeReservation: function () use ($owner, $batch, $index, $data): void {
                $plan = $this->get($owner, $batch, true);
                $locked = $this->nextEntry($plan, $index);
                $this->assertLayout($owner, $plan);
                abort_unless($locked['operation_id'] === null && ! isset($locked['tus_id']), 409, 'Use the existing upload receipt.');
                $this->assertEntry($owner, $locked);
                $this->requireObservation($locked);
                abort_unless($data->directoryId === $locked['directory_id'] && $locked['mode'] !== 'none', 409);
            },
            onReserved: function (FileOperation $operation) use ($owner, $batch, $index, $digest): void {
                $plan = $this->get($owner, $batch, true);
                $entries = $this->entries($plan);
                $file = $operation->file;
                abort_unless($file !== null && $file->checksum === $digest, 422, 'Ciphertext checksum mismatch.');
                $entries[$index]['operation_id'] = $operation->id;
                $entries[$index]['file_id'] = $file->id;
                $entries[$index]['digest'] = $file->checksum;
                $entries[$index]['target_header'] = $file->encryption_header;
                if ($entries[$index]['mode'] === 'contents') {
                    $source = $this->assertEntry($owner, $entries[$index]);
                    $file->update(['description' => $source->description]);
                    $file->tags()->sync($source->tags()->where('tags.user_id', $owner->id)->pluck('tags.id')->all());
                }
                $entries[$index]['target_metadata'] = $this->targetMetadata($file);
                $operation->update(['metadata' => [...$operation->metadata, 'encrypted_copy_plan' => ['batch' => $batch, 'index' => $index]]]);
                $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }, forceRetainSource: true);
    }

    public function verify(User $user, string $batch, int $index, int $verificationId): array
    {
        DB::transaction(function () use ($user, $batch, $index, $verificationId): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $plan = $this->get($owner, $batch, true);
            $entries = $this->entries($plan);
            $entry = $entries[$index] ?? null;
            abort_if($entry === null, 404);
            if ($entry['verified_at'] !== null) {
                return;
            }
            $this->nextEntry($plan, $index);
            $this->assertLayout($owner, $plan);
            $operation = FileOperation::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($entry['operation_id'] ?? 0);
            $target = $this->source($owner, $entry['file_id'] ?? 0);
            $source = $this->assertEntry($owner, $entry);
            $destination = $this->destination($owner, $source, $entry['connection_id']);
            $this->requireObservation($entry);
            $digest = $this->receiptDigest($entry, $operation, $batch, $index);
            abort_unless($digest !== null && $operation->status === FileOperationStatus::Completed && $operation->operation === ($entry['mode'] === 'none' ? FileOperationType::Copy : FileOperationType::Upload)
                && ($operation->metadata['encrypted_copy_plan']['batch'] ?? null) === $batch && ($operation->metadata['encrypted_copy_plan']['index'] ?? null) === $index
                && $operation->file_id === $target->id && $target->status === FileStatus::Uploaded && $target->checksum === $digest
                && $target->encryption_header === $entry['target_header'] && $this->targetMetadata($target) === $entry['target_metadata'] && $target->size === $entry['size'] && $target->directory_id === $entry['directory_id']
                && $target->telegram_connection_id === $destination->id && $target->telegram_account_id === $destination->telegram_account_id
                && $target->telegram_chat_id === $destination->chat_id && $target->telegram_message_id > 0 && ! isset($target->metadata['reconciliation']), 409);
            $readback = $this->downloads->prepared($target, $verificationId, verifyContent: true);
            abort_unless($readback !== null && $readback->completed_at?->gte($operation->completed_at)
                && ($readback->metadata['integrity_source'] ?? null) === $this->integrity->source($target) && $this->downloads->isReady($readback), 409, 'Verify the exact destination bytes.');
            $entries[$index]['digest'] = $digest;
            $entries[$index]['verified_target_identity'] = $this->integrity->source($target);
            $entries[$index]['verified_at'] = now()->toIso8601String();
            $this->plans($owner)->where('batch', $batch)->update(['entries' => json_encode($entries, JSON_THROW_ON_ERROR),
                'finished' => array_all($entries, fn ($row) => $row['verified_at'] !== null), 'updated_at' => now()]);
        });

        return $this->show($user, $batch);
    }

    /** Internal, under the owner account lock. Require a completed, unchanged
     * verified migration before the experimental grant replacement workflow.
     */
    public function assertVerifiedReplacement(User $owner, string $batch, int $sourceId, int $targetId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Migration replacement requires a transaction.');
        }
        $plan = $this->get($owner, $batch, true);
        abort_unless($plan->finished && ! $plan->cancelled && $sourceId !== $targetId, 409);
        $entry = collect($this->entries($plan))->first(fn ($row) => $row['source_id'] === $sourceId && $row['file_id'] === $targetId);
        abort_unless($entry !== null && $entry['mode'] !== 'none' && $entry['verified_at'] !== null && isset($entry['verified_target_identity']), 409);
        $this->assertLayout($owner, $plan);
        $this->assertEntry($owner, $entry);
        $target = $this->source($owner, $targetId);
        $operation = FileOperation::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($entry['operation_id']);
        abort_unless($operation->file_id === $targetId && $operation->status === FileOperationStatus::Completed
            && $operation->operation === FileOperationType::Upload
            && ($operation->metadata['encrypted_copy_plan']['batch'] ?? null) === $batch
            && $this->integrity->source($target) === $entry['verified_target_identity']
            && $this->targetMetadata($target) === $entry['target_metadata']
            && $target->directory_id === $entry['directory_id'], 409, 'Verified migration target changed.');
    }

    public function cancel(User $user, string $batch): void
    {
        DB::transaction(function () use ($user, $batch): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $plan = $this->get($user, $batch, true);
            if (! $plan->finished) {
                $this->plans($user)->where('batch', $batch)->update(['cancelled' => true, 'updated_at' => now()]);
            }
        });
    }
}
