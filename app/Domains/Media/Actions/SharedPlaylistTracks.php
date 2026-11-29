<?php

namespace App\Domains\Media\Actions;

use App\Domains\Files\Actions\ManageFileShares;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SharedPlaylistTracks
{
    public function __construct(private readonly ManageFileShares $files, private readonly AuthorizeMusicDiscovery $music) {}

    public function source(User $owner, int $id): object
    {
        $playlist = DB::table('media_playlists')->where('user_id', $owner->id)->where('id', $id)->first();
        abort_if($playlist === null, 404);
        abort_if($playlist->smart_rules !== null, 422, 'Choose a manual or synced Telegram playlist.');

        return $playlist;
    }

    private function fileQuery(int $owner): Builder
    {
        return $this->files->eligibleFiles($owner)->whereIn('file_type', ['audio', 'video'])
            ->where(fn ($q) => $q->where('mime_type', 'like', 'audio/%')->orWhere('mime_type', 'like', 'video/%'))->where('size', '>', 0);
    }

    private function chatQuery(int $owner, int $source): \Illuminate\Database\Query\Builder
    {
        return DB::table('media_playlist_tracks as p')->join('media_tracks as t', 't.id', '=', 'p.media_track_id')
            ->join('media_sources as s', 's.id', '=', 't.media_source_id')->where('p.media_playlist_id', $source)->where('s.user_id', $owner)
            ->where(fn ($q) => $q->where('t.mime_type', 'like', 'audio/%')->orWhere('t.mime_type', 'like', 'video/%'))->where('t.size', '>', 0)
            ->select('t.id', 't.name', 't.mime_type', 't.size', 's.telegram_account_id', 's.chat_id', 't.telegram_message_id', 't.media_source_id')
            ->orderBy('p.position')->orderBy('t.id');
    }

    public function candidates(User $owner, int $source): array
    {
        $playlist = $this->source($owner, $source);
        $ids = array_map(intval(...), json_decode($playlist->file_ids, true, flags: JSON_THROW_ON_ERROR));
        $files = $this->fileQuery($owner->id)->whereIn('files.id', $ids)->get(['id', 'name', 'mime_type'])->keyBy('id');
        $allowed = [];
        $result = [];
        foreach ($ids as $id) {
            if ($files->has($id)) {
                $file = $files->get($id);
                $result[] = ['kind' => 'file', 'id' => $id, 'name' => $file->name, 'mime_type' => $file->mime_type];
            }
        }
        // Bound publication size; large synced lists can be split into manual playlists.
        foreach ($this->chatQuery($owner->id, $source)->limit(1001)->get() as $track) {
            if (! array_key_exists($track->media_source_id, $allowed)) {
                try {
                    $this->music->chat($owner, (int) $track->telegram_account_id, (int) $track->chat_id);
                    $allowed[$track->media_source_id] = true;
                } catch (ModelNotFoundException) {
                    $allowed[$track->media_source_id] = false;
                }
            }
            if ($allowed[$track->media_source_id]) {
                $result[] = ['kind' => 'chat', 'id' => (int) $track->id, 'name' => $track->name, 'mime_type' => $track->mime_type];
            }
        }

        return array_slice($result, 0, 1000);
    }

    /** Each published entry requires both a live source membership and currently authorized media. */
    public function resolve(object $entry): array
    {
        $owner = User::query()->whereKey($entry->user_id)->whereNull('deletion_requested_at')->whereNotNull('email_verified_at')->firstOrFail();
        $playlist = $this->source($owner, (int) $entry->source_playlist_id);
        if ($entry->file_id !== null) {
            abort_unless(in_array((int) $entry->file_id, array_map(intval(...), json_decode($playlist->file_ids, true, flags: JSON_THROW_ON_ERROR)), true), 404);
            $file = $this->fileQuery($owner->id)->findOrFail($entry->file_id);

            return ['owner' => $owner, 'file' => $file, 'chat' => null];
        }
        abort_if($entry->media_track_id === null, 404);
        $chat = $this->chatQuery($owner->id, $playlist->id)->where('t.id', $entry->media_track_id)->first();
        abort_if($chat === null, 404);
        $this->music->chat($owner, (int) $chat->telegram_account_id, (int) $chat->chat_id);

        return ['owner' => $owner, 'file' => null, 'chat' => $chat];
    }

    public function available(object $share): Collection
    {
        $entries = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->orderBy('position')->orderBy('id')->get();
        $owners = User::query()->whereIn('id', $entries->pluck('user_id')->unique())->whereNull('deletion_requested_at')->whereNotNull('email_verified_at')->get()->keyBy('id');
        $playlists = DB::table('media_playlists')->whereIn('id', $entries->pluck('source_playlist_id')->unique())->whereNull('smart_rules')->get()->keyBy('id');
        $files = collect();
        $chats = collect();
        foreach ($entries->groupBy('user_id') as $ownerId => $group) {
            if (! $owners->has($ownerId)) {
                continue;
            }
            $files = $files->union($this->fileQuery((int) $ownerId)->whereIn('files.id', $group->pluck('file_id')->filter())->get(['id', 'name', 'mime_type'])->keyBy('id'));
            foreach ($group->whereNotNull('media_track_id')->groupBy('source_playlist_id') as $sourceId => $items) {
                if ((int) ($playlists->get($sourceId)?->user_id ?? 0) !== (int) $ownerId) {
                    continue;
                }
                $allowed = [];
                foreach ($this->chatQuery((int) $ownerId, (int) $sourceId)->whereIn('t.id', $items->pluck('media_track_id'))->get() as $track) {
                    if (! array_key_exists($track->media_source_id, $allowed)) {
                        try {
                            $this->music->chat($owners->get($ownerId), (int) $track->telegram_account_id, (int) $track->chat_id);
                            $allowed[$track->media_source_id] = true;
                        } catch (ModelNotFoundException) {
                            $allowed[$track->media_source_id] = false;
                        }
                    }
                    if ($allowed[$track->media_source_id]) {
                        $chats->put($sourceId.':'.$track->id, $track);
                    }
                }
            }
        }
        $membership = $playlists->map(fn ($p) => array_fill_keys(array_map(intval(...), json_decode($p->file_ids, true, flags: JSON_THROW_ON_ERROR)), true));

        return $entries->map(function ($entry) use ($owners, $playlists, $membership, $files, $chats) {
            $source = $playlists->get($entry->source_playlist_id);
            if (! $owners->has($entry->user_id) || (int) ($source?->user_id ?? 0) !== (int) $entry->user_id) {
                return null;
            }
            $track = $entry->file_id !== null
                ? (isset($membership[$entry->source_playlist_id][$entry->file_id]) ? $files->get($entry->file_id) : null)
                : $chats->get($entry->source_playlist_id.':'.$entry->media_track_id);

            return $track === null ? null : ['id' => (int) $entry->id, 'name' => $track->name, 'mime_type' => $track->mime_type, 'contributor_id' => (int) $entry->user_id, 'contributor' => $owners->get($entry->user_id)->name, 'allow_copy' => (bool) $entry->allow_copy, 'kind' => $entry->file_id !== null ? 'file' : 'chat'];
        })->filter()->values();
    }

    public function append(object $share, User $actor, int $source, array $files, array $chats): void
    {
        $candidates = collect($this->candidates($actor, $source))->keyBy(fn ($item) => $item['kind'].':'.$item['id']);
        $requested = [...array_map(fn ($id) => 'file:'.$id, $files), ...array_map(fn ($id) => 'chat:'.$id, $chats)];
        if (array_diff($requested, $candidates->keys()->all()) !== []) {
            throw ValidationException::withMessages(['file_ids' => __('Some selected tracks are unavailable or encrypted.')]);
        }
        $query = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id);
        $existing = (clone $query)->get(['file_id', 'media_track_id'])->map(fn ($row) => $row->file_id !== null ? 'file:'.$row->file_id : 'chat:'.$row->media_track_id)->all();
        $new = array_values(array_diff($requested, $existing));
        if ($query->count() + count($new) > 1000) {
            throw ValidationException::withMessages(['file_ids' => __('A shared playlist can hold up to 1,000 tracks.')]);
        }
        $position = (int) $query->max('position');
        foreach ($new as $key) {
            $item = $candidates->get($key);
            DB::table('shared_playlist_entries')->insert(['shared_playlist_id' => $share->id, 'user_id' => $actor->id, 'source_playlist_id' => $source, 'file_id' => $item['kind'] === 'file' ? $item['id'] : null, 'media_track_id' => $item['kind'] === 'chat' ? $item['id'] : null, 'position' => ++$position, 'created_at' => now()]);
        }
    }
}
