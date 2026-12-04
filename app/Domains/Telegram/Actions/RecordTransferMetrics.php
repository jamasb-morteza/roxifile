<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Models\TelegramWorkerStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RecordTransferMetrics
{
    /** Independent of the worker, so missed heartbeats can be recorded. */
    public function handle(): void
    {
        $bucket = intdiv(now()->timestamp, 60) * 60;
        $status = TelegramWorkerStatus::query()->find(1);
        $snapshot = $status?->isRunning() ? $status->transfer_snapshot : null;
        $observed = is_array($snapshot) ? strtotime($snapshot['observed_at'] ?? '') : false;
        $online = $status?->isRunning() ?? false;
        $fresh = $online && $observed !== false && $observed >= now()->timestamp - 45 && $observed <= now()->timestamp;
        $previous = DB::table('telegram_transfer_metrics')->where('bucket', '<', $bucket)->orderByDesc('bucket')->first();
        $prior = $previous === null ? [] : json_decode($previous->metrics, true, flags: JSON_THROW_ON_ERROR);
        $generation = $fresh ? hash('sha256', $status->pid.'|'.$status->hostname.'|'.$status->started_at?->toIso8601String()) : null;
        $measurement = $fresh ? ($snapshot['measurement'] ?? null) : null;
        $rates = ['upload' => null, 'download' => null];
        $retryRate = null;
        $elapsed = $observed !== false ? $observed - ($prior['observed'] ?? 0) : 0;
        if ($measurement !== null && $generation === ($prior['generation'] ?? null)
            && $previous?->bucket === $bucket - 60 && $elapsed > 0 && $elapsed <= 120) {
            foreach ($rates as $direction => $unused) {
                $before = $prior['measurement']['bytes'][$direction] ?? null;
                $after = $measurement['bytes'][$direction] ?? null;
                if (is_int($before) && is_int($after) && $after >= $before) {
                    $rates[$direction] = (int) round(($after - $before) / $elapsed);
                }
            }
            $before = $prior['measurement']['retry_deliveries'] ?? null;
            $after = $measurement['retry_deliveries'] ?? null;
            if (is_int($before) && is_int($after) && $after >= $before) {
                $retryRate = round(($after - $before) * 60 / $elapsed, 2);
            }
        }
        $used = $fresh ? ($snapshot['used'] ?? null) : null;
        $budget = $fresh ? ($snapshot['budget'] ?? null) : null;
        $utilization = is_int($used) && is_int($budget) && $budget > 0 ? round($used * 100 / $budget, 1) : null;
        $conditions = [
            'offline' => ! $online,
            'pressure' => $utilization !== null && isset($snapshot['queue_depth']['ready']) ? $utilization >= 85 && $snapshot['queue_depth']['ready'] > 0 : null,
            'starvation' => $fresh && ($snapshot['fairness']['sample_fresh'] ?? false) ? ($snapshot['fairness']['starvation_risk'] ?? false) : null,
            'retry_spike' => $retryRate !== null ? $retryRate >= 5 : null,
        ];
        $streaks = [];
        $alerts = [];
        $unknown = [];
        $open = $prior['open_alerts'] ?? $prior['alerts'] ?? [];
        foreach ($conditions as $kind => $active) {
            $streaks[$kind] = $active ? 1 + ($previous?->bucket === $bucket - 60 ? ($prior['streaks'][$kind] ?? 0) : 0) : 0;
            if ($active === null) {
                $unknown[] = $kind;
            } elseif (! $active) {
                $open = array_values(array_diff($open, [$kind]));
            } elseif ($streaks[$kind] >= 3 || in_array($kind, $open, true)) {
                $alerts[] = $kind;
                if (! in_array($kind, $open, true)) {
                    $open[] = $kind;
                }
            }
        }
        $routeHealth = $fresh ? ($snapshot['route_health'] ?? null) : null;
        // Only the sanitized public route summaries, never IPC fingerprints.
        if (is_array($routeHealth)) {
            unset($routeHealth['personal_observations']);
        }
        // Only aggregate counters; never retain owner IDs, payloads, errors or session data.
        $metrics = [
            'online' => $online, 'observed' => $fresh ? $observed : null,
            'generation' => $generation, 'measurement' => $measurement,
            'utilization' => $utilization,
            'queue' => $fresh ? ($snapshot['queue_depth'] ?? null) : null,
            'route_health' => $routeHealth,
            'rates' => $rates, 'retry_per_minute' => $retryRate,
            'streaks' => $streaks, 'alerts' => $alerts, 'unknown' => $unknown, 'open_alerts' => $open,
        ];
        $inserted = DB::table('telegram_transfer_metrics')->insertOrIgnore([
            'bucket' => $bucket, 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR),
        ]);
        if ($inserted === 1) {
            foreach (array_diff($open, $prior['open_alerts'] ?? $prior['alerts'] ?? []) as $kind) {
                Log::warning('Telegram transfer monitoring alert opened.', ['kind' => $kind]);
            }
            foreach (array_diff($prior['open_alerts'] ?? $prior['alerts'] ?? [], $open) as $kind) {
                Log::info('Telegram transfer monitoring alert cleared.', ['kind' => $kind]);
            }
        }
    }

    public function prune(): int
    {
        $cutoff = now()->subDays(max(1, min(30, (int) config('telegram.worker.metrics_retention_days', 7))))->timestamp;
        $ids = DB::table('telegram_transfer_metrics')->where('bucket', '<', $cutoff)->orderBy('bucket')->limit(2000)->pluck('bucket');

        return DB::table('telegram_transfer_metrics')->whereIn('bucket', $ids)->delete();
    }
}
