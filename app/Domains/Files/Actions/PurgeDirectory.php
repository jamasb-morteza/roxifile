<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class PurgeDirectory
{
    public function __construct(
        private readonly DeleteDirectory $deleteDirectory,
        private readonly PurgeFile $purgeFile,
    ) {}

    public function handle(Directory $directory): bool
    {
        $ids = DB::transaction(function () use ($directory): array {
            User::query()->whereKey($directory->user_id)->lockForUpdate()->firstOrFail();
            $directory = Directory::withTrashed()->where('user_id', $directory->user_id)->lockForUpdate()->findOrFail($directory->id);
            if (! $directory->trashed()) {
                $this->deleteDirectory->handle($directory);
            }

            $ids = $this->deleteDirectory->subtreeIds($directory, includeTrashed: true);
            app(GuardStorageRetirement::class)->directoryPurge($directory->user_id, $ids);
            Directory::withTrashed()->where('user_id', $directory->user_id)->whereIn('id', $ids)->update(['purging' => true]);

            return $ids;
        });

        File::withTrashed()->where('user_id', $directory->user_id)->whereIn('directory_id', $ids)
            ->eachById(function (File $file): void {
                $this->purgeFile->handle($file);
            });

        $this->finishPending($directory->user_id);

        return ! Directory::withTrashed()->whereKey($directory->id)->exists();
    }

    public function finishPending(int $userId): void
    {
        Directory::withTrashed()->where('user_id', $userId)->where('purging', true)
            ->eachById(function (Directory $directory) use ($userId): void {
                $ids = $this->deleteDirectory->subtreeIds($directory, includeTrashed: true);

                if (! File::withTrashed()->where('user_id', $userId)->whereIn('directory_id', $ids)->exists()) {
                    Directory::withTrashed()->where('user_id', $userId)->whereIn('id', $ids)->forceDelete();
                }
            });
    }
}
