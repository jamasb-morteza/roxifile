<?php

namespace App\Domains\Telegram\Runtime;

/** Fixed-size process-local measurement, not a physical network byte meter. */
final class TransferMeasurement
{
    private array $bytes = ['upload' => 0, 'download' => 0];

    private int $retries = 0;

    private const BOUNDS = [0, 1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 1800, 3600, 86400];

    private array $ages = [];

    public function bytes(string $direction, int $count): void
    {
        if (isset($this->bytes[$direction]) && $count > 0) {
            $this->bytes[$direction] += $count;
        }
    }

    public function selected(?int $age, bool $retry): void
    {
        $this->retries += (int) $retry;
        if ($age === null) {
            return;
        }
        foreach (self::BOUNDS as $index => $bound) {
            if ($age <= $bound) {
                $this->ages[$index] = ($this->ages[$index] ?? 0) + 1;

                return;
            }
        }
        $index = count(self::BOUNDS);
        $this->ages[$index] = ($this->ages[$index] ?? 0) + 1;
    }

    public function snapshot(): array
    {
        $count = array_sum($this->ages);
        $percentiles = [];
        foreach ([50, 95, 99] as $percentile) {
            $rank = (int) ceil($count * $percentile / 100);
            $seen = 0;
            $value = null;
            if ($count > 0) {
                foreach (self::BOUNDS as $index => $bound) {
                    $seen += $this->ages[$index] ?? 0;
                    if ($seen >= $rank) {
                        $value = $bound;
                        break;
                    }
                }
            }
            $percentiles['p'.$percentile] = $value;
        }

        return ['bytes' => $this->bytes, 'retry_deliveries' => $this->retries,
            'selected_age_count' => $count, 'selected_age_seconds' => $percentiles,
            'age_overflow_count' => $this->ages[count(self::BOUNDS)] ?? 0];
    }
}
