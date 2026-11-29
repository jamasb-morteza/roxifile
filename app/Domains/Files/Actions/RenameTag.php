<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Actions\ManageMediaTags;
use Illuminate\Support\Facades\DB;

class RenameTag
{
    public function __construct(private readonly ValidateTagParent $validateTagParent, private readonly ManageTagAliases $manageTagAliases) {}

    /** @param array{color?: ?string, icon?: ?string, description?: ?string, category?: ?string, parent_id?: ?int, aliases?: list<string>} $metadata */
    public function handle(Tag $tag, string $newName, array $metadata = []): Tag
    {
        $newName = trim($newName);

        if ($newName === '' || mb_strlen($newName) > 32) {
            throw new \InvalidArgumentException('Tag names must be 1-32 characters.');
        }

        return DB::transaction(function () use ($tag, $newName, $metadata): Tag {
            User::query()->whereKey($tag->user_id)->lockForUpdate()->firstOrFail();
            $tag = Tag::query()->lockForUpdate()->findOrFail($tag->id);
            $aliases = $metadata['aliases'] ?? null;
            unset($metadata['aliases']);
            $this->manageTagAliases->guardRename($tag, $newName);
            if (array_key_exists('parent_id', $metadata)) {
                $this->validateTagParent->handle($tag->user_id, $metadata['parent_id'], $tag->id);
            }
            if ($tag->name === $newName) {
                $tag->update($metadata);

                if ($aliases !== null) {
                    app(ManageMediaTags::class)->preserveSmartTagRules($tag);
                    $this->manageTagAliases->replace($tag, $aliases);
                }

                return $tag->refresh()->load('aliases');
            }

            $files = $tag->files()->get();
            $existing = Tag::withTrashed()
                ->where('user_id', $tag->user_id)
                ->where('name', $newName)
                ->whereKeyNot($tag->id)
                ->first();

            if ($existing !== null) {
                // Keep the target hierarchy; merging into a descendant would create a cycle.
                $this->validateTagParent->handle($tag->user_id, $existing->parent_id, $tag->id);
                $fileIds = $tag->files()->pluck('files.id');

                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->files()->syncWithoutDetaching($fileIds);
                $tag->files()->detach();
                $directoryIds = $tag->directories()->withTrashed()->where('directories.user_id', $tag->user_id)->pluck('directories.id');
                $existing->directories()->syncWithoutDetaching($directoryIds);
                $tag->directories()->detach();
                app(ManageMediaTags::class)->transferTag($tag->id, $existing->id);
                $this->manageTagAliases->merge($tag, $existing);
                app(ManageSavedFileSearches::class)->mergeTag($tag->user_id, $tag->id, $existing->id);
                Tag::query()->where('user_id', $tag->user_id)->where('parent_id', $tag->id)->update(['parent_id' => $existing->id]);
                $tag->update(['parent_id' => null]);
                $tag->delete();

                foreach ($files as $file) {
                    app(QueueTelegramMetadata::class)->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
                }

                return $existing->refresh()->load('aliases');
            }

            app(ManageMediaTags::class)->preserveSmartTagRules($tag);
            $tag->update(['name' => $newName, ...$metadata]);
            if ($aliases !== null) {
                $this->manageTagAliases->replace($tag, array_values(array_filter($aliases, fn (string $alias): bool => $alias !== $newName)));
            }
            foreach ($files as $file) {
                app(QueueTelegramMetadata::class)->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
            }

            return $tag->refresh()->load('aliases');
        });
    }
}
