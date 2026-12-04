<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Throwable;

/**
 * Worker-local AIMD policy. A bulk circuit protects new admissions, not
 * existing leases, playback, or the queue needed to drain bridge uploads.
 */
final class AdaptiveWorkerCapacity
{
    private string $mode = 'manual';

    private ?int $target = null;

    private int $successes = 0;

    private array $networkFailures = [];

    private int $openUntil = 0;

    private bool $recovering = false;

    private int $nextIncrease = 0;

    private bool $memoryPressure = false;

    public function refresh(int $used, ?int $ready): void
    {
        try {
            $mode = TelegramWorkerSettings::query()->whereKey(1)->value('resource_mode') ?? 'manual';
            $this->setMode($mode);
        } catch (Throwable) {
            // Keep the last known mode if storage or a rolling migration is unavailable.
        }
        if (! $this->adaptive()) {
            return;
        }
        $this->observe($used, $ready, $this->memoryRatio());
    }

    public function setMode(string $mode): void
    {
        $mode = $mode === 'adaptive' ? 'adaptive' : 'manual';
        if ($mode === $this->mode) {
            return;
        }
        $this->mode = $mode;
        $this->target = $this->adaptive() ? min(8, $this->maximum()) : null;
        $this->successes = 0;
        $this->networkFailures = [];
        $this->openUntil = 0;
        $this->recovering = false;
        $this->memoryPressure = false;
        $this->nextIncrease = now()->timestamp + 15;
    }

    public function adaptive(): bool
    {
        return $this->mode === 'adaptive';
    }

    public function maximum(): int
    {
        return max(5, min(64, (int) config('telegram.worker.transfer_budget', 12)));
    }

    public function budget(): int
    {
        return $this->adaptive() ? max(5, min($this->maximum(), $this->target ?? 8)) : $this->maximum();
    }

    public function state(): string
    {
        if (! $this->adaptive()) {
            return 'manual';
        }

        return now()->timestamp < $this->openUntil ? 'open' : ($this->recovering ? 'recovering' : 'closed');
    }

    public function bulkAllowed(): bool
    {
        return $this->state() !== 'open';
    }

    public function restricted(): bool
    {
        return $this->adaptive() && ($this->recovering || $this->memoryPressure);
    }

    public function failure(string $kind): void
    {
        if (! $this->adaptive() || ! in_array($kind, ['network', 'timeout', 'flood_wait', 'rate_limit'], true)) {
            return;
        }
        $now = now()->timestamp;
        $this->target = max(5, intdiv($this->budget() * 3, 4));
        $this->successes = 0;
        $this->nextIncrease = $now + 15;
        // Flood waits can be account-specific. Do not globally open the
        // circuit for them; the existing per-operation retry stays intact.
        if (in_array($kind, ['network', 'timeout'], true)) {
            $this->networkFailures = array_values(array_filter($this->networkFailures, static fn (int $at): bool => $at >= $now - 30));
            $this->networkFailures[] = $now;
            $this->networkFailures = array_slice($this->networkFailures, -3);
            if (count($this->networkFailures) >= 3 || $this->recovering) {
                $this->openUntil = $now + 30;
                $this->recovering = true;
                $this->target = 5;
            }
        }
    }

    public function success(): void
    {
        if ($this->adaptive() && $this->state() !== 'open') {
            $this->successes = min(1000, $this->successes + 1);
        }
    }

    /** Called at heartbeat cadence; no synthetic probe or network speed benchmark. */
    public function observe(int $used, ?int $ready, ?float $memoryRatio): void
    {
        if (! $this->adaptive()) {
            return;
        }
        if ($memoryRatio !== null && $memoryRatio >= 0.85) {
            $this->memoryPressure = true;
            $this->target = max(5, intdiv($this->budget() * 3, 4));
            $this->successes = 0;
            $this->nextIncrease = now()->timestamp + 15;

            return;
        }
        if ($memoryRatio !== null && $memoryRatio <= 0.70) {
            $this->memoryPressure = false;
        }
        if ($this->memoryPressure || $this->state() === 'open' || now()->timestamp < $this->nextIncrease || $this->successes < 2) {
            return;
        }
        if ($this->recovering) {
            $this->recovering = false;
            $this->networkFailures = [];
        }
        if ($used >= $this->budget() - 2 || ($ready ?? 0) > 0) {
            $this->target = min($this->maximum(), $this->budget() + 1);
        }
        $this->successes = 0;
        $this->nextIncrease = now()->timestamp + 15;
    }

    public function snapshot(): array
    {
        return ['mode' => $this->mode, 'state' => $this->state(), 'maximum' => $this->maximum(),
            'effective_budget' => $this->budget(), 'memory_pressure' => $this->memoryPressure,
            'cooldown_seconds' => max(0, $this->openUntil - now()->timestamp)];
    }

    private function memoryRatio(): ?float
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 ? memory_get_usage(true) / $limit : null;
    }
}
