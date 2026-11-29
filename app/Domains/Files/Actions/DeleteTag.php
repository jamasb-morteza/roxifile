<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Actions\ManageMediaTags;
use Illuminate\Support\Facades\DB;

class DeleteTag
{
    public function handle(Tag $tag): void
    {
        DB::transaction(function () use ($tag): void {
            User::query()->whereKey($tag->user_id)->lockForUpdate()->firstOrFail();
            $tag = Tag::query()->lockForUpdate()->findOrFail($tag->id);
            Tag::query()->where('user_id', $tag->user_id)->where('parent_id', $tag->id)->update(['parent_id' => $tag->parent_id]);
            $tag->update(['parent_id' => null]);
            $files = $tag->files()->get();
            $tag->files()->detach();
            $tag->directories()->detach();
            app(ManageMediaTags::class)->preserveSmartTagRules($tag);
            $tag->aliases()->delete();
            app(ManageMediaTags::class)->transferTag($tag->id);
            $tag->delete();
            foreach ($files as $file) {
                app(QueueTelegramMetadata::class)->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
            }
        });
    }
}
