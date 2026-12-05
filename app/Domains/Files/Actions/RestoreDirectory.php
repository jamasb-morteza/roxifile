<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class RestoreDirectory
{
    public function handle(Directory $directory): Directory
    {
        try {
            return DB::transaction(function () use ($directory): Directory {
                User::query()->whereKey($directory->user_id)->lockForUpdate()->firstOrFail();
                $directory = Directory::withTrashed()->where('user_id', $directory->user_id)->lockForUpdate()->findOrFail($directory->id);
                if ($directory->purging) {
                    throw new \InvalidArgumentException('A folder being permanently deleted cannot be restored.');
                }
                $ancestor = $directory->parent_id;
                $seen = [$directory->id => true];
                while ($ancestor !== null) {
                    if (isset($seen[$ancestor]) || count($seen) >= 256) {
                        throw new \InvalidArgumentException('Invalid parent folder hierarchy.');
                    }
                    $seen[$ancestor] = true;
                    $parent = Directory::query()->where('user_id', $directory->user_id)->where('purging', false)->find($ancestor);
                    if ($parent === null) {
                        throw new \InvalidArgumentException('Restore the parent folder first.');
                    }
                    $ancestor = $parent->parent_id;
                }
                $batch = $directory->deletion_batch;
                if ($batch !== null && (Directory::onlyTrashed()->where('user_id', $directory->user_id)->where('deletion_batch', $batch)->where('purging', true)->exists()
                    || File::onlyTrashed()->where('user_id', $directory->user_id)->where('deletion_batch', $batch)->where('status', FileStatus::Deleting)->exists())) {
                    throw new \InvalidArgumentException('Wait for permanent deletion in this folder to finish.');
                }
                $directory->restore();

                if ($batch !== null) {
                    Directory::onlyTrashed()->where('user_id', $directory->user_id)
                        ->where('deletion_batch', $batch)->update(['deleted_at' => null, 'deletion_batch' => null]);
                    File::onlyTrashed()->where('user_id', $directory->user_id)
                        ->where('deletion_batch', $batch)->update(['deleted_at' => null, 'deletion_batch' => null]);
                }

                $directory->forceFill(['deletion_batch' => null])->save();

                return $directory->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new \InvalidArgumentException('A folder with that name already exists. Rename it before restoring this folder.');
        }
    }
}
