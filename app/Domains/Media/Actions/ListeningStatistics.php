<?php

namespace App\Domains\Media\Actions;

use Illuminate\Support\Facades\DB;

class ListeningStatistics
{
    /** @return array{play_count: int, listened_ms: int, unique_tracks: int} */
    public function handle(int $userId): array
    {
        $totals = ['play_count' => 0, 'listened_ms' => 0, 'unique_tracks' => 0];
        foreach (['media_playback_events' => 'file_id', 'media_chat_playback_events' => 'media_track_id'] as $table => $key) {
            $row = DB::table($table)->where('user_id', $userId)
                ->selectRaw('COUNT(*) as play_count, COALESCE(SUM(listened_ms), 0) as listened_ms, COUNT(DISTINCT '.$key.') as unique_tracks')->first();
            foreach ($totals as $field => $value) {
                $totals[$field] += (int) $row->{$field};
            }
        }

        return $totals;
    }
}
