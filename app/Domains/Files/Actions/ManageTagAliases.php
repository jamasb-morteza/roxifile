<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Tag;
use App\Domains\Files\Models\TagAlias;
use Illuminate\Validation\ValidationException;

/** All mutations run under the owning user's row lock. */
class ManageTagAliases
{
    public function resolve(int $userId, string $name): ?Tag
    {
        return TagAlias::query()->where('user_id', $userId)->where('name', $name)
            ->whereHas('tag', fn ($query) => $query->where('user_id', $userId))
            ->with('tag')->first()?->tag;
    }

    /** @param list<string> $names */
    public function replace(Tag $tag, array $names): void
    {
        $names = array_values(array_unique(array_map(trim(...), $names)));

        if (in_array($tag->name, $names, true)
            || Tag::withTrashed()->where('user_id', $tag->user_id)->whereIn('name', $names)->exists()
            || TagAlias::query()->where('user_id', $tag->user_id)->where('tag_id', '!=', $tag->id)->whereIn('name', $names)->exists()) {
            throw ValidationException::withMessages(['aliases' => __('An alias cannot duplicate another tag name or alias.')]);
        }

        $tag->aliases()->delete();
        if ($names !== []) {
            $tag->aliases()->createMany(array_map(fn (string $name): array => ['user_id' => $tag->user_id, 'name' => $name], $names));
        }
    }

    public function guardRename(Tag $tag, string $name): void
    {
        $owner = $this->resolve($tag->user_id, $name);
        if ($owner !== null && $owner->id !== $tag->id) {
            throw ValidationException::withMessages(['name' => __('This name is already an alias of another tag.')]);
        }

        $tag->aliases()->where('name', $name)->delete();
    }

    public function merge(Tag $source, Tag $target): void
    {
        if ($source->aliases()->count() + $target->aliases()->count() > 20) {
            throw ValidationException::withMessages(['aliases' => __('A merged tag cannot have more than 20 aliases.')]);
        }

        $source->aliases()->update(['tag_id' => $target->id]);
    }
}
