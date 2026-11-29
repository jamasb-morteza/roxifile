<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\SetDirectoryTagsData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SetDirectoryTags
{
    public function handle(User $user, Directory $directory, SetDirectoryTagsData $data): Directory
    {
        return DB::transaction(function () use ($user, $directory, $data): Directory {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $directory = Directory::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($directory->id);

            $ids = array_values(array_unique($data->tagIds));
            $available = Tag::query()->where('user_id', $user->id)->whereIn('id', $ids)->pluck('id');
            if ($available->count() !== count($ids)) {
                throw ValidationException::withMessages(['tag_ids' => __('One or more selected tags are unavailable.')]);
            }

            $directory->tags()->sync($ids);

            return $directory->load('tags.aliases');
        });
    }
}
