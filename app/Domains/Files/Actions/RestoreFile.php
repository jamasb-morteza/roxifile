<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Restore a soft-deleted file from Trash.
 */
class RestoreFile
{
    public function handle(File $file): File
    {
        return DB::transaction(function () use ($file): File {
            User::query()->whereKey($file->user_id)->lockForUpdate()->firstOrFail();
            $current = File::withTrashed()->where('user_id', $file->user_id)->lockForUpdate()->findOrFail($file->id);
            if ($current->status === FileStatus::Deleting) {
                throw new \InvalidArgumentException('A file being permanently deleted cannot be restored.');
            }

            $ancestor = $current->directory_id;
            $seen = [];
            while ($ancestor !== null) {
                if (isset($seen[$ancestor]) || count($seen) >= 256) {
                    throw new \InvalidArgumentException('Invalid parent folder hierarchy.');
                }
                $seen[$ancestor] = true;
                $directory = Directory::query()->where('user_id', $current->user_id)->where('purging', false)->find($ancestor);
                if ($directory === null) {
                    throw new \InvalidArgumentException('Restore the parent folder before restoring this file.');
                }
                $ancestor = $directory->parent_id;
            }
            $current->restore();

            return $current;
        });
    }
}
