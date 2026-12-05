<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use Illuminate\Database\Eloquent\Builder;

class GuardStorageRetirement
{
    private function pending(int $userId): Builder
    {
        return FileOperation::query()->where('user_id', $userId)->where('operation', FileOperationType::Delete)
            ->where('status', '!=', 'completed')->whereNotNull('metadata->storage_retirement->target_id')
            ->where(fn ($query) => $query->whereNotIn('status', ['cancelled', 'failed'])->orWhereNotNull('metadata->storage_retirement->remote_delete_started_at'));
    }

    /** Must be called under the existing owner mutation lock. */
    public function file(File $file): void
    {
        if ($this->pending($file->user_id)->where('metadata->storage_retirement->target_id', $file->id)->exists()) {
            throw new \InvalidArgumentException('Wait for the verified storage migration retirement to finish.');
        }
    }

    public function directories(int $userId, array $directoryIds): void
    {
        $targets = $this->pending($userId)->get(['metadata'])->map(fn ($op) => $op->metadata['storage_retirement']['target_id'])->all();
        if (File::withTrashed()->where('user_id', $userId)->whereIn('id', $targets)->whereIn('directory_id', $directoryIds)->exists()) {
            throw new \InvalidArgumentException('Wait for the verified storage migration retirement to finish.');
        }
    }

    /** A generic directory purge must not start a guarded source deletion
     * or leave its parent permanently marked purging on rejection.
     */
    public function directoryPurge(int $userId, array $directoryIds): void
    {
        $this->directories($userId, $directoryIds);
        $files = File::withTrashed()->where('user_id', $userId)->whereIn('directory_id', $directoryIds)->select('id');
        if (FileOperation::query()->where('user_id', $userId)->where('operation', FileOperationType::Delete)
            ->whereIn('file_id', $files)->whereNotNull('metadata->storage_retirement->copy_id')->exists()) {
            throw new \InvalidArgumentException('Use Storage migration to reverify the destination before retiring files in this folder.');
        }
    }

    public function connection(int $userId, int $connectionId): void
    {
        if ($this->pending($userId)->where(fn ($query) => $query->where('metadata->storage_retirement->target_connection_id', $connectionId)
            ->orWhere('telegram_connection_id', $connectionId))->exists()) {
            throw new \InvalidArgumentException('Wait for the verified storage migration retirement to finish.');
        }
    }
}
