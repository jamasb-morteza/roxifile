<?php

namespace App\Domains\Telegram\Runtime;

use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;
use Throwable;

/** Publish bounded, aggregate measurements with the existing owned heartbeat. */
final class WorkerTransferTelemetry
{
    public function __construct(private readonly WorkerTransferScheduler $scheduler, private readonly FairTelegramQueue $fairQueue) {}

    public function snapshot(): array
    {
        $queueDepth = null;
        try {
            $queue = Queue::connection('redis');
            if ($queue instanceof RedisQueue) {
                $name = (string) config('telegram.worker.queue', 'telegram');
                $queueDepth = [
                    'ready' => $queue->pendingSize($name),
                    'delayed' => $queue->delayedSize($name),
                    'reserved' => $queue->reservedSize($name),
                ];
            }
        } catch (Throwable) {
            // Monitoring failure is not runtime ownership failure. Do not
            // turn an unavailable metric into a zero or leak exception data.
        }

        app(AdaptiveWorkerCapacity::class)->refresh(array_sum($this->scheduler->usage()), $queueDepth['ready'] ?? null);
        $fairness = $this->fairQueue->snapshot();
        $sampledAt = $fairness['sampled_at'];
        $fresh = is_string($sampledAt) && strtotime($sampledAt) >= now()->timestamp - 45;
        $fairness['sample_fresh'] = $fresh;
        $fairness['starvation_risk'] = $fresh && $fairness['sample_size'] > 0
            && $fairness['visible_oldest_age_seconds'] >= 120;
        if (! $fresh) {
            $fairness['owners'] = [];
            foreach (['sample_size', 'visible_owners', 'visible_owner_blocked', 'visible_oldest_age_seconds'] as $field) {
                $fairness[$field] = null;
            }
        }

        return [
            'version' => 1,
            'observed_at' => now()->toIso8601String(),
            ...$this->scheduler->snapshot(),
            'queue_depth' => $queueDepth,
            'measurement' => app(TransferMeasurement::class)->snapshot(),
            'route_health' => app(TransferRouteHealth::class)->snapshot(),
            'fairness' => $fairness,
        ];
    }
}
