<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Tag;
use Illuminate\Validation\ValidationException;

class ValidateTagParent
{
    /**
     * Call while holding the owning user's row lock.
     */
    public function handle(int $userId, ?int $parentId, ?int $tagId = null): void
    {
        $visited = [];
        while ($parentId !== null) {
            if ($parentId === $tagId || isset($visited[$parentId])) {
                throw ValidationException::withMessages(['parent_id' => __('A tag cannot be its own ancestor.')]);
            }

            $visited[$parentId] = true;
            $parent = Tag::query()->where('user_id', $userId)->find($parentId);
            if ($parent === null) {
                throw ValidationException::withMessages(['parent_id' => __('The selected parent tag is unavailable.')]);
            }

            $parentId = $parent->parent_id;
        }
    }
}
