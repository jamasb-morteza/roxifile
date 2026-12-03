<?php

namespace App\Domains\Telegram\Runtime;

/**
 * Worker-local, route-scoped admission only. No lease, retry or RPC ownership.
 * Samples are durable ACK bytes per window, not estimated wire throughput.
 */
final class AdaptivePartWindow
{
    private int $width;

    private readonly int $maximum;

    private int $healthy = 0;

    private int $slow = 0;

    private ?float $goodput = null;

    private ?int $sampleWidth = null;

    private bool $underMusic = false;

    public function __construct(int $maximum = 4, private readonly bool $v2 = false, private readonly bool $v3 = false)
    {
        if ($v3 && ! $v2) {
            throw new \InvalidArgumentException('V3 requires the V2 music safety policy.');
        }
        $this->width = $this->maximum = max(1, min(4, $maximum));
    }

    public function admit(int $reserved, bool $music, int $musicCap = 1): int
    {
        if ($this->v2) {
            $this->applyMusicLimit($music, $musicCap);
        } elseif ($music) {
            $this->reduceTo(1);
        }

        return max(1, min($this->maximum, $reserved, $this->width));
    }

    public function observe(int $width, int $parts, int $bytes, bool $fullParts, float $seconds, float $maxRpcSeconds, bool $success, bool $music, int $musicCap = 1): void
    {
        $limit = $this->maximum;
        if ($this->v2) {
            $this->applyMusicLimit($music, $musicCap);
            $limit = $music ? min($this->maximum, max(1, min(2, $musicCap))) : $this->maximum;
        } elseif ($music) {
            $this->reduceTo(1);

            return;
        }
        // V3 treats transient slow ACKs as noisy evidence, not a throughput
        // regression. Failures and the music safety cap remain immediate.
        if ($this->v3 && $success && $maxRpcSeconds > 4.0) {
            $this->healthy = 0;
            if (++$this->slow >= 2) {
                $this->reduceTo(max(1, intdiv(min($width, $this->width), 2)));
            }

            return;
        }
        $this->slow = 0;
        if (! $success || $maxRpcSeconds > 4.0) {
            $this->reduceTo(max(1, intdiv(min($width, $this->width), 2)));

            return;
        }
        // Partial ingress, tails and capacity-limited windows are not
        // comparable experiments. Never grow on incomplete evidence.
        if ($parts !== $width || $width !== $this->width || ! $fullParts || $bytes <= 0 || $seconds <= 0) {
            return;
        }
        if ($this->v2 && $music && $limit === 1) {
            $this->healthy = 0;

            return;
        }
        $goodput = $bytes / $seconds;
        if (! $this->v3 && $this->goodput !== null && $this->sampleWidth !== null
            && $width > $this->sampleWidth && $goodput < 0.8 * $this->goodput) {
            $this->reduceTo($this->sampleWidth);

            return;
        }
        $this->goodput = $goodput;
        $this->sampleWidth = $width;
        if (++$this->healthy >= 3) {
            $this->width = min($limit, $this->width + 1);
            $this->healthy = 0;
        }
    }

    /** Verified same-route reconnect discards V2 history, not its safety cap. */
    public function resetAfterRecovery(): void
    {
        if ($this->v2) {
            $this->reduceTo($this->width);
        }
    }

    private function applyMusicLimit(bool $music, int $musicCap): void
    {
        // Do not compare idle and music-window goodput or count old healthy
        // windows toward a new workload's growth.
        if ($music !== $this->underMusic) {
            $this->underMusic = $music;
            $this->reduceTo($this->width);
        }
        if ($music) {
            $cap = max(1, min(2, $musicCap, $this->maximum));
            if ($this->width > $cap) {
                $this->reduceTo($cap);
            }
        }
    }

    private function reduceTo(int $width): void
    {
        $this->width = $width;
        $this->healthy = 0;
        $this->slow = 0;
        $this->goodput = null;
        $this->sampleWidth = null;
    }
}
