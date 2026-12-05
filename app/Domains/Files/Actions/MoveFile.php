<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class MoveFile
{
    public function handle(File $file, ?int $newDirectoryId): File
    {
        DB::transaction(function () use ($file, $newDirectoryId): void {
            User::query()->whereKey($file->user_id)->lockForUpdate()->firstOrFail();
            $directory = $this->destination($file->user_id, $newDirectoryId);
            $current = File::query()->where('user_id', $file->user_id)->lockForUpdate()->findOrFail($file->id);
            $this->moveLocked($current, $directory?->id);
        });

        return $file->refresh();
    }

    /**
     * @param  list<int>  $fileIds
     */
    public function bulk(User $user, array $fileIds, ?int $newDirectoryId): int
    {
        return DB::transaction(function () use ($user, $fileIds, $newDirectoryId): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $directory = $this->destination($user->id, $newDirectoryId);
            $files = File::query()->where('user_id', $user->id)->whereIn('id', $fileIds)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($files as $file) {
                $this->moveLocked($file, $directory?->id);
            }

            return $files->count();
        });
    }

    private function destination(int $ownerId, ?int $directoryId): ?Directory
    {
        return $directoryId === null ? null : Directory::query()
            ->where('user_id', $ownerId)->where('purging', false)->lockForUpdate()->findOrFail($directoryId);
    }

    private function moveLocked(File $file, ?int $directoryId): void
    {
        if ($file->directory_id === $directoryId) {
            return;
        }
        DB::table('encrypted_collection_entries')->where('file_id', $file->id)->whereNull('source_playlist_id')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $file->update(['directory_id' => $directoryId]);
        app(QueueTelegramMetadata::class)->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
    }
}
