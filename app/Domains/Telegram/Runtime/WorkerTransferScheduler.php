<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Http\Server\Response;
use Closure;
use InvalidArgumentException;

/**
 * Admission for the single, fenced Telegram worker. Units are coordinator
 * reservations (TUS reserves one per part), not physical MTProto sockets.
 * Never wait for capacity while holding a database lease or a Redis job.
 */
final class WorkerTransferScheduler
{
    public const DOWNLOAD = 'download';

    public const UPLOAD = 'upload';

    public const MUSIC = 'music';

    public const QUEUE = 'queue';

    public const TUS = 'tus';

    private const BRIDGE_LIMITS = [self::DOWNLOAD => 4, self::UPLOAD => 2, self::MUSIC => 2];

    private const BRIDGE_TOTAL = 6;

    private const PER_OWNER = 2;

    private const KINDS = [self::DOWNLOAD, self::UPLOAD, self::MUSIC, self::QUEUE, self::TUS];

    /** @var array<string, array<int, int>> */
    private array $active = [];

    /** Fixed-cardinality counters, reset on worker restart. */
    private array $pressure = [];

    private array $admissions = [];

    private function policy(): AdaptiveWorkerCapacity
    {
        return app(AdaptiveWorkerCapacity::class);
    }

    public function coordinatorLimit(int $configured): int
    {
        return $this->policy()->adaptive() && ($this->policy()->state() === 'open' || $this->policy()->restricted())
            ? 1 : $configured;
    }

    private function deny(string $kind, string $reason, int $status): int
    {
        $key = $kind.'.'.$reason;
        $this->pressure[$key] = ($this->pressure[$key] ?? 0) + 1;

        return $status;
    }

    public function snapshot(): array
    {
        $used = $this->usage();
        $owners = array_filter($this->queueOwners, static fn (int $owner): bool => $owner > 0, ARRAY_FILTER_USE_KEY);
        $limits = [...self::BRIDGE_LIMITS,
            self::QUEUE => max(1, (int) config('telegram.worker.max_concurrent_operations', 4)),
            self::TUS => min(8, max(1, (int) config('resumable-upload.parallel_parts', 1)))];
        $available = [];
        foreach ($limits as $kind => $limit) {
            $available[$kind] = max(0, min($limit - $used[$kind], $this->available($kind)));
        }

        return [
            'budget' => $this->budget(),
            'adaptive' => [...$this->policy()->snapshot(),
                'coordinator_limit' => $this->coordinatorLimit($limits[self::QUEUE]),
                'tus_width_limit' => ! $this->policy()->bulkAllowed() ? 0 : ($this->policy()->adaptive() && ($used[self::MUSIC] > 0 || $this->policy()->restricted()) ? 1 : $limits[self::TUS]),
            ],
            'used' => array_sum($used),
            'free' => max(0, $this->budget() - array_sum($used)),
            'classes' => $used,
            'class_limits' => $limits,
            'class_budget_headroom' => $available,
            'queue_active_owners' => count($owners),
            'queue_max_active_per_owner' => max([0, ...array_values($owners)]),
            'queue_owner_limit' => max(1, min(8, (int) config('telegram.worker.max_queue_per_owner', 2))),
            'reservation_attempts_granted' => (object) $this->admissions,
            'backpressure' => (object) $this->pressure,
        ];
    }

    public function acquire(string $kind, int $owner): Closure|int
    {
        if (! isset(self::BRIDGE_LIMITS[$kind]) || $owner < 1) {
            throw new InvalidArgumentException('Invalid bridge transfer admission.');
        }
        $ownerBridgeUnits = 0;
        foreach (array_keys(self::BRIDGE_LIMITS) as $bridgeKind) {
            $ownerBridgeUnits += $this->active[$bridgeKind][$owner] ?? 0;
        }
        if (($this->active[$kind][$owner] ?? 0) >= self::PER_OWNER || $ownerBridgeUnits >= 4) {
            return $this->deny($kind, 'owner_limit', 429);
        }
        $used = $this->usage();
        if ($kind !== self::MUSIC && ! $this->policy()->bulkAllowed()) {
            return $this->deny($kind, 'circuit_open', 503);
        }
        if ($kind !== self::MUSIC && $this->policy()->restricted() && $used[self::DOWNLOAD] + $used[self::UPLOAD] + $used[self::TUS] > 0) {
            return $this->deny($kind, 'adaptive_limit', 503);
        }
        $bridge = array_intersect_key($used, self::BRIDGE_LIMITS);
        $total = array_sum($bridge);
        if ($used[$kind] >= self::BRIDGE_LIMITS[$kind] || $total >= self::BRIDGE_TOTAL || $this->available($kind) < 1) {
            return $this->deny($kind, 'capacity', 503);
        }
        foreach ([self::MUSIC, self::UPLOAD] as $reserved) {
            if ($kind !== $reserved && $total - $used[$reserved] >= self::BRIDGE_TOTAL - 1) {
                return $this->deny($kind, 'reserved_headroom', 503);
            }
        }

        return $this->reserve($kind, $owner, 1);
    }

    /** Reserve before popping a job; release on empty queue or exception. */
    public function recordQueueCircuitPressure(): void
    {
        $this->deny(self::QUEUE, 'circuit_open', 503);
    }

    public function recordQueueRoutePressure(): void
    {
        $this->deny(self::QUEUE, 'route_circuit_open', 503);
    }

    public function acquireQueue(): ?Closure
    {
        if ($this->available(self::QUEUE) < 1) {
            $this->deny(self::QUEUE, 'capacity', 503);

            return null;
        }

        return $this->reserve(self::QUEUE, 0, 1);
    }

    /** Count only running deliveries, not the provisional pop permit. */
    private array $queueOwners = [];

    public function queueOwnerUsage(int $owner): int
    {
        return $this->queueOwners[$owner] ?? 0;
    }

    public function canRunQueueOwner(int $owner): bool
    {
        return $this->queueOwnerUsage($owner) < max(1, min(8, (int) config('telegram.worker.max_queue_per_owner', 2)));
    }

    public function retainQueueOwner(int $owner): Closure
    {
        $this->queueOwners[$owner] = $this->queueOwnerUsage($owner) + 1;
        $released = false;

        return function () use ($owner, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            if (--$this->queueOwners[$owner] === 0) {
                unset($this->queueOwners[$owner]);
            }
        };
    }

    /** @return array{width:int,release:Closure}|null */
    public function acquireTus(): ?array
    {
        if (! $this->policy()->bulkAllowed()) {
            $this->deny(self::TUS, 'circuit_open', 503);

            return null;
        }
        $used = $this->usage();
        if ($used[self::TUS] !== 0 || ($this->policy()->restricted() && $used[self::DOWNLOAD] + $used[self::UPLOAD] > 0)) {
            return null;
        }
        $width = min(8, max(1, (int) config('resumable-upload.parallel_parts', 1)), $this->available(self::TUS));

        if ($this->policy()->adaptive() && ($used[self::MUSIC] > 0 || $this->policy()->restricted())) {
            $width = min(1, $width);
        }

        if ($width < 1) {
            $this->deny(self::TUS, 'capacity', 503);

            return null;
        }

        return ['width' => $width, 'release' => $this->reserve(self::TUS, 0, $width)];
    }

    /** @return array<string,int> */
    public function usage(): array
    {
        $used = [];
        foreach (self::KINDS as $kind) {
            $used[$kind] = array_sum($this->active[$kind] ?? []);
        }

        return $used;
    }

    public function hasBridgeUpload(): bool
    {
        return $this->usage()[self::UPLOAD] > 0;
    }

    public function isIdle(): bool
    {
        return array_sum($this->usage()) === 0;
    }

    private function available(string $kind): int
    {
        $used = $this->usage();
        $budget = $this->budget();
        // Keep the original hard ceiling for an existing bridge producer's
        // queue drain and playback; never strand it after an adaptive cut.
        if ($kind === self::MUSIC || ($kind === self::QUEUE && ($used[self::UPLOAD] > 0 || ! $this->policy()->bulkAllowed() || $this->policy()->restricted()))) {
            $budget = $this->policy()->maximum();
        } elseif ($this->policy()->adaptive()) {
            // The first playback lane already has reserved headroom. Allow
            // the second protected playback lane without starving the only
            // recovery probe, always within the original hard ceiling.
            $budget = min($this->policy()->maximum(), $budget + max(0, $used[self::MUSIC] - 1));
        }
        $headroom = 0;
        foreach (self::KINDS as $other) {
            if ($other !== $kind && $used[$other] === 0) {
                $headroom++;
            }
        }

        return max(0, $budget - array_sum($used) - $headroom);
    }

    private function budget(): int
    {
        return $this->policy()->budget();
    }

    private function reserve(string $kind, int $owner, int $units): Closure
    {
        $this->active[$kind][$owner] = ($this->active[$kind][$owner] ?? 0) + $units;
        $this->admissions[$kind] = ($this->admissions[$kind] ?? 0) + 1;
        $released = false;

        return function () use ($kind, $owner, $units, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            $this->active[$kind][$owner] -= $units;
            if ($this->active[$kind][$owner] === 0) {
                unset($this->active[$kind][$owner]);
            }
        };
    }

    public static function rejected(int $status): Response
    {
        return new Response($status, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
    }
}
