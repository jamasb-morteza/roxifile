<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class CreateTag
{
    public function __construct(private readonly ValidateTagParent $validateTagParent, private readonly ManageTagAliases $manageTagAliases) {}

    /** @param array{color?: ?string, icon?: ?string, description?: ?string, category?: ?string, parent_id?: ?int, aliases?: list<string>} $metadata */
    public function handle(User $user, string $name, array $metadata = []): Tag
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException('Tag names cannot be empty.');
        }

        if (mb_strlen($name) > 32) {
            throw new \InvalidArgumentException('Tag names are limited to 32 characters.');
        }

        return DB::transaction(function () use ($user, $name, $metadata): Tag {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $tag = $user->tags()->withTrashed()->where('name', $name)->first();
            $alias = $this->manageTagAliases->resolve($user->id, $name);
            if ($alias !== null) {
                return $alias->load('aliases');
            }

            $aliases = $metadata['aliases'] ?? null;
            unset($metadata['aliases']);
            $isNew = $tag === null || $tag->trashed();
            if (array_key_exists('parent_id', $metadata)) {
                $this->validateTagParent->handle($user->id, $metadata['parent_id'], $tag?->id);
            }

            $tag ??= $user->tags()->create(['name' => $name, ...$metadata]);

            if ($tag->trashed()) {
                $tag->fill($metadata);
                $tag->restore();
            }

            if ($isNew && $aliases !== null) {
                $this->manageTagAliases->replace($tag, $aliases);
            }

            return $tag->refresh()->load('aliases');
        });
    }
}
