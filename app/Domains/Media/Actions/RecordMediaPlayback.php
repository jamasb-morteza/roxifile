<?php

namespace App\Domains\Media\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use Illuminate\Support\Facades\DB;

class RecordMediaPlayback
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access) {}

    public function chat(UpdateMediaLibraryData $data, int $trackId): void
    {
        $source = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
            ->where('s.user_id', $data->userId)->where('t.id', $trackId)
            ->select('s.telegram_account_id', 's.chat_id')->first();
        abort_if($source === null, 404);
        $this->access->chat(User::query()->findOrFail($data->userId), (int) $source->telegram_account_id, (int) $source->chat_id);
        $this->record($data, 'media_chat_playback_events', 'media_track_id', $trackId);
    }

    public function file(UpdateMediaLibraryData $data, int $fileId): void
    {
        $this->record($data, 'media_playback_events', 'file_id', $fileId);
    }

    public function shared(UpdateMediaLibraryData $data, string $token, int $entry): void
    {
        $actor = User::query()->findOrFail($data->userId);
        $track = app(PlaySharedTrack::class)->authorized($actor, $token, $entry);
        if ($track['file'] !== null) {
            $this->record($data, 'media_playback_events', 'file_id', $track['file']->id);
        } else {
            $this->record($data, 'media_chat_playback_events', 'media_track_id', (int) $track['chat']->id);
        }
    }

    private function record(UpdateMediaLibraryData $data, string $table, string $key, int $id): void
    {
        $eventId = strtolower($data->changes['event_id']);
        $duration = (int) ($data->changes['listened_ms'] ?? 0);

        DB::transaction(function () use ($data, $table, $key, $id, $eventId, $duration): void {
            User::query()->whereKey($data->userId)->lockForUpdate()->firstOrFail();
            $query = DB::table($table)->where('user_id', $data->userId)->where('event_id', $eventId);
            $event = (clone $query)->first();
            if ($event === null) {
                DB::table($table)->insert(['user_id' => $data->userId, $key => $id, 'event_id' => $eventId, 'played_at' => now(), 'listened_ms' => $duration]);

                return;
            }

            abort_if((int) $event->{$key} !== $id, 409);
            if ($duration > (int) $event->listened_ms) {
                $query->update(['listened_ms' => $duration]);
            }
        });
    }
}
