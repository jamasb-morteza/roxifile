<?php

namespace App\Domains\Telegram\Runtime;

use Illuminate\Support\Facades\Log;
use Throwable;

/** Opt-in, per-attempt timings only: never record identifiers, arguments or payload. */
final class PartTiming
{
    private int $started;

    private array $milliseconds = [];

    /** @var array<string, list<float>> */
    private array $samples = [];

    public function __construct(private readonly bool $enabled)
    {
        $this->started = hrtime(true);
    }

    public static function make(): self
    {
        return new self((bool) config('resumable-upload.profile_parts', false));
    }

    public function measure(string $phase, callable $operation): mixed
    {
        if (! $this->enabled) {
            return $operation();
        }

        $start = hrtime(true);
        try {
            return $operation();
        } finally {
            $this->milliseconds[$phase] = ($this->milliseconds[$phase] ?? 0) + (hrtime(true) - $start) / 1e6;
        }
    }

    /** Measure one individual payload RPC and retain only numeric latency samples. */
    public function measureSample(string $phase, callable $operation): mixed
    {
        if (! $this->enabled) {
            return $operation();
        }

        $start = hrtime(true);
        try {
            return $operation();
        } finally {
            $milliseconds = (hrtime(true) - $start) / 1e6;
            $this->milliseconds[$phase] = ($this->milliseconds[$phase] ?? 0) + $milliseconds;
            $this->samples[$phase][] = round($milliseconds, 2);
        }
    }

    public function report(string $scope, bool $successful): void
    {
        if (! $this->enabled) {
            return;
        }
        $sampleStats = [];
        foreach ($this->samples as $phase => $values) {
            sort($values, SORT_NUMERIC);
            $count = count($values);
            if ($count === 0) {
                continue;
            }
            $sampleStats[$phase] = [
                'count' => $count,
                'min_ms' => $values[0],
                'p50_ms' => $values[(int) ceil($count * 0.50) - 1],
                'p95_ms' => $values[(int) ceil($count * 0.95) - 1],
                'max_ms' => $values[$count - 1],
                'values_ms' => $values,
            ];
        }
        $context = [
            'scope' => $scope,
            'successful' => $successful,
            'total_ms' => round((hrtime(true) - $this->started) / 1e6, 2),
            'phases_ms' => array_map(static fn (float $ms): float => round($ms, 2), $this->milliseconds),
            'samples_ms' => $sampleStats,
        ];
        try {
            Log::info('Native part timing', $context);
            if (getenv('ROXI_QA_PART_TIMING_OUTPUT') === '1') {
                fwrite(STDERR, 'QA PART TIMING '.json_encode($context, JSON_THROW_ON_ERROR).PHP_EOL);
            }
        } catch (Throwable) {
            // Diagnostics must not change transport results or retry semantics.
        }
    }
}
