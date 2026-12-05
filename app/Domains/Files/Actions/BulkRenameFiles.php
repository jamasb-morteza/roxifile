<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\BulkRenameFilesData;
use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkRenameFiles
{
    public function __construct(private readonly QueueTelegramMetadata $queueMetadata) {}

    public function handle(User $user, BulkRenameFilesData $data): int
    {
        return DB::transaction(function () use ($user, $data): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entries = collect($data->entries)->keyBy('id');
            $files = File::query()->with('connection')->where('user_id', $user->id)
                ->whereIn('id', $entries->keys())->orderBy('id')->lockForUpdate()->get();
            if ($files->count() !== count($data->entries)) {
                throw ValidationException::withMessages(['entries' => __('One or more selected files are unavailable.')]);
            }
            $renamed = 0;
            foreach ($files as $file) {
                $file->rejectPlaintextMetadata();
                $entry = $entries->get($file->id);
                if ($file->name !== $entry['expected_name']) {
                    throw ValidationException::withMessages(['entries' => __('A selected file changed. Refresh and try again.')]);
                }
                $name = trim($entry['name']);
                if ($name === '' || in_array($name, ['.', '..'], true) || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                    throw ValidationException::withMessages(['entries' => __('File names cannot be empty or contain slashes or control characters.')]);
                }
                if ($file->name === $name) {
                    continue;
                }
                $file->update(['name' => $name]);
                $this->queueMetadata->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
                $renamed++;
            }

            return $renamed;
        });
    }
}
