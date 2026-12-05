<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CleanupDuplicatesData;
use App\Domains\Files\Data\StorageCopyData;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\DownloadIntegrityException;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageStorageCopies
{
    private const TREE_LIMIT = 1000;

    private const WAVE_LIMIT = 20;

    public function __construct(
        private readonly EnsureStorageCapacity $capacity,
        private readonly PreparedDownloadIntegrity $integrity,
        private readonly DownloadFile $downloads,
        private readonly ManageDuplicateFiles $duplicates,
    ) {}

    private function copies(User $user): Builder
    {
        return FileOperation::query()->where('user_id', $user->id)->where('operation', FileOperationType::Copy)->whereNotNull('metadata->storage_copy->batch')->whereNull('metadata->encrypted_copy_plan');
    }

    private function validConnection(?TelegramConnection $connection, int $userId): bool
    {
        return $connection !== null && $connection->user_id === $userId
            && $connection->status === TelegramConnectionStatus::Connected && $connection->encryption_mode === 'none'
            && $connection->telegram_account_id !== null && $connection->chat_id !== null;
    }

    private function validFile(File $file, bool $allowObserved = false): bool
    {
        return ! $file->trashed() && $file->status === FileStatus::Uploaded && $file->encryption_header === null
            && $file->size > 0 && ($this->hasOriginalChecksum($file) || $allowObserved)
            && ! isset($file->metadata['reconciliation']) && $file->telegram_message_id > 0
            && $this->validConnection($file->connection, $file->user_id)
            && $file->telegram_account_id === $file->connection->telegram_account_id
            && $file->telegram_chat_id === $file->connection->chat_id;
    }

    private function hasOriginalChecksum(File $file): bool
    {
        return is_string($file->checksum) && preg_match('/^[a-f0-9]{64}$/D', $file->checksum) === 1;
    }

    /** Observed bytes never overwrite the original file's checksum. */
    public function validateStaging(FileOperation $operation, File $source, string $path): array
    {
        $proof = $operation->metadata['storage_copy'];
        $observed = ($proof['origin'] ?? 'original') === 'observed';
        if ($observed) {
            $baseline = $source->checksum === null ? $this->integrity->manifest($source) : null;
            $measured = $this->integrity->scan($path);
            if ($measured['size'] !== $source->size || ($baseline !== null && ! hash_equals($baseline['sha256'], $measured['sha256'])) || (is_string($proof['checksum']) && ! hash_equals($proof['checksum'], $measured['sha256']))) {
                throw new DownloadIntegrityException;
            }

            return $measured;
        }

        return $this->integrity->assertValid($source, $path);
    }

    /** Bounded full-tree plan. Do not silently omit files or directories. */
    public function tree(User $user, int $id, ?callable $eligibility = null): array
    {
        $root = Directory::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
        $directories = collect([$root]);
        $frontier = [$root->id];
        $depth = 0;
        while ($frontier !== []) {
            abort_if(++$depth > 128, 422, 'Folder tree is too deep.');
            $children = Directory::query()->where('user_id', $user->id)->whereIn('parent_id', $frontier)->orderBy('id')->limit(self::TREE_LIMIT + 1)->lockForUpdate()->get();
            abort_if($children->contains(fn ($child) => $directories->contains('id', $child->id)) || $directories->count() + $children->count() > self::TREE_LIMIT, 422, 'Folder tree exceeds the supported bounds.');
            $directories = $directories->concat($children);
            $frontier = $children->modelKeys();
        }
        abort_if($directories->contains(fn ($directory) => $directory->purging), 409, 'Folder tree is being deleted.');
        $files = File::query()->where('user_id', $user->id)->whereIn('directory_id', $directories->pluck('id'))->orderBy('id')->limit(self::TREE_LIMIT + 1)->lockForUpdate()->with('connection')->get();
        abort_if($files->isEmpty() || $files->count() > self::TREE_LIMIT || $files->contains(fn ($file) => ! ($eligibility === null ? $this->validFile($file, true) : $eligibility($file))), 422, 'Choose a nonempty tree of at most 1000 eligible files.');
        $fingerprint = hash('sha256', json_encode([
            $directories->map(fn ($d) => [$d->id, $d->parent_id, $d->name, $d->path])->all(),
            $files->map(fn ($f) => [$f->id, $f->directory_id, $f->name, $this->integrity->source($f)])->all(),
        ], JSON_THROW_ON_ERROR));

        return compact('directories', 'files', 'fingerprint');
    }

    public function previewTree(User $user, int $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $tree = $this->tree($user, $id);

            return [
                'fingerprint' => $tree['fingerprint'], 'folders' => $tree['directories']->count(),
                'files' => $tree['files']->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'size' => $f->size, 'connection_id' => $f->telegram_connection_id])->all(),
                'bytes' => $tree['files']->sum('size'),
                'name' => $tree['directories']->first()->name,
            ];
        });
    }

    public function duplicateTree(User $user, array $tree, StorageCopyData $data): array
    {
        $parent = $data->directoryId === null ? null : Directory::query()->where('user_id', $user->id)->where('purging', false)->lockForUpdate()->findOrFail($data->directoryId);
        abort_if($parent !== null && $tree['directories']->contains('id', $parent->id), 422, 'Choose a destination outside the source tree.');
        $map = [];
        foreach ($tree['directories'] as $directory) {
            $isRoot = $directory->id === $data->sourceDirectoryId;
            $newParent = $isRoot ? $parent : $map[$directory->parent_id];
            $name = $isRoot ? trim((string) $data->treeName) : $directory->name;
            abort_if($name === '' || in_array($name, ['.', '..'], true) || mb_strlen($name) > 128 || preg_match('~[\x00-\x1f\x7f/\\\\]~u', $name), 422, 'Invalid folder name.');
            $path = $newParent === null ? $name : $newParent->path.'/'.$name;
            abort_if(mb_strlen($path) > 255 || Directory::query()->where('user_id', $user->id)->where('parent_id', $newParent?->id)->where('name', $name)->exists(), 422, 'Choose a new unused folder name.');
            $new = Directory::create(['user_id' => $user->id, 'parent_id' => $newParent?->id, 'name' => $name, 'path' => $path]);
            $new->tags()->sync($directory->tags()->where('tags.user_id', $user->id)->pluck('tags.id')->all());
            $map[$directory->id] = $new;
        }

        return [
            'entries' => $tree['files']->map(fn ($file) => ['source_id' => $file->id, 'name' => $file->name, 'directory_id' => $map[$file->directory_id]->id, 'size' => $file->size])->all(),
            'folders' => array_values(array_map(fn ($folder) => ['id' => $folder->id, 'path' => $folder->path, 'parent_id' => $folder->parent_id], $map)),
        ];
    }

    public function reserve(User $user, StorageCopyData $data): array
    {
        $payload = $data->sourceDirectoryId === null
            ? ($data->acceptObserved ? [$data->connectionId, $data->directoryId, $data->entries, true] : [$data->connectionId, $data->directoryId, $data->entries])
            : ['tree', $data->sourceDirectoryId, $data->treeFingerprint, $data->treeName, $data->connectionId, $data->directoryId, $data->acceptObserved];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        if ($data->sourceDirectoryId !== null) {
            return $this->reserveTree($user, $data, $hash);
        }

        $operations = DB::transaction(function () use ($user, $data, $hash) {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            abort_if($this->plans($owner)->where('batch', $data->requestId)->exists(), 409, 'This request ID belongs to a tree plan.');
            $previous = $this->copies($owner)->where('metadata->storage_copy->batch', $data->requestId)->orderBy('id')->get();
            if ($previous->isNotEmpty()) {
                abort_unless(($data->sourceDirectoryId !== null || $previous->count() === count($data->entries)) && $previous->every(fn ($op) => ($op->metadata['storage_copy']['payload'] ?? null) === $hash), 409, 'This request ID was used for another batch.');

                return $previous;
            }

            return $this->reserveEntries($owner, $data, $hash, $data->entries);
        });
        foreach ($operations as $operation) {
            if ($operation->wasRecentlyCreated) {
                TelegramOperationJob::dispatch($operation->id);
            }
        }

        return $this->listing($user, $data->requestId);
    }

    /** Internal entry reservation, called under the mixed-plan owner transaction. */
    public function reserveMixedEntry(User $owner, StorageCopyData $data, string $batch, int $index): FileOperation
    {
        $operation = $this->reserveEntries($owner, $data, hash('sha256', json_encode($data->entries, JSON_THROW_ON_ERROR)), $data->entries)->sole();
        $operation->update(['metadata' => [...$operation->metadata, 'encrypted_copy_plan' => ['batch' => $batch, 'index' => $index]]]);
        DB::afterCommit(fn () => TelegramOperationJob::dispatch($operation->id));

        return $operation;
    }

    private function reserveEntries(User $owner, StorageCopyData $data, string $hash, array $entries): Collection
    {
        $ids = array_column($entries, 'source_id');
        $sources = File::query()->where('user_id', $owner->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($sources->count() === count($ids), 404);
        $connections = TelegramConnection::query()->where('user_id', $owner->id)->whereIn('id', [...$sources->pluck('telegram_connection_id')->all(), $data->connectionId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $destination = $connections->get($data->connectionId);
        abort_unless($this->validConnection($destination, $owner->id), 422, 'Choose an active plaintext destination.');
        if ($data->directoryId !== null) {
            Directory::query()->where('user_id', $owner->id)->where('purging', false)->lockForUpdate()->findOrFail($data->directoryId);
        }
        $operations = collect();
        foreach ($entries as $entry) {
            $directoryId = $entry['directory_id'] ?? $data->directoryId;
            $source = $sources->get($entry['source_id']);
            $source->setRelation('connection', $connections->get($source->telegram_connection_id));
            abort_unless($this->validFile($source, $data->acceptObserved) && $source->telegram_connection_id !== $destination->id
                && $source->telegram_chat_id !== $destination->chat_id, 422, 'Choose stored plaintext files in a different storage chat and explicitly accept observed integrity if needed.');
            $maximum = min((int) config('telegram.storage.max_upload_kib', 204800) * 1024, $destination->method === TelegramMethod::Bot ? 20 * 1024 ** 2 : PHP_INT_MAX);
            abort_if($source->size > $maximum || ($source->connection->method === TelegramMethod::Bot && $source->size > 20 * 1024 ** 2), 422, 'A file exceeds the transport size limit.');
            $name = trim($entry['name']);
            if ($name === '' || mb_strlen($name) > 255 || preg_match('~[\x00-\x1f\x7f/\\\\]~u', $name) || File::query()->where('user_id', $owner->id)->where('directory_id', $directoryId)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['entries' => 'Choose distinct unused destination filenames.']);
            }
            $this->capacity->handle($owner, $source->size, $source->size, $destination->id);
            if ($destination->encryption_locked_at === null) {
                $destination->update(['encryption_locked_at' => now()]);
            }
            $original = $this->hasOriginalChecksum($source);
            $copy = $owner->files()->create([
                ...$source->only(['mime_type', 'file_type', 'size', 'description']),
                'checksum' => $original ? $source->checksum : null,
                'telegram_account_id' => $destination->telegram_account_id, 'telegram_connection_id' => $destination->id,
                'telegram_chat_id' => $destination->chat_id, 'directory_id' => $directoryId,
                'name' => $name, 'original_name' => $name, 'extension' => mb_substr(pathinfo($name, PATHINFO_EXTENSION), 0, 16) ?: null,
                'status' => FileStatus::Pending,
            ]);
            $copy->tags()->sync($source->tags()->where('tags.user_id', $owner->id)->pluck('tags.id')->all());
            $operations->push($owner->fileOperations()->create([
                'file_id' => $copy->id, 'telegram_account_id' => $destination->telegram_account_id, 'telegram_connection_id' => $destination->id,
                'operation' => FileOperationType::Copy, 'status' => 'pending', 'reserved_temp_bytes' => $source->size,
                'metadata' => [
                    'file_name' => $name, 'source_file_id' => $source->id, 'temp_path' => null, 'random_id' => random_int(1, PHP_INT_MAX),
                    'storage_copy' => ['batch' => $data->requestId, 'payload' => $hash, 'source_identity' => $this->integrity->source($source),
                        'destination_chat_id' => $destination->chat_id, 'destination_directory_id' => $directoryId, 'checksum' => $original ? $source->checksum : null, 'origin' => $original ? 'original' : 'observed', 'size' => $source->size],
                ],
            ]));
        }

        return $operations;
    }

    private function plans(User $user): \Illuminate\Database\Query\Builder
    {
        return DB::table('storage_copy_plans')->where('user_id', $user->id);
    }

    private function reserveTree(User $user, StorageCopyData $data, string $hash): array
    {
        $operations = DB::transaction(function () use ($user, $data, $hash) {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $previous = $this->plans($owner)->where('batch', $data->requestId)->lockForUpdate()->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload, $hash), 409, 'This request ID was used for another batch.');

                return collect();
            }
            $legacy = $this->copies($owner)->where('metadata->storage_copy->batch', $data->requestId)->get();
            if ($legacy->isNotEmpty()) {
                abort_unless($legacy->every(fn ($op) => ($op->metadata['storage_copy']['payload'] ?? null) === $hash), 409);

                return collect();
            }
            abort_if($this->plans($owner)->where('cancelled', false)->whereColumn('cursor', '<', 'total')->count() >= 20, 422, 'Finish or cancel an existing tree plan.');
            $tree = $this->tree($owner, $data->sourceDirectoryId);
            abort_unless(hash_equals($tree['fingerprint'], (string) $data->treeFingerprint), 409, 'Folder tree changed. Review it again.');
            $destination = TelegramConnection::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($data->connectionId);
            abort_unless($this->validConnection($destination, $owner->id), 422, 'Choose an active plaintext destination.');
            $maximum = min((int) config('telegram.storage.max_upload_kib', 204800) * 1024, $destination->method === TelegramMethod::Bot ? 20 * 1024 ** 2 : PHP_INT_MAX);
            $names = [];
            foreach ($tree['files'] as $file) {
                $name = trim($file->name);
                $key = $file->directory_id.':'.$name;
                abort_if($name === '' || mb_strlen($name) > 255 || preg_match('~[\x00-\x1f\x7f/\\\\]~u', $name) || isset($names[$key]), 422, 'Tree contains invalid or conflicting file names.');
                $names[$key] = true;
                abort_unless($this->validFile($file, $data->acceptObserved) && $file->telegram_chat_id !== $destination->chat_id
                    && $file->telegram_connection_id !== $destination->id && $file->size <= $maximum
                    && ($file->connection->method !== TelegramMethod::Bot || $file->size <= 20 * 1024 ** 2), 422, 'A tree file is not eligible for the selected destination.');
                abort_if($file->size > (int) config('telegram.storage.max_temp_user_bytes', 2 * 1024 ** 3), 422, 'A tree file exceeds temporary transfer capacity.');
            }
            // Advisory whole-tree quota check; only the admitted wave is reserved.
            $this->capacity->handle($owner, $tree['files']->sum('size'), 0, $destination->id);
            $layout = $this->duplicateTree($owner, $tree, $data);
            $manifest = [
                ...$layout, 'source_directory_id' => $data->sourceDirectoryId, 'fingerprint' => $tree['fingerprint'],
                'destination_id' => $destination->id, 'destination_account_id' => $destination->telegram_account_id,
                'destination_chat_id' => $destination->chat_id, 'accept_observed' => $data->acceptObserved, 'name' => $data->treeName,
            ];
            $entries = $this->nextWave($owner, $manifest['entries'], 0);
            $operations = $this->reserveEntries($owner, $data, $hash, $entries);
            $this->plans($owner)->insert([
                'user_id' => $owner->id, 'batch' => $data->requestId, 'payload' => $hash,
                'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'cursor' => count($entries),
                'total' => count($manifest['entries']), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $operations;
        });
        foreach ($operations as $operation) {
            TelegramOperationJob::dispatch($operation->id);
        }

        return $this->listing($user, $data->requestId);
    }

    private function nextWave(User $owner, array $entries, int $cursor): array
    {
        $totals = app(StorageAccounting::class)->totals($owner);
        $slots = max(0, min(self::WAVE_LIMIT, $totals['active_limit'] - $totals['active_operations']));
        $remaining = $totals['temp_limit_bytes'] - $totals['temp_bytes'];
        $wave = [];
        foreach (array_slice($entries, $cursor, $slots) as $entry) {
            if ($entry['size'] > $remaining) {
                break;
            }
            $wave[] = $entry;
            $remaining -= $entry['size'];
        }
        abort_if($wave === [], 409, 'Wait for active transfers or temporary space before continuing the tree.');

        return $wave;
    }

    public function advanceTree(User $user, string $batch, int $cursor): void
    {
        $operations = DB::transaction(function () use ($user, $batch, $cursor) {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $plan = $this->plans($owner)->where('batch', $batch)->lockForUpdate()->first();
            abort_if($plan === null, 404);
            abort_if($plan->cancelled || $cursor > (int) $plan->cursor, 409);
            if ($cursor < (int) $plan->cursor || (int) $plan->cursor === (int) $plan->total) {
                return collect();
            }
            $manifest = json_decode($plan->manifest, true, flags: JSON_THROW_ON_ERROR);
            $tree = $this->tree($owner, $manifest['source_directory_id']);
            abort_unless(hash_equals($manifest['fingerprint'], $tree['fingerprint']), 409, 'Source tree changed. Cancel this plan and review the remaining files.');
            $destination = TelegramConnection::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($manifest['destination_id']);
            abort_unless($this->validConnection($destination, $owner->id) && $destination->telegram_account_id === $manifest['destination_account_id']
                && $destination->chat_id === $manifest['destination_chat_id'], 409, 'Destination changed.');
            $folders = Directory::query()->where('user_id', $owner->id)->where('purging', false)->whereIn('id', array_column($manifest['folders'], 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($manifest['folders'] as $expected) {
                $folder = $folders->get($expected['id']);
                abort_unless($folder !== null && $folder->path === $expected['path'] && $folder->parent_id === $expected['parent_id'], 409, 'Destination folder tree changed.');
            }
            $entries = $this->nextWave($owner, $manifest['entries'], $cursor);
            $data = new StorageCopyData($destination->id, null, $batch, [], $manifest['accept_observed']);
            $operations = $this->reserveEntries($owner, $data, $plan->payload, $entries);
            $this->plans($owner)->where('batch', $batch)->update(['cursor' => $cursor + count($entries), 'updated_at' => now()]);

            return $operations;
        });
        foreach ($operations as $operation) {
            TelegramOperationJob::dispatch($operation->id);
        }
    }

    public function cancelTree(User $user, string $batch): void
    {
        DB::transaction(function () use ($user, $batch): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $plan = $this->plans($owner)->where('batch', $batch)->lockForUpdate()->first();
            abort_if($plan === null, 404);
            $this->plans($owner)->where('batch', $batch)->update(['cancelled' => true, 'updated_at' => now()]);
        });
    }

    public function treePlans(User $user, ?string $batch = null): array
    {
        return $this->plans($user)->when($batch !== null, fn ($q) => $q->where('batch', $batch))
            ->orderByRaw('CASE WHEN cancelled = false AND cursor < total THEN 0 ELSE 1 END')
            ->latest('updated_at')->limit(20)->get()->map(function ($plan): array {
                $manifest = json_decode($plan->manifest, true, flags: JSON_THROW_ON_ERROR);

                return ['batch' => $plan->batch, 'name' => $manifest['name'], 'admitted' => (int) $plan->cursor, 'total' => (int) $plan->total, 'cancelled' => (bool) $plan->cancelled];
            })->all();
    }

    private function assertTreeAdmitted(User $owner, FileOperation $operation): void
    {
        abort_if($this->plans($owner)->where('batch', $operation->metadata['storage_copy']['batch'])->where('cancelled', false)->whereColumn('cursor', '<', 'total')->exists(), 409, 'Finish or cancel the remaining tree before retiring a source.');
    }

    /** Recheck both identities before any new send or source retirement. */
    public function workerSource(FileOperation $operation): File
    {
        $proof = $operation->metadata['storage_copy'];
        $source = File::query()->where('user_id', $operation->user_id)->find($operation->metadata['source_file_id']);
        if ($source === null || ! $this->validFile($source, ($proof['origin'] ?? 'original') === 'observed') || ! hash_equals($proof['source_identity'], $this->integrity->source($source))) {
            throw new \RuntimeException('Storage copy source changed or is unavailable.');
        }
        $target = $operation->file()->first();
        if ($target === null || $target->user_id !== $operation->user_id || $target->encryption_header !== null
            || ! $this->validConnection($target->connection, $operation->user_id)
            || $target->telegram_connection_id !== $operation->telegram_connection_id
            || $target->telegram_account_id !== $operation->telegram_account_id || $target->telegram_account_id !== $target->connection->telegram_account_id
            || $target->telegram_chat_id !== $target->connection->chat_id || $target->telegram_chat_id !== $proof['destination_chat_id']
            || $target->checksum !== $proof['checksum'] || $target->size !== $proof['size']) {
            throw new \RuntimeException('Storage copy destination changed or is unavailable.');
        }

        return $source;
    }

    private function completedTarget(FileOperation $operation): File
    {
        $target = $operation->file()->first();
        $proof = $operation->metadata['storage_copy'];
        abort_unless($operation->status === FileOperationStatus::Completed && $target !== null && $this->validFile($target)
            && $target->user_id === $operation->user_id && $target->telegram_connection_id === $operation->telegram_connection_id
            && $target->telegram_account_id === $operation->telegram_account_id && $target->telegram_chat_id === $proof['destination_chat_id']
            && $target->checksum === $proof['checksum'] && $target->size === $proof['size'], 409, 'The completed destination is no longer available.');

        return $target;
    }

    public function listing(User $user, ?string $batch = null, ?int $sourceId = null): array
    {
        $rows = $this->copies($user)
            ->when($batch !== null, fn ($q) => $q->where('metadata->storage_copy->batch', $batch))
            ->when($sourceId !== null, fn ($q) => $q->where('metadata->source_file_id', $sourceId))
            ->latest('id')->limit($batch !== null && $this->plans($user)->where('batch', $batch)->exists() ? self::TREE_LIMIT : 20)->with(['file', 'connection'])->get();
        $targets = $rows->pluck('file_id')->filter();
        $downloads = FileOperation::query()->where('user_id', $user->id)->whereIn('file_id', $targets)->where('operation', FileOperationType::Download)
            ->whereIn('id', function ($q) use ($user, $targets): void {
                $q->from('file_operations')->where('user_id', $user->id)->whereIn('file_id', $targets)->where('operation', 'download')->groupBy('file_id')->selectRaw('MAX(id)');
            })->get()->keyBy('file_id');

        $purges = FileOperation::query()->where('user_id', $user->id)->whereIn('id', $rows->map(fn ($row) => $row->metadata['storage_copy']['purge_operation_id'] ?? null)->filter())->get()->keyBy('id');

        $sources = File::withTrashed()->where('user_id', $user->id)->whereIn('id', $rows->map(fn ($row) => $row->metadata['storage_copy']['archived_file_id'] ?? $row->metadata['source_file_id']))->get()->keyBy('id');

        return $rows->map(function (FileOperation $op) use ($downloads, $purges, $sources): array {
            $download = $downloads->get($op->file_id);
            $proof = $op->metadata['storage_copy'];
            $file = $op->file;
            $readback = $file && $op->status === FileOperationStatus::Completed && $op->completed_at !== null && $download?->status === FileOperationStatus::Completed
                && $download->completed_at?->gte($op->completed_at)
                && is_string($download->metadata['expires_at'] ?? null) && now()->lt($download->metadata['expires_at'])
                && ($download->metadata['integrity_source'] ?? null) === $this->integrity->source($file);

            $source = $sources->get($proof['archived_file_id'] ?? $op->metadata['source_file_id']);
            $purge = $purges->get($proof['purge_operation_id'] ?? null);
            $canPurgeArchive = $source?->trashed()
                && (! isset($proof['relocated_at']) || isset($proof['archived_identity']) || isset($proof['source_identity']))
                && ($purge === null || (in_array($purge->status, [FileOperationStatus::Failed, FileOperationStatus::Cancelled], true)
                    && ($purge->metadata['storage_retirement']['guarded_v2'] ?? false)
                    && ! isset($purge->metadata['storage_retirement']['remote_delete_started_at'])));

            return [
                'can_purge_archive' => (bool) $canPurgeArchive,
                'can_review_retirement' => $purge?->status === FileOperationStatus::NeedsReview && isset($purge->metadata['storage_retirement']['remote_delete_started_at']),
                'retirement_observation' => $purge?->metadata['storage_retirement']['observation'] ?? null,
                'retirement_review_attempts' => $purge?->metadata['storage_retirement']['review_attempts'] ?? null,
                'retirement_review_limit' => $purge?->metadata['storage_retirement']['review_limit'] ?? null,
                'retirement_review_next_at' => $purge?->status === FileOperationStatus::Retrying && ($purge->metadata['storage_retirement']['review_requested'] ?? false) ? $purge->available_at?->toIso8601String() : null,
                'id' => $op->id, 'batch' => $proof['batch'], 'source_id' => $op->metadata['source_file_id'], 'file_id' => $op->file_id,
                'name' => $file?->name ?? $op->metadata['file_name'], 'destination' => $op->connection?->name, 'status' => $op->status->value,
                'progress' => $op->progress, 'integrity_origin' => $proof['origin'] ?? 'original', 'source_trashed' => isset($proof['source_trashed_at']), 'verification_id' => $download?->id,
                'verification_status' => $download?->status->value, 'readback_completed' => (bool) $readback,
                'relocated' => isset($proof['relocated_at']), 'archived_file_id' => $proof['archived_file_id'] ?? null,
                'purge_status' => $purges->get($proof['purge_operation_id'] ?? null)?->status->value,
            ];
        })->all();
    }

    public function verify(User $user, int $id): FileOperation
    {
        $operation = $this->copies($user)->findOrFail($id);

        return $this->downloads->handle($this->completedTarget($operation));
    }

    /** A verified migration keeps the source logical identity, not its remote pointer. */
    public function relocate(User $user, int $id, int $verificationId): void
    {
        DB::transaction(function () use ($user, $id, $verificationId): void {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            $operation = $this->copies($owner)->lockForUpdate()->findOrFail($id);
            $this->assertTreeAdmitted($owner, $operation);
            $proof = $operation->metadata['storage_copy'];
            if (isset($proof['relocated_at'])) {
                return;
            }
            abort_if(isset($proof['source_trashed_at']) || ($proof['origin'] ?? 'original') !== 'original', 422, 'Only an unretired original-checksum copy can preserve identity.');
            File::query()->where('user_id', $owner->id)->whereIn('id', [$operation->file_id, $operation->metadata['source_file_id']])->orderBy('id')->lockForUpdate()->get();
            [$source, $target] = $this->verifiedPair($operation, $verificationId);
            app(GuardStorageRetirement::class)->file($source);
            app(GuardStorageRetirement::class)->file($target);
            $snapshot = $this->duplicates->preview($owner, $target);
            $rows = collect($snapshot['files'])->keyBy('id');
            // Preserve logical-ID and unchanged-path dependencies. Remote
            // aliases, transport receipts and active operations remain blocked.
            $sourceAllowed = ['shared', 'collection', 'version', 'playlist', 'favorite', 'media_history', 'metadata', 'workspace', 'shared_folder'];
            abort_if($snapshot['truncated'] || ! isset($rows[$source->id], $rows[$target->id])
                || array_diff($rows[$source->id]['blockers'], $sourceAllowed) !== []
                || array_diff($rows[$target->id]['blockers'], ['metadata']) !== [], 422, 'Dependencies or remote references require review before identity-preserving migration.');
            abort_if(DB::table('encrypted_file_grants')->where('file_id', $source->id)->exists()
                || DB::table('encrypted_collection_entries')->where('file_id', $source->id)->exists(), 422, 'Cryptographic grants cannot be rebound.');
            // Do not leave a retryable historical mutation pointing at the
            // original ID after changing its remote identity.
            abort_if(FileOperation::query()->where('user_id', $owner->id)->whereIn('file_id', [$source->id, $target->id])
                ->whereIn('status', ['failed', 'cancelled'])->exists(), 422, 'Historical retryable operations require review before moving the file identity.');
            // The temporary target must still be an unused independent copy.
            abort_if($target->name !== ($operation->metadata['file_name'] ?? null)
                || $target->description !== $source->description || array_diff(array_keys($target->metadata ?? []), ['telegram_metadata_owned_caption']) !== []
                || (array_key_exists('destination_directory_id', $proof) && $target->directory_id !== $proof['destination_directory_id'])
                || DB::table('personal_file_marks')->where('file_id', $target->id)->exists()
                || $target->tags()->orderBy('tags.id')->pluck('tags.id')->all() !== $source->tags()->orderBy('tags.id')->pluck('tags.id')->all(), 409, 'The independent copy has been edited. Keep both files.');
            $remoteColumns = ['telegram_connection_id', 'telegram_account_id', 'telegram_chat_id', 'telegram_message_id', 'telegram_media_id', 'telegram_file_id'];
            $oldRemote = $source->only($remoteColumns);
            $newRemote = $target->only($remoteColumns);
            // Retain original remote bytes and account for them until their
            // explicit permanent removal. No remote mutation in this transaction.
            $privateArchive = in_array('shared_folder', $rows[$source->id]['blockers'], true) || in_array('workspace', $rows[$source->id]['blockers'], true);
            $archive = $owner->files()->create([
                ...$source->only(['name', 'original_name', 'extension', 'mime_type', 'file_type', 'size', 'checksum', 'directory_id']),
                ...($privateArchive ? ['directory_id' => null] : []),
                ...$oldRemote, 'status' => FileStatus::Uploaded,
                'metadata' => ['storage_archive_of' => $source->id, 'storage_archive_directory_id' => $source->directory_id],
            ]);
            $archive->delete();
            // The logical source ID/UUID, path, tags, comments, shares,
            // playlist memberships and version memberships are not replaced.
            $source->forceFill([...$newRemote, 'metadata' => array_merge($source->metadata ?? [], ['telegram_metadata_owned_caption' => $target->metadata['telegram_metadata_owned_caption'] ?? false])])->save();
            $metadata = $operation->metadata;
            $metadata['storage_copy']['relocated_at'] = now()->toIso8601String();
            $metadata['storage_copy']['archived_file_id'] = $archive->id;
            $metadata['storage_copy']['archived_identity'] = $this->integrity->source($archive);
            $metadata['storage_copy']['original_target_id'] = $target->id;
            $metadata['storage_copy']['relocation_verification_id'] = $verificationId;
            $metadata['storage_copy']['retained_identity'] = $this->integrity->source($source);
            $operation->forceFill(['file_id' => $source->id, 'metadata' => $metadata])->save();
            // Only metadata for the unused provisional ID is removed. The
            // new remote message is now referenced by the stable source ID.
            $target->forceDelete();
        });
    }

    /** @return array{File,File} */
    private function verifiedPair(FileOperation $operation, int $verificationId): array
    {
        $target = $this->completedTarget($operation);
        try {
            $source = $this->workerSource($operation);
        } catch (\RuntimeException) {
            abort(409, 'Source or destination changed. Review the files.');
        }
        abort_unless($source->telegram_chat_id !== $target->telegram_chat_id, 409);
        $this->requireReadback($operation, $target, $verificationId);

        return [$source, $target];
    }

    private function requireReadback(FileOperation $operation, File $target, int $verificationId): void
    {
        $verification = $this->downloads->prepared($target, $verificationId, verifyContent: true);
        abort_unless($verification !== null && $verification->completed_at?->gte($operation->completed_at)
            && ($verification->metadata['integrity_source'] ?? null) === $this->integrity->source($target)
            && $this->downloads->isReady($verification), 409, 'Verify the destination content again before retiring the source.');
    }

    public function retire(User $user, int $id, int $verificationId, bool $permanent = false, bool $acceptObservedRetirement = false): void
    {
        $purge = DB::transaction(function () use ($user, $id, $verificationId, $permanent, $acceptObservedRetirement): ?FileOperation {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            $operation = $this->copies($owner)->lockForUpdate()->findOrFail($id);
            $this->assertTreeAdmitted($owner, $operation);
            $proof = $operation->metadata['storage_copy'];
            $observed = ($proof['origin'] ?? 'original') === 'observed';
            abort_if($observed && (! $permanent || ! $acceptObservedRetirement), 422, 'Observed-only retirement requires explicit independent content verification consent.');
            if (isset($proof['source_trashed_at']) || isset($proof['relocated_at'])) {
                return $permanent ? $this->reserveArchivedRetirement($owner, $operation, $verificationId) : null;
            }
            File::query()->where('user_id', $owner->id)->whereIn('id', [$operation->file_id, $operation->metadata['source_file_id']])->orderBy('id')->lockForUpdate()->get();
            [$source, $target] = $this->verifiedPair($operation, $verificationId);
            if ($observed) {
                $this->assertPairDependencies($owner, $source, $target, true);
                app(DeleteFile::class)->handle($source);
            } else {
                $snapshot = $this->duplicates->preview($owner, $target);
                $this->duplicates->cleanup($owner, $target, new CleanupDuplicatesData($target->id, [$source->id], $snapshot['fingerprint']));
            }
            $metadata = $operation->metadata;
            $metadata['storage_copy']['source_trashed_at'] = now()->toIso8601String();
            $purge = $permanent ? $this->reservePurge($operation, $source, $target, $verificationId) : null;
            if ($purge !== null) {
                $metadata['storage_copy']['purge_operation_id'] = $purge->id;
            }
            $operation->update(['metadata' => $metadata]);

            return $purge;
        });
        if ($purge !== null) {
            TelegramOperationJob::dispatch($purge->id);
        }
    }

    private function reservePurge(FileOperation $operation, File $source, File $target, int $verificationId): FileOperation
    {
        $observed = ($operation->metadata['storage_copy']['origin'] ?? 'original') === 'observed';
        if ($observed) {
            $this->capacity->handle($source->user, temporaryBytes: $source->size);
        }
        $purge = app(DeleteFile::class)->handle($source, permanent: true, dispatch: false, verifiedRetirement: true);
        abort_unless($purge !== null, 409);
        $purge->update(['metadata' => array_merge($purge->metadata ?? [], ['storage_retirement' => [
            'copy_id' => $operation->id, 'target_id' => $target->id, 'target_connection_id' => $target->telegram_connection_id,
            'target_identity' => $this->integrity->source($target), 'source_identity' => $this->integrity->source($source),
            'verification_id' => $verificationId, 'guarded_v2' => true,
            'observed_digest' => $observed ? $target->checksum : null,
        ]])]);

        if ($observed) {
            $purge->update(['reserved_temp_bytes' => $source->size]);
        }

        return $purge;
    }

    private function reserveArchivedRetirement(User $owner, FileOperation $operation, int $verificationId): ?FileOperation
    {
        $proof = $operation->metadata['storage_copy'];
        $observed = ($proof['origin'] ?? 'original') === 'observed';
        if (isset($proof['purge_operation_id'])) {
            $previous = FileOperation::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($proof['purge_operation_id']);
            if ($previous->status === FileOperationStatus::Completed || ! in_array($previous->status, [FileOperationStatus::Failed, FileOperationStatus::Cancelled], true)) {
                return null;
            }
            abort_unless(($previous->metadata['storage_retirement']['guarded_v2'] ?? false)
                && ! isset($previous->metadata['storage_retirement']['remote_delete_started_at']), 409, 'Review the prior remote deletion outcome before retrying.');
        }
        $archived = isset($proof['relocated_at']);
        $sourceId = $archived ? ($proof['archived_file_id'] ?? null) : $operation->metadata['source_file_id'];
        $expected = $archived ? ($proof['archived_identity'] ?? null) : $proof['source_identity'];
        abort_unless($sourceId !== null && $sourceId !== $operation->file_id, 409, 'Archived source proof unavailable.');
        $files = File::withTrashed()->where('user_id', $owner->id)->whereIn('id', [$sourceId, $operation->file_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $files->get($sourceId);
        if ($archived && $expected === null && $source !== null) {
            $original = clone $source;
            $original->id = $operation->metadata['source_file_id'];
            abort_unless(($source->metadata['storage_archive_of'] ?? null) === $original->id
                && hash_equals($proof['source_identity'], $this->integrity->source($original)), 409, 'Archived source proof unavailable.');
            $expected = $this->integrity->source($source);
        }
        $target = $this->completedTarget($operation);
        abort_unless($source !== null && $source->trashed() && in_array($source->status, [FileStatus::Uploaded, FileStatus::Deleting], true)
            && is_string($expected) && hash_equals($expected, $this->integrity->source($source))
            && $source->telegram_chat_id !== $target->telegram_chat_id
            && $source->size === $target->size && ($observed ? ! $this->hasOriginalChecksum($source) : $source->checksum === $target->checksum)
            && (! $archived || ($proof['retained_identity'] ?? null) === $this->integrity->source($target)), 409, 'Archived source or retained destination changed.');
        $this->requireReadback($operation, $target, $verificationId);
        $this->assertPairDependencies($owner, $source, $target, $observed);
        $purge = $this->reservePurge($operation, $source, $target, $verificationId);
        $metadata = $operation->metadata;
        $metadata['storage_copy']['purge_operation_id'] = $purge->id;
        $operation->update(['metadata' => $metadata]);

        return $purge;
    }

    private function assertPairDependencies(User $owner, File $source, File $target, bool $observed, ?int $retirementId = null): void
    {
        $snapshot = $this->duplicates->retirementPreview($owner, $target, $source, $observed, $retirementId);
        $rows = collect($snapshot['files'])->keyBy('id');
        abort_unless(($rows[$source->id]['can_trash'] ?? false) && ($rows[$target->id]['can_keep'] ?? false), 422, 'Archived source has protected dependencies.');
    }

    public function reviewRetirement(User $user, int $id, int $verificationId, bool $retryInconclusive = false): void
    {
        $purgeId = DB::transaction(function () use ($user, $id, $verificationId, $retryInconclusive): ?int {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $copy = $this->copies($owner)->lockForUpdate()->findOrFail($id);
            $purge = FileOperation::query()->where('user_id', $owner->id)
                ->lockForUpdate()->findOrFail($copy->metadata['storage_copy']['purge_operation_id'] ?? 0);
            if ($purge->status === FileOperationStatus::Completed) {
                return null;
            }
            $proof = $purge->metadata['storage_retirement'] ?? [];
            abort_unless($purge->operation === FileOperationType::Delete && ($proof['copy_id'] ?? null) === $copy->id
                && isset($proof['remote_delete_started_at']), 409);
            if (in_array($purge->status, [FileOperationStatus::Pending, FileOperationStatus::Processing, FileOperationStatus::Retrying], true) && ($proof['review_requested'] ?? false)) {
                return null;
            }
            abort_unless($purge->status === FileOperationStatus::NeedsReview && ! $purge->lease_expires_at?->isFuture(), 409);
            $target = $this->completedTarget($copy);
            $this->requireReadback($copy, $target, $verificationId);
            abort_unless($target->id === $proof['target_id'] && $this->integrity->source($target) === $proof['target_identity'], 409);
            $proof['verification_id'] = $verificationId;
            $proof['review_requested'] = true;
            $proof['review_attempts'] = 0;
            $proof['review_limit'] = $retryInconclusive ? 3 : 1;
            $purge->forceFill(['status' => FileOperationStatus::Pending, 'available_at' => null, 'lease_token' => null, 'lease_expires_at' => null,
                'error' => null, 'metadata' => [...$purge->metadata, 'storage_retirement' => $proof]])->save();

            return $purge->id;
        });
        if ($purgeId !== null) {
            TelegramOperationJob::dispatch($purgeId);
        }
    }

    public function assertRetirementDependencies(FileOperation $purge, File $source): void
    {
        DB::transaction(function () use ($purge, $source): void {
            $owner = User::query()->lockForUpdate()->findOrFail($purge->user_id);
            $source = File::withTrashed()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($source->id);
            $this->assertRetirement($purge, $source);
            $copy = $this->copies($owner)->findOrFail($purge->metadata['storage_retirement']['copy_id']);
            $target = $this->completedTarget($copy);
            $this->assertPairDependencies($owner, $source, $target, isset($purge->metadata['storage_retirement']['observed_digest']), $purge->id);
        });
    }

    /** Before remote deletion, require the exact verified destination and no remote source aliases. */
    public function assertRetirement(FileOperation $purge, File $source): void
    {
        $proof = $purge->metadata['storage_retirement'];
        $copy = $this->copies($purge->user)->find($proof['copy_id']);
        if ($copy === null || ($copy->metadata['storage_copy']['purge_operation_id'] ?? null) !== $purge->id
            || $source->user_id !== $purge->user_id || ! $this->validConnection($source->connection, $source->user_id)
            || $source->telegram_chat_id !== $source->connection->chat_id || $source->telegram_account_id !== $source->connection->telegram_account_id || ! $source->trashed() || $source->status !== FileStatus::Deleting
            || $this->integrity->source($source) !== $proof['source_identity']) {
            throw new \RuntimeException('Storage retirement source proof changed.');
        }
        try {
            $target = $this->completedTarget($copy);
            if ($target->id !== $proof['target_id'] || $this->integrity->source($target) !== $proof['target_identity']) {
                throw new \RuntimeException('Storage retirement destination proof changed.');
            }
            if (isset($proof['observed_digest']) && (($copy->metadata['storage_copy']['origin'] ?? null) !== 'observed'
                || $proof['observed_digest'] !== $target->checksum || $this->hasOriginalChecksum($source))) {
                throw new \RuntimeException('Observed retirement proof changed.');
            }
            $this->requireReadback($copy, $target, $proof['verification_id']);
        } catch (\Throwable) {
            throw new \RuntimeException('Storage retirement requires a fresh verified destination.');
        }
        if (File::withTrashed()->where('telegram_chat_id', $source->telegram_chat_id)->where('telegram_message_id', $source->telegram_message_id)->where('id', '!=', $source->id)->exists()
            || DB::table('media_tracks')->join('media_sources', 'media_sources.id', '=', 'media_tracks.media_source_id')->where('media_sources.chat_id', $source->telegram_chat_id)->where('media_tracks.telegram_message_id', $source->telegram_message_id)->exists()) {
            throw new \RuntimeException('Storage retirement source has remote aliases.');
        }
    }
}
