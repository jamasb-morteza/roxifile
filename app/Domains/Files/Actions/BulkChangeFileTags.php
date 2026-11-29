<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\BulkChangeFileTagsData;
use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\Tag;
use App\Domains\Files\Models\TagAlias;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkChangeFileTags
{
    public function __construct(private readonly QueueTelegramMetadata $queueMetadata) {}

    public function handle(User $user, BulkChangeFileTagsData $data): int
    {
        return DB::transaction(function () use ($user, $data): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $files = File::query()->with(['connection', 'tags'])
                ->where('user_id', $user->id)->whereIn('id', $data->fileIds)
                ->orderBy('id')->lockForUpdate()->get();

            if ($files->count() !== count(array_unique($data->fileIds))) {
                throw ValidationException::withMessages(['file_ids' => __('One or more selected files are unavailable.')]);
            }

            foreach ($files as $file) {
                $file->rejectPlaintextMetadata();
            }

            $removeIds = $this->resolveIds($user, $data->tags, 'tags');
            $replacementIds = $this->resolveIds($user, $data->replacementTags, 'replacement_tags');
            if (array_intersect($removeIds, $replacementIds) !== []) {
                throw ValidationException::withMessages(['replacement_tags' => __('Source and replacement tags must be different.')]);
            }

            $updated = 0;
            foreach ($files as $file) {
                $currentIds = $file->tags->modelKeys();
                $matched = array_intersect($currentIds, $removeIds);

                if ($matched === []) {
                    continue;
                }

                $file->tags()->detach($matched);
                if ($replacementIds !== []) {
                    $file->tags()->syncWithoutDetaching($replacementIds);
                }

                $this->queueMetadata->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
                $updated++;
            }

            return $updated;
        });
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function resolveIds(User $user, array $names, string $field): array
    {
        if ($names === []) {
            return [];
        }

        $canonical = Tag::query()->where('user_id', $user->id)->whereIn('name', $names)->pluck('id', 'name');
        $aliases = TagAlias::query()->where('user_id', $user->id)->whereIn('name', $names)
            ->whereHas('tag', fn ($query) => $query->where('user_id', $user->id))
            ->pluck('tag_id', 'name');

        $ids = [];
        foreach ($names as $name) {
            $id = $canonical->get($name) ?? $aliases->get($name);
            if ($id === null) {
                throw ValidationException::withMessages([$field => __('One or more selected tags are unavailable.')]);
            }

            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }
}
