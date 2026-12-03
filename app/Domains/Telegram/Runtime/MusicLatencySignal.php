<?php

namespace App\Domains\Telegram\Runtime;

use Closure;

/**
 * Bounded, worker-local first-byte evidence. No media identifiers, browser
 * heartbeat, payload history or transport ownership. Unknown means width 1.
 */
final class MusicLatencySignal
{
    private const MAX_PENDING = 32;

    private const BASELINE_TTL_NS = 120_000_000_000;

    private const HEALTH_TTL_NS = 30_000_000_000;

    private int $sequence = 0;

    private int $overflow = 0;

    /** @var array<int, array{start:int, idle:bool, epoch:int, first:?float, first_at:?int}> */
    private array $pending = [];

    private ?float $baseline = null;

    private int $baselineAt = 0;

    private int $healthy = 0;

    private int $healthyAt = 0;

    private int $badAt = 0;

    public function __construct(private readonly ?Closure $clock = null) {}

    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }

    /** Zero represents a bounded overflow observation, not an identifier. */
    public function begin(bool $idle, int $epoch): int
    {
        if (count($this->pending) >= self::MAX_PENDING) {
            $this->overflow++;
            $this->recordBad($this->now());

            return 0;
        }
        $id = ++$this->sequence;
        $this->pending[$id] = ['start' => $this->now(), 'idle' => $idle, 'epoch' => $epoch, 'first' => null, 'first_at' => null];

        return $id;
    }

    public function firstByte(int $id): void
    {
        if (! isset($this->pending[$id]) || $this->pending[$id]['first'] !== null) {
            return;
        }
        $now = $this->now();
        $elapsed = max(0.0, ($now - $this->pending[$id]['start']) / 1e9);
        $this->pending[$id]['first'] = $elapsed;
        $this->pending[$id]['first_at'] = $now;
        if ($elapsed > 3.0 || ($this->baseline !== null && $now - $this->baselineAt <= self::BASELINE_TTL_NS
            && $elapsed > $this->budget($now))) {
            $this->recordBad($now);
        }
    }

    public function finish(int $id, bool $success, int $epoch): void
    {
        if ($id === 0) {
            $this->overflow = max(0, $this->overflow - 1);

            return;
        }
        $sample = $this->pending[$id] ?? null;
        unset($this->pending[$id]);
        if ($sample === null) {
            return;
        }
        if (! $success || $sample['first'] === null) {
            $this->recordBad($this->now());

            return;
        }
        $now = $this->now();
        $elapsed = $sample['first'];
        $firstAt = $sample['first_at'];
        if ($now - $firstAt > self::HEALTH_TTL_NS) {
            $this->recordBad($now);

            return;
        }
        $fresh = $this->baseline !== null && $now - $this->baselineAt <= self::BASELINE_TTL_NS;
        // Never learn the idle baseline from a producer overlapping a native
        // call, even if it completed in the gap between upload windows.
        if ($sample['idle'] && $sample['epoch'] === $epoch && $elapsed <= 3.0 && $firstAt >= $this->baselineAt && $firstAt > $this->badAt) {
            $this->baseline = $fresh ? 0.8 * $this->baseline + 0.2 * $elapsed : $elapsed;
            $this->baselineAt = max($this->baselineAt, $firstAt);
        }
        // An older producer finishing late cannot erase a newer bad sample.
        if ($firstAt <= $this->badAt || $firstAt < $this->healthyAt) {
            return;
        }
        if ($this->baseline !== null && $now - $this->baselineAt <= self::BASELINE_TTL_NS
            && $elapsed <= $this->budget($now)) {
            if ($now - $this->healthyAt > self::HEALTH_TTL_NS) {
                $this->healthy = 0;
            }
            $this->healthy = min(2, $this->healthy + 1);
            $this->healthyAt = max($this->healthyAt, $firstAt);
        } else {
            $this->healthy = 0;
            if ($this->baseline !== null && $now - $this->baselineAt <= self::BASELINE_TTL_NS) {
                $this->recordBad($now);
            }
        }
    }

    /** Numeric opt-in diagnostics only; never expose a media/session identifier. */
    public function sampleDiagnostics(int $id, int $epoch): array
    {
        $sample = $this->pending[$id] ?? null;

        return [
            'first_byte_ms' => isset($sample['first']) ? round($sample['first'] * 1000, 3) : null,
            'idle_candidate' => $sample['idle'] ?? false,
            'native_overlap' => $sample !== null && $sample['epoch'] !== $epoch,
        ];
    }

    public function diagnostics(): array
    {
        $now = $this->now();
        $fresh = $this->baseline !== null && $now - $this->baselineAt <= self::BASELINE_TTL_NS;

        return [
            'baseline_ms' => $fresh ? round($this->baseline * 1000, 3) : null,
            'budget_ms' => round($this->budget($now) * 1000, 3),
            'healthy_samples' => $this->healthy,
            'pending_samples' => count($this->pending),
            'overflow_samples' => $this->overflow,
            'music_cap' => $this->cap(),
        ];
    }

    private function recordBad(int $now): void
    {
        $this->healthy = 0;
        $this->badAt = max($this->badAt, $now);
    }

    private function budget(int $now): float
    {
        if ($this->baseline === null || $now - $this->baselineAt > self::BASELINE_TTL_NS) {
            return 0.25;
        }

        return min(3.0, max(0.25, 1.5 * $this->baseline));
    }

    public function cap(): int
    {
        $now = $this->now();
        if ($this->overflow > 0 || $this->baseline === null || $now - $this->baselineAt > self::BASELINE_TTL_NS
            || $this->healthy < 2 || $now - $this->healthyAt > self::HEALTH_TTL_NS) {
            return 1;
        }
        foreach ($this->pending as $sample) {
            if (($sample['first'] ?? ($now - $sample['start']) / 1e9) > $this->budget($now)) {
                return 1;
            }
        }

        return 2;
    }
}
