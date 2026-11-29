<?php

namespace App\Domains\Media\Actions;

use App\Domains\Files\Models\File;
use Illuminate\Support\Facades\DB;

class ListOfflineMediaMembers
{
    public function __construct(private readonly ManageMediaLibrary $library, private readonly ManageMediaTags $tags) {}

    /** @return list<array<string, mixed>> */
    public function handle(int $userId, string $kind, int $id): array
    {
        $fileIds = [];
        $chatIds = [];
        $sourceId = null;
        if ($kind === 'chat') {
            $chatIds = [$id];
        } else {
            $library = $this->library->browse($userId);
            if ($kind === 'favorites') {
                $fileIds = collect($library['tracks'])->where('favorite', true)->pluck('id')->all();
                $chatIds = collect($library['chatTracks'])->where('favorite', true)->pluck('id')->all();
            } else {
                $playlist = collect($library['playlists'])->firstWhere('id', $id);
                abort_if($playlist === null, 404);
                $fileIds = $playlist['file_ids'];
                $chatIds = $playlist['chat_track_ids'];
                $sourceId = $playlist['media_source_id'];
            }
        }

        $files = File::query()->where('user_id', $userId)->where('status', 'uploaded')
            ->whereIntegerInRaw('id', $fileIds)->orderBy('id')->limit(10001)->get(['id', 'size']);
        $query = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
            ->where('s.user_id', $userId)
            ->when($sourceId !== null, fn ($query) => $query->where('t.media_source_id', $sourceId), fn ($query) => $query->whereIntegerInRaw('t.id', $chatIds))
            ->when($sourceId !== null, fn ($query) => $query->orderByDesc('t.telegram_message_id'))
            ->orderBy('t.id')->limit(10001);
        $chat = $query->get(['t.id', 't.name', 't.mime_type', 't.size', 't.media_source_id', 's.telegram_account_id', 's.chat_id']);
        $chat = $this->tags->accessibleTracks($userId, $chat);
        abort_if($kind === 'chat' && $chat->isEmpty(), 404);
        abort_if($files->count() + $chat->count() > 10000, 422, 'This offline selection exceeds 10,000 files. Pin smaller folders.');

        // Preserve the library's playlist order for offline playback. Filtering
        // still happens against owner-scoped, uploaded/accessible records.
        $filePositions = array_flip($fileIds);
        $files = $files->sortBy(fn (File $file): int => $filePositions[$file->id] ?? PHP_INT_MAX);
        if ($sourceId === null) {
            $chatPositions = array_flip($chatIds);
            $chat = $chat->sortBy(fn (object $track): int => $chatPositions[$track->id] ?? PHP_INT_MAX);
        }

        return $files->map(fn (File $file): array => ['id' => (int) $file->id, 'size' => (int) $file->size])->concat(
            $chat->map(fn (object $track): array => [
                'id' => -(int) $track->id,
                'size' => (int) $track->size,
                'track' => ['id' => (int) $track->id, 'name' => $track->name, 'mime_type' => $track->mime_type, 'size' => (int) $track->size, 'details' => null],
            ])
        )->values()->all();
    }
}
