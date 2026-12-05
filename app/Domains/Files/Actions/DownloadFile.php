<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DownloadFile
{
    public function __construct(private readonly EnsureStorageCapacity $capacity, private readonly PreparedDownloadIntegrity $integrity) {}

    public function handle(File $file, bool $deferDispatch = false, ?array $observation = null): FileOperation
    {
        $operation = DB::transaction(function () use ($file, $observation): FileOperation {
            User::query()->whereKey($file->user_id)->lockForUpdate()->firstOrFail();
            $file = File::query()->lockForUpdate()->findOrFail($file->id);
            if ($file->status !== FileStatus::Uploaded) {
                throw new \InvalidArgumentException('Only a stored file can be downloaded.');
            }

            $existing = FileOperation::query()->where('file_id', $file->id)
                ->where('operation', FileOperationType::Download)
                ->when($observation === null, fn ($query) => $query->whereNull('metadata->legacy_migration'),
                    fn ($query) => $query->where('metadata->legacy_migration->batch', $observation['batch'])->where('metadata->legacy_migration->index', $observation['index']))
                ->latest('id')->lockForUpdate()->first();
            if ($existing !== null && $observation !== null) {
                abort_unless(($existing->metadata['legacy_migration']['source'] ?? null) === $observation['source'], 409);
                $priorDigest = $existing->metadata['observed_ciphertext']['sha256'] ?? $existing->metadata['legacy_migration']['expected_digest'] ?? null;
                if ($priorDigest !== null) {
                    abort_unless($observation['expected_digest'] === null || hash_equals($observation['expected_digest'], $priorDigest), 409);
                    $observation['expected_digest'] = $priorDigest;
                }
            }
            if ($existing !== null && in_array($existing->status, [FileOperationStatus::Pending, FileOperationStatus::Downloading, FileOperationStatus::Retrying], true)) {
                return $existing;
            }
            if ($existing !== null && ($proof = $this->verifyCache($existing, observation: $observation)) !== null) {
                $existing->update(['metadata' => [...$existing->metadata, ...$proof]]);

                return $existing;
            }
            // Release a stale cache reservation before admitting its replacement.
            if ($existing?->status === FileOperationStatus::Completed) {
                $path = $existing->metadata['downloaded_path'] ?? null;
                if (is_string($path) && preg_match('~^telegram-download/[A-Za-z0-9_-]+$~D', $path)) {
                    if (! Storage::disk('local')->delete($path)) {
                        throw new \RuntimeException('Stale download cache could not be removed.');
                    }
                }
                $existing->update(['reserved_temp_bytes' => 0, 'metadata' => [
                    ...$existing->metadata, 'downloaded_path' => null, 'integrity_cache' => null,
                ]]);
            }

            $this->capacity->handle($file->user, temporaryBytes: $file->size);

            return $file->user->fileOperations()->create([
                'file_id' => $file->id,
                'telegram_account_id' => $file->telegram_account_id,
                'telegram_connection_id' => $file->telegram_connection_id,
                'operation' => FileOperationType::Download,
                'status' => FileOperationStatus::Pending,
                'reserved_temp_bytes' => $file->size,
                'metadata' => ['file_name' => $file->name, ...($observation === null ? [] : ['legacy_migration' => $observation])],
            ]);
        });

        if ($operation->wasRecentlyCreated) {
            if ($deferDispatch) {
                DB::afterCommit(fn () => TelegramOperationJob::dispatch($operation->id));
            } else {
                TelegramOperationJob::dispatch($operation->id);
            }
        }

        return $operation->refresh();
    }

    public function prepared(File $file, ?int $operationId, bool $verifyContent = false): ?FileOperation
    {
        return DB::transaction(function () use ($file, $operationId, $verifyContent): ?FileOperation {
            $operation = FileOperation::query()->where('user_id', $file->user_id)->where('file_id', $file->id)
                ->where('operation', FileOperationType::Download)->whereNull('metadata->legacy_migration')
                ->when($operationId !== null, fn ($query) => $query->whereKey($operationId))
                ->latest('id')->lockForUpdate()->first();
            if ($operation !== null) {
                if (($proof = $this->verifyCache($operation, $verifyContent)) !== null) {
                    $operation->update(['metadata' => [
                        ...$operation->metadata, ...$proof,
                        'expires_at' => now()->addMinutes(15)->toIso8601String(),
                    ]]);
                } elseif (isset($operation->metadata['integrity_cache'])) {
                    // A forced content check must not fall through to a stale
                    // fingerprint when the caller checks readiness again.
                    $operation->update(['metadata' => [...$operation->metadata, 'integrity_cache' => null]]);
                }
            }

            return $operation;
        });
    }

    public function preparedObservation(File $file, int $operationId, array $context): ?FileOperation
    {
        $operation = FileOperation::query()->where('user_id', $file->user_id)->where('file_id', $file->id)
            ->where('operation', FileOperationType::Download)->lockForUpdate()->find($operationId);
        if ($operation === null || $this->verifyCache($operation, observation: $context) === null) {
            return null;
        }

        return $operation;
    }

    public function isReady(FileOperation $operation): bool
    {
        return $this->verifyCache($operation) !== null;
    }

    /** @return array<string, mixed>|null */
    private function verifyCache(FileOperation $operation, bool $verifyContent = false, ?array $observation = null): ?array
    {
        $context = $operation->metadata['legacy_migration'] ?? null;
        if (($context === null) !== ($observation === null)) {
            return null;
        }
        if ($context !== null && ($context['batch'] !== $observation['batch'] || $context['index'] !== $observation['index'] || $context['source'] !== $observation['source'])) {
            return null;
        }
        $path = $operation->metadata['downloaded_path'] ?? null;
        $expires = $operation->metadata['expires_at'] ?? null;

        if ($operation->status !== FileOperationStatus::Completed || ! is_string($path)
            || ! preg_match('~^telegram-download/[A-Za-z0-9_-]+$~D', $path)
            || ! is_string($expires) || ! now()->lt($expires) || $operation->file === null) {
            return null;
        }
        $file = $operation->file;
        $absolute = Storage::disk('local')->path($path);
        $fingerprint = $this->integrity->fingerprint($file, $absolute);
        if ($fingerprint === null) {
            return null;
        }
        if ($observation !== null) {
            $receipt = $operation->metadata['observed_ciphertext'] ?? null;
            if (($receipt['source'] ?? null) !== $observation['source'] || $fingerprint['source'] !== $observation['source']
                || ! is_string($receipt['sha256'] ?? null)
                || ($observation['expected_digest'] !== null && $receipt['sha256'] !== $observation['expected_digest'])) {
                return null;
            }
            try {
                $actual = $this->integrity->observeEncrypted($file, $absolute, $receipt['sha256']);
            } catch (\RuntimeException) {
                return null;
            } catch (ValidationException) {
                return null;
            }

            return $actual == $receipt && $this->integrity->fingerprint($file, $absolute) === $fingerprint ? ['integrity_source' => $actual['source']] : null;
        }
        $stable = max($fingerprint['mtime'], $fingerprint['ctime']) < time();
        // Fingerprints only accelerate status checks, not delivery. JSONB
        // does not preserve key order, so compare values rather than order.
        if (! $verifyContent && $stable
            && ($operation->metadata['integrity_cache'] ?? null) == $fingerprint
            && ($operation->metadata['integrity_source'] ?? null) === $fingerprint['source']) {
            return ['integrity_cache' => $fingerprint];
        }

        // Old caches with no checksum or remote observation are not a trust root.
        $baseline = $this->integrity->manifest($file);
        if ($file->checksum === null && $baseline === null) {
            return null;
        }
        try {
            $manifest = $this->integrity->assertValid($file, $absolute, $baseline);
        } catch (\RuntimeException) {
            return null;
        }
        if ($this->integrity->fingerprint($file, $absolute) !== $fingerprint) {
            return null;
        }

        return ['integrity_cache' => $stable ? $fingerprint : null, 'integrity_source' => $manifest['source'],
            ...($baseline === null ? ['integrity_manifest' => $manifest] : [])];
    }
}
