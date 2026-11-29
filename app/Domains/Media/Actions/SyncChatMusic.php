<?php

namespace App\Domains\Media\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use App\Domains\Telegram\Actions\DiscoverMusicChats;
use App\Domains\Telegram\Actions\TransferChatMusic;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SyncChatMusic
{
    public function __construct(
        private readonly AuthorizeMusicDiscovery $access,
        private readonly DiscoverMusicChats $discovery,
        private readonly TransferChatMusic $transfer,
    ) {}

    public function create(User $user, int $account, int $chat): int
    {
        $this->access->account($user, $account);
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

            return $playlist ? (int) $playlist->id : (int) DB::table('media_playlists')->insertGetId(['user_id' => $user->id, 'media_source_id' => $id, 'name' => mb_substr($dialog['name'], 0, 100), 'file_ids' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    private function source(User $user, int $playlist): object
    {
        $source = DB::table('media_sources as s')->join('media_playlists as p', 'p.media_source_id', '=', 's.id')
            ->where('p.id', $playlist)->where('p.user_id', $user->id)->where('s.user_id', $user->id)->select('s.*')->first();
        abort_if($source === null, 404);
        $this->access->account($user, (int) $source->telegram_account_id);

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

    public function tracks(User $user, int $playlist): array
    {
        $source = $this->source($user, $playlist);

        $tracks = DB::table('media_tracks')->where('media_source_id', $source->id)->orderByDesc('telegram_message_id')->get()
            ->map(fn ($track) => ['id' => (int) $track->id, 'name' => $track->name, 'mime_type' => $track->mime_type, 'size' => (int) $track->size, 'published_at' => $track->published_at === null ? null : (int) $track->published_at, 'details' => json_decode($track->details ?? 'null', true)])->all();

        return ['tracks' => $tracks, 'complete' => (bool) $source->history_complete && (int) $source->sync_offset === 0];
    }

    public function stream(User $user, int $id, bool $head, ?string $range): Response
    {
        $track = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
            ->join('media_playlists as p', 'p.media_source_id', '=', 's.id')
            ->where('t.id', $id)->where('s.user_id', $user->id)->where('p.user_id', $user->id)
            ->select('t.telegram_message_id', 's.telegram_account_id', 's.chat_id')->first();
        abort_if($track === null, 404);

        return $this->transfer->stream($user, (int) $track->telegram_account_id, (int) $track->chat_id, (int) $track->telegram_message_id, $head, $range);
    }
}
