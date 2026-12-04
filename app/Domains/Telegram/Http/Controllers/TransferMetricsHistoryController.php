<?php

namespace App\Domains\Telegram\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TransferMetricsHistoryController
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(['minutes' => ['sometimes', 'integer', Rule::in([60, 360])]]);
        $minutes = (int) ($validated['minutes'] ?? 60);
        $bucket = intdiv(now()->timestamp, 60) * 60;
        $rows = DB::table('telegram_transfer_metrics')->whereBetween('bucket', [$bucket - ($minutes - 1) * 60, $bucket])
            ->orderBy('bucket')->limit($minutes)->get();
        $points = $rows->map(static function ($row): array {
            $m = json_decode($row->metrics, true, flags: JSON_THROW_ON_ERROR);

            return ['at' => (int) $row->bucket, 'online' => $m['online'], 'utilization' => $m['utilization'],
                'queue' => $m['queue'], 'route_health' => $m['route_health'] ?? null, 'rates' => $m['rates'], 'retry_per_minute' => $m['retry_per_minute'],
                'selected_age_seconds' => $m['measurement']['selected_age_seconds'] ?? null,
                'selected_age_count' => $m['measurement']['selected_age_count'] ?? null,
                'alerts' => $m['alerts'], 'unknown' => $m['unknown'] ?? []];
        });
        $last = $points->last();

        return response()->json(['minutes' => $minutes, 'window_end' => $bucket, 'points' => $points,
            'alerts' => $last !== null && $last['at'] >= $bucket - 60 ? $last['alerts'] : null,
            'unknown' => $last !== null && $last['at'] >= $bucket - 60 ? $last['unknown'] : null,
            'sampled_at' => $last['at'] ?? null])->header('Cache-Control', 'private, no-store');
    }
}
