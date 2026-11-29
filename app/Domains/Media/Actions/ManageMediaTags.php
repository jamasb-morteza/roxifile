<?php

namespace App\Domains\Media\Actions;

use App\Domains\Files\Actions\QueueTelegramMetadata;
use App\Domains\Files\Data\QueueTelegramMetadataData;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\Tag;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Data\SetMediaTagsData;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageMediaTags
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access, private readonly QueueTelegramMetadata $queueMetadata) {}

    /** @return list<array<string, mixed>> */
    public function set(User $user, string $kind, int $id, SetMediaTagsData $data): array
    {
        return DB::transaction(function () use ($user, $kind, $id, $data): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $file = null;
            if ($kind === 'file') {
                $file = File::query()->with('connection')->where('user_id', $user->id)->where('status', 'uploaded')
                    ->where(fn ($query) => $query->whereIn('file_type', ['audio', 'video'])->orWhereNotNull('encryption_header'))
                    ->lockForUpdate()->findOrFail($id);
                $file->rejectPlaintextMetadata();
                [$table, $key] = ['file_tags', 'file_id'];
            } elseif ($kind === 'playlist') {
                abort_if(DB::table('media_playlists')->where('user_id', $user->id)->where('id', $id)->lockForUpdate()->first() === null, 404);
                [$table, $key] = ['media_playlist_tags', 'media_playlist_id'];
            } else {
                $source = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
                    ->where('s.user_id', $user->id)->where('t.id', $id)->select('s.telegram_account_id', 's.chat_id')->first();
                abort_if($source === null, 404);
                $this->access->chat($user, (int) $source->telegram_account_id, (int) $source->chat_id);
                abort_if(DB::table('media_tracks')->where('id', $id)->lockForUpdate()->first() === null, 404);
                [$table, $key] = ['media_track_tags', 'media_track_id'];
            }

            $tags = Tag::query()->where('user_id', $user->id)->whereIn('id', $data->tagIds)->orderBy('name')->get();
            if ($tags->count() !== count($data->tagIds)) {
                throw ValidationException::withMessages(['tag_ids' => __('One or more selected tags are unavailable.')]);
            }

            $current = DB::table($table)->where($key, $id)->pluck('tag_id')->map(intval(...))->all();
            $added = array_diff($data->tagIds, $current);
            $removed = array_diff($current, $data->tagIds);
            DB::table($table)->where($key, $id)->whereIn('tag_id', $removed)->delete();
            if ($added !== []) {
                DB::table($table)->insert(array_values(array_map(fn (int $tagId): array => [$key => $id, 'tag_id' => $tagId], $added)));
            }

            if ($file !== null && ($added !== [] || $removed !== [])) {
                $this->queueMetadata->handle(new QueueTelegramMetadataData($file->id, $file->status, $file->telegram_message_id));
            }

            return $tags->map(fn (Tag $tag): array => $this->serializeTag($tag))->all();
        });
    }

    /** @param list<int> $ids */
    public function trackTags(int $userId, array $ids): Collection
    {
        return $this->grouped('media_track_tags', 'media_track_id', $userId, $ids);
    }

    /** @param list<int> $ids */
    public function playlistTags(int $userId, array $ids): Collection
    {
        return $this->grouped('media_playlist_tags', 'media_playlist_id', $userId, $ids);
    }

    private function grouped(string $table, string $key, int $userId, array $ids): Collection
    {
        return DB::table($table)->join('tags', 'tags.id', '=', $table.'.tag_id')
            ->where('tags.user_id', $userId)->whereNull('tags.deleted_at')->whereIn($key, $ids)
            ->orderBy('tags.name')->get([$key, 'tags.id', 'tags.name', 'tags.color', 'tags.icon'])
            ->groupBy($key)->map(fn (Collection $rows): array => $rows->map(fn (object $tag): array => $this->serializeTag($tag))->all());
    }

    private function serializeTag(object $tag): array
    {
        return ['id' => (int) $tag->id, 'name' => $tag->name, 'color' => $tag->color, 'icon' => $tag->icon];
    }

    /** Check each distinct source once before including chat tracks in generated playlists. */
    public function accessibleTracks(int $userId, Collection $tracks): Collection
    {
        if ($tracks->isEmpty()) {
            return $tracks;
        }

        $user = User::query()->findOrFail($userId);
        $allowed = [];
        foreach ($tracks->unique('media_source_id') as $track) {
            try {
                $this->access->chat($user, (int) $track->telegram_account_id, (int) $track->chat_id);
                $allowed[$track->media_source_id] = true;
            } catch (ModelNotFoundException) {
                $allowed[$track->media_source_id] = false;
            }
        }

        return $tracks->filter(fn (object $track): bool => $allowed[$track->media_source_id]);
    }

    public function preserveSmartTagRules(Tag $tag, ?int $targetId = null): void
    {
        $names = [$tag->name, ...$tag->aliases()->pluck('name')->all()];
        DB::table('media_playlists')->where('user_id', $tag->user_id)->whereNotNull('smart_rules')
            ->where(fn ($query) => $query->where('smart_rules->tag_id', $tag->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('smart_rules->tag_id')->whereIn('smart_rules->tag', $names)))
            ->update(['smart_rules->tag_id' => $targetId ?? $tag->id]);
    }

    /** Called by the tag lifecycle actions while holding the user lock. */
    public function transferTag(int $sourceId, ?int $targetId = null): void
    {
        if ($targetId !== null) {
            $this->preserveSmartTagRules(Tag::withTrashed()->findOrFail($sourceId), $targetId);
        }
        foreach (['media_track_tags' => 'media_track_id', 'media_playlist_tags' => 'media_playlist_id'] as $table => $key) {
            if ($targetId !== null) {
                DB::table($table)->insertOrIgnoreUsing([$key, 'tag_id'], DB::table($table)->where('tag_id', $sourceId)->selectRaw($key.', ? as tag_id', [$targetId]));
            }
            DB::table($table)->where('tag_id', $sourceId)->delete();
        }
    }

    public function usageCounts(int $userId): array
    {
        return [
            'chat_tracks_count' => DB::table('media_track_tags as mt')->join('media_tracks as t', 't.id', '=', 'mt.media_track_id')
                ->join('media_sources as s', 's.id', '=', 't.media_source_id')->where('s.user_id', $userId)
                ->selectRaw('mt.tag_id, count(*) as total')->groupBy('mt.tag_id')->pluck('total', 'tag_id'),
            'playlists_count' => DB::table('media_playlist_tags as pt')->join('media_playlists as p', 'p.id', '=', 'pt.media_playlist_id')
                ->where('p.user_id', $userId)->selectRaw('pt.tag_id, count(*) as total')->groupBy('pt.tag_id')->pluck('total', 'tag_id'),
        ];
    }
}
