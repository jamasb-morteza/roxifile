<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Services\DirectoryPathService;
use App\Domains\Identity\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class MoveDirectory
{
    public function __construct(
        private readonly DirectoryPathService $paths,
    ) {}

    public function handle(Directory $directory, ?int $newParentId): Directory
    {
        return DB::transaction(function () use ($directory, $newParentId): Directory {
            User::query()->whereKey($directory->user_id)->lockForUpdate()->firstOrFail();
            $directory = Directory::query()->lockForUpdate()->findOrFail($directory->id);

            if ($newParentId !== null) {
                if ((int) $newParentId === (int) $directory->id) {
                    throw new \InvalidArgumentException('A directory cannot be moved into itself.');
                }

                $newParent = Directory::query()->where('user_id', $directory->user_id)->findOrFail($newParentId);

                // Prevent moving a directory into its own subtree.
                $ancestor = $newParent;

                while ($ancestor !== null) {
                    if ((int) $ancestor->id === (int) $directory->id) {
                        throw new \InvalidArgumentException('A directory cannot be moved into its own subtree.');
                    }

                    $ancestor = $ancestor->parent_id !== null
                        ? Directory::find($ancestor->parent_id)
                        : null;
                }
            } else {
                $newParent = null;
            }

            try {
                if ($directory->parent_id !== $newParent?->id) {
                    DB::table('encrypted_collection_entries')->whereNull('source_playlist_id')->whereNull('revoked_at')
                        ->whereIn('file_id', File::query()->where('user_id', $directory->user_id)
                            ->whereIn('directory_id', Directory::query()->where('user_id', $directory->user_id)
                                ->where(fn ($q) => $q->whereKey($directory->id)->orWhereRaw('SUBSTR(path, 1, ?) = ?', [mb_strlen($directory->path) + 1, $directory->path.'/']))->select('id'))
                            ->select('id'))->update(['revoked_at' => now()]);
                }
                $this->paths->move($directory, $newParent);
            } catch (UniqueConstraintViolationException) {
                throw new \InvalidArgumentException('A directory with that name already exists in the target location.');
            }

            return $directory->refresh();
        });
    }
}
