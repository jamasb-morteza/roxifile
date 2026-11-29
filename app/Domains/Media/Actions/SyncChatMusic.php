<?php

namespace App\Domains\Media\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use App\Domains\Telegram\Actions\DiscoverMusicChats;
use App\Domains\Telegram\Actions\TransferChatMusic;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SyncChatMusic
{
    public function __construct(
        private readonly AuthorizeMusicDiscovery $access,
        private readonly DiscoverMusicChats $discovery,
        private readonly TransferChatMusic $transfer,
        private readonly ManageMediaTags $mediaTags,
    ) {}

    public function create(User $user, int $account, int $chat): int
    {
        $this->access->chat($user, $account, $chat);
        $dialog = collect($this->discovery->handle($user, $account))->first(fn ($item) => (string) $item['id'] === (string) $chat);
        abort_if($dialog === null, 404);

        return DB::transaction(function () use ($user, $account, $chat, $dialog): int {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $source = DB::table('media_sources')->where('user_id', $user->id)->where('telegram_account_id', $account)->where('chat_id', $chat)->first();
            if ($source === null) {
                $id = DB::table('media_sources')->insertGetId(['user_id' => $user->id, 'telegram_account_id' => $account, 'chat_id' => $chat, 'name' => mb_substr($dialog['name'], 0, 255), 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $id = $source->id;
            }
            $playlist = DB::table('media_playlists')->where('media_source_id', $id)->first();

            if ($playlist) {
                return (int) $playlist->id;
            }
            $playlistId = (int) DB::table('media_playlists')->insertGetId(['user_id' => $user->id, 'media_source_id' => $id, 'name' => mb_substr($dialog['name'], 0, 100), 'file_ids' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            // A previously removed sync playlist may still have tracks in manual playlists.
            DB::table('media_playlist_tracks')->insertUsing(
                ['media_playlist_id', 'media_track_id', 'position'],
                DB::table('media_tracks')->where('media_source_id', $id)->selectRaw('? as media_playlist_id, id, 0 as position', [$playlistId]),
            );

            return $playlistId;
        });
    }

    private function source(User $user, int $playlist): object
    {
        $source = DB::table('media_sources as s')->join('media_playlists as p', 'p.media_source_id', '=', 's.id')
            ->where('p.id', $playlist)->where('p.user_id', $user->id)->where('s.user_id', $user->id)->select('s.*')->first();
        abort_if($source === null, 404);
        $this->access->chat($user, (int) $source->telegram_account_id, (int) $source->chat_id);

        return $source;
    }

    public function sync(User $user, int $playlist): array
    {
        $source = $this->source($user, $playlist);
        $lock = Cache::lock('media-sync:'.$source->id, 120);
        abort_unless($lock->get(), 409, 'Music sync is already running.');
        try {
            $source = $this->source($user, $playlist);
            $minimum = $source->history_complete ? (int) $source->latest_message_id : 0;
            $offset = (int) $source->sync_offset;
            $page = $this->transfer->search($user, (int) $source->telegram_account_id, (int) $source->chat_id, $offset, $minimum);
            $this->source($user, $playlist);

            return DB::transaction(function () use ($source, $playlist, $page): array {
                foreach ($page['tracks'] as $track) {
                    $message = (int) $track['telegram_message_id'];
                    DB::table('media_tracks')->upsert([[
                        'media_source_id' => $source->id, 'telegram_message_id' => $message,
                        'name' => $track['name'], 'mime_type' => $track['mime_type'], 'size' => $track['size'],
                        'published_at' => $track['published_at'] ?? null, 'details' => json_encode($track['details'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                    ]], ['media_source_id', 'telegram_message_id'], ['name', 'mime_type', 'size', 'published_at', 'details', 'updated_at']);
                    $id = DB::table('media_tracks')->where('media_source_id', $source->id)->where('telegram_message_id', $message)->value('id');
                    DB::table('media_playlist_tracks')->upsert([['media_playlist_id' => $playlist, 'media_track_id' => $id, 'position' => 0]], ['media_playlist_id', 'media_track_id'], ['position']);
                }
                $complete = (bool) $page['complete'];
                $highWater = max((int) $source->sync_high_water, (int) $page['latest']);
                DB::table('media_sources')->where('id', $source->id)->update([
                    'sync_offset' => $complete ? 0 : $page['next_offset'],
                    'latest_message_id' => $complete ? max((int) $source->latest_message_id, $highWater) : $source->latest_message_id,
                    'sync_high_water' => $complete ? 0 : $highWater,
                    'history_complete' => $source->history_complete || $complete, 'updated_at' => now(),
                ]);

                return ['complete' => $complete, 'count' => DB::table('media_playlist_tracks')->where('media_playlist_id', $playlist)->count()];
            });
        } finally {
            $lock->release();
        }
    }

    private function trackQuery(object $source, string $search, ?int $tagId = null): Builder
    {
        $query = DB::table('media_tracks')->where('media_source_id', $source->id);
        if ($tagId !== null) {
            $query->whereExists(fn (Builder $tags) => $tags->selectRaw('1')->from('media_track_tags as mt')
                ->join('tags', 'tags.id', '=', 'mt.tag_id')->whereColumn('mt.media_track_id', 'media_tracks.id')
                ->where('tags.user_id', $source->user_id)->whereNull('tags.deleted_at')->where('tags.id', $tagId));
        }
        if ($search !== '') {
            // Treat search text literally, including SQL wildcard characters.
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $grammar = DB::connection()->getQueryGrammar();
            $columns = ['name', 'details->title', 'details->artist'];
            $query->where(function (Builder $scope) use ($columns, $grammar, $pattern, $source): void {
                foreach ($columns as $column) {
                    $scope->orWhereRaw('LOWER('.$grammar->wrap($column).") LIKE ? ESCAPE '!'", [$pattern]);
                }
                $scope->orWhereExists(fn (Builder $tags) => $tags->selectRaw('1')->from('media_track_tags as mt')
                    ->join('tags', 'tags.id', '=', 'mt.tag_id')->whereColumn('mt.media_track_id', 'media_tracks.id')
                    ->where('tags.user_id', $source->user_id)->whereNull('tags.deleted_at')
                    ->where(fn (Builder $names) => $names->whereRaw("LOWER(tags.name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereExists(fn (Builder $aliases) => $aliases->selectRaw('1')->from('tag_aliases as a')
                            ->whereColumn('a.tag_id', 'tags.id')->where('a.user_id', $source->user_id)
                            ->whereRaw("LOWER(a.name) LIKE ? ESCAPE '!'", [$pattern]))));
            });
        }

        return $query;
    }

    public function tracks(User $user, int $playlist, int $page = 1, int $perPage = 50, string $search = '', ?int $focusId = null, ?int $tagId = null): array
    {
        $source = $this->source($user, $playlist);
        $query = $this->trackQuery($source, $search, $tagId);
        $total = $query->count();
        $count = $search === '' && $tagId === null ? $total : DB::table('media_tracks')->where('media_source_id', $source->id)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        if ($focusId !== null) {
            $message = (clone $query)->where('id', $focusId)->value('telegram_message_id');
            abort_if($message === null, 404);
            $page = intdiv((clone $query)->where('telegram_message_id', '>', $message)->count(), $perPage) + 1;
        }
        $page = max(1, min($lastPage, $page));
        $tracks = $query->orderByDesc('telegram_message_id')->forPage($page, $perPage)
            ->select(['id', 'name', 'mime_type', 'size', 'published_at', 'details', 'favorite', 'rating'])
            ->selectSub(DB::table('media_chat_playback_events')->where('user_id', $user->id)->whereColumn('media_track_id', 'media_tracks.id')->selectRaw('COUNT(*)'), 'play_count')->get();
        $tags = $this->mediaTags->trackTags($user->id, $tracks->pluck('id')->map(intval(...))->all());
        $tracks = $tracks->map(fn ($track) => ['id' => (int) $track->id, 'name' => $track->name, 'mime_type' => $track->mime_type, 'size' => (int) $track->size, 'published_at' => $track->published_at === null ? null : (int) $track->published_at, 'details' => json_decode($track->details ?? 'null', true), 'tags' => $tags->get($track->id, []), 'favorite' => (bool) $track->favorite, 'rating' => $track->rating === null ? null : (int) $track->rating, 'play_count' => (int) $track->play_count])->all();

        return ['tracks' => $tracks, 'count' => $count, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage, 'complete' => (bool) $source->history_complete && (int) $source->sync_offset === 0];
    }

    public function queue(User $user, int $playlist, string $search, ?int $tagId = null): array
    {
        $source = $this->source($user, $playlist);

        // Only fetched on playback, not when browsing pages; no file sizes,
        // dates, or other metadata are needed by the playback queue.
        return $this->trackQuery($source, $search, $tagId)->orderByDesc('telegram_message_id')
            ->get(['id', 'name', 'mime_type', 'details->title as title'])
            ->map(fn ($track) => [(int) $track->id, $track->name, $track->mime_type, $track->title])->all();
    }

    public function membership(User $user, int $playlist, int $track, bool $remove): void
    {
        DB::transaction(function () use ($user, $playlist, $track, $remove): void {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $target = DB::table('media_playlists')->where('user_id', $user->id)->where('id', $playlist)->lockForUpdate()->first();
            abort_if($target === null, 404);
            abort_if($target->media_source_id !== null || $target->smart_rules !== null, 422, 'Choose a manual playlist.');
            $item = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
                ->where('t.id', $track)->where('s.user_id', $user->id)->select('s.telegram_account_id', 's.chat_id')->first();
            abort_if($item === null, 404);
            $query = DB::table('media_playlist_tracks')->where('media_playlist_id', $playlist);
            if ($remove) {
                $query->where('media_track_id', $track)->delete();

                return;
            }
            $this->access->chat($user, (int) $item->telegram_account_id, (int) $item->chat_id);
            if ((clone $query)->where('media_track_id', $track)->exists()) {
                return;
            }
            abort_if($query->count() + count(json_decode($target->file_ids, true)) >= 1000, 422, 'A manual playlist can hold up to 1,000 tracks.');
            DB::table('media_playlist_tracks')->insert([
                'media_playlist_id' => $playlist, 'media_track_id' => $track,
                'position' => (int) $query->max('position') + 1,
            ]);
        });
    }

    public function stream(User $user, int $id, bool $head, ?string $range): Response
    {
        $track = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
            ->join('media_playlist_tracks as pt', 'pt.media_track_id', '=', 't.id')
            ->join('media_playlists as p', 'p.id', '=', 'pt.media_playlist_id')
            ->where('t.id', $id)->where('s.user_id', $user->id)->where('p.user_id', $user->id)
            ->select('t.telegram_message_id', 's.telegram_account_id', 's.chat_id')->first();
        abort_if($track === null, 404);

        $this->access->chat($user, (int) $track->telegram_account_id, (int) $track->chat_id);

        return $this->transfer->stream($user, (int) $track->telegram_account_id, (int) $track->chat_id, (int) $track->telegram_message_id, $head, $range);
    }
}
