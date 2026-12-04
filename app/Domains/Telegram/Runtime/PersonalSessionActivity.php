<?php

namespace App\Domains\Telegram\Runtime;

use Closure;
use Throwable;

/** One instance per owner-scoped session, shared by all worker fibers. */
final class PersonalSessionActivity
{
    private int $active = 0;

    private int $nativeCalls = 0;

    private int $nativeEpoch = 0;

    private int $lastNativeAt = 0;

    private ?MusicLatencySignal $musicLatency = null;

    private bool $adaptiveV2 = false;

    private bool $adaptiveV3 = false;

    private int $musicStreams = 0;

    private int $musicUntil = 0;

    private int $musicEpoch = 0;

    private int $adaptiveMaximum = 0;

    private ?string $adaptiveRoute = null;

    private ?AdaptivePartWindow $adaptiveWindow = null;

    private bool $exclusive = false;

    private bool $pending = false;

    private bool $inhibited = false;

    private bool $quarantined = false;

    private int $nextRestartAt = 0;

    /** @param (Closure(): void)|null $assertOwnership */
    public function __construct(private readonly ?PersonalSessionFence $fence = null, private readonly ?Closure $assertOwnership = null) {}

    public function isExclusive(): bool
    {
        return $this->exclusive;
    }

    public function isFenced(): bool
    {
        return $this->fence !== null;
    }

    /** @return Closure(): void */
    public function enter(): Closure
    {
        $this->assertOwnership?->__invoke();
        if ($this->quarantined) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable; reconnect verification failed.');
        }
        if ($this->exclusive) {
            throw new PersonalSessionBusy;
        }

        return $this->retain();
    }

    /** Count local native RPC futures separately from music/legacy activity.
     * @return Closure(): void
     */
    public function retainNativeCall(): Closure
    {
        $release = $this->retain();
        $this->nativeCalls++;
        $this->nativeEpoch++;
        $this->lastNativeAt = hrtime(true);
        $released = false;

        return function () use ($release, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            try {
                $release();
            } finally {
                $this->nativeCalls--;
                $this->lastNativeAt = hrtime(true);
            }
        };
    }

    /** Retain the producer, not the HTTP response or browser playback state.
     * @return Closure(): void
     */
    public function retainMusic(): Closure
    {
        $release = $this->retain();
        $this->musicStreams++;
        $this->musicEpoch++;
        $released = false;

        return function () use ($release, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            try {
                $release();
            } finally {
                $this->musicStreams--;
                // Cover gaps between adjacent HTTP Range requests.
                $this->musicUntil = hrtime(true) + 10_000_000_000;
            }
        };
    }

    public function musicPressure(): bool
    {
        return $this->musicStreams > 0 || hrtime(true) < $this->musicUntil;
    }

    public function musicEpoch(): int
    {
        return $this->musicEpoch;
    }

    public function nativeEpoch(): int
    {
        return $this->nativeEpoch;
    }

    public function musicBaselineEligible(): bool
    {
        return ! $this->hasNativeCalls() && ($this->lastNativeAt === 0 || hrtime(true) - $this->lastNativeAt >= 10_000_000_000);
    }

    public function musicLatency(): MusicLatencySignal
    {
        return $this->musicLatency ??= new MusicLatencySignal;
    }

    public function musicWidthCap(): int
    {
        return $this->musicLatency?->cap() ?? 1;
    }

    private function resetAdaptiveEvidence(): void
    {
        $this->musicLatency = null;
        $this->adaptiveWindow = null;
    }

    private function resetAfterRecovery(): void
    {
        $this->musicLatency = null;
        $this->adaptiveWindow?->resetAfterRecovery();
    }

    public function adaptiveWindow(string $route, int $maximum = 4, bool $v2 = false, bool $v3 = false): AdaptivePartWindow
    {
        if ($this->adaptiveRoute !== null && $route !== $this->adaptiveRoute) {
            $this->resetAdaptiveEvidence();
        }
        if ($this->adaptiveWindow === null || $maximum !== $this->adaptiveMaximum || $v2 !== $this->adaptiveV2 || $v3 !== $this->adaptiveV3) {
            $this->adaptiveRoute = $route;
            $this->adaptiveMaximum = $maximum;
            $this->adaptiveV2 = $v2;
            $this->adaptiveV3 = $v3;
            $this->adaptiveWindow = new AdaptivePartWindow($maximum, $v2, $v3);
        }

        return $this->adaptiveWindow;
    }

    public function hasNativeCalls(): bool
    {
        return $this->nativeCalls !== 0;
    }

    /** Retain actual asynchronous work, including work outliving its caller.
     * @return Closure(): void
     */
    public function retain(): Closure
    {
        if ($this->active === 0) {
            $this->fence?->begin();
        }
        $this->active++;
        $released = false;

        return function () use (&$released): void {
            if ($released) {
                return;
            }
            $released = true;
            if (--$this->active === 0) {
                try {
                    $this->fence?->finish($this->inhibited || $this->quarantined);
                } catch (Throwable $error) {
                    // Do not admit another operation after an uncertain disk commit.
                    $this->quarantined = true;
                    $this->inhibitReconnect();
                    throw $error;
                } finally {
                    $this->exclusive = false;
                }
            }
        };
    }

    /**
     * Cross-process recovery is distinct from an in-process reconnect.
     * No activity may enter while the old daemon is being stopped.
     */
    public function recoverDirty(callable $recover): bool
    {
        if ($this->fence === null || $this->active !== 0 || $this->exclusive) {
            return false;
        }
        if ($this->quarantined || $this->inhibited) {
            throw new PersonalSessionBusy;
        }
        $this->assertOwnership?->__invoke();
        $this->exclusive = true;
        $started = false;
        try {
            $recovered = $this->fence->recoverDirty(function () use ($recover, &$started): void {
                $started = true;
                try {
                    $recover();
                    $this->assertOwnership?->__invoke();
                } catch (Throwable $error) {
                    // Unknown shutdown outcome: do not repeat it in this worker.
                    $this->quarantined = true;
                    $this->inhibitReconnect();
                    throw $error;
                }
            });
            if ($recovered) {
                $this->resetAfterRecovery();
            }

            return $recovered;
        } catch (Throwable $error) {
            if ($started) {
                $this->quarantined = true;
                $this->inhibitReconnect();
            }
            throw $error;
        } finally {
            $this->exclusive = false;
        }
    }

    public function quarantine(): void
    {
        $this->quarantined = true;
        $this->inhibitReconnect();
    }

    public function requestReconnect(): void
    {
        $this->pending = true;
    }

    public function recovered(): void
    {
        $this->pending = false;
    }

    /** Unknown legacy RPC outcome cannot be proven idle within this process. */
    public function inhibitReconnect(): void
    {
        $this->inhibited = true;
    }

    public function awaitingDrain(): bool
    {
        return $this->pending && ! $this->inhibited && $this->active !== 0;
    }

    /**
     * A route change needs stronger evidence than a regular reconnect:
     * this process must already own the durable fence, and every producer,
     * native future and legacy operation must be settled.
     */
    public function handoffIfIdle(callable $handoff): bool
    {
        if (! $this->fence?->isOwned() || $this->inhibited || $this->quarantined
            || $this->active !== 0 || $this->exclusive || $this->musicPressure()
            || hrtime(true) < $this->nextRestartAt) {
            return false;
        }
        $this->assertOwnership?->__invoke();
        $release = $this->retain();
        $this->exclusive = true;
        $this->nextRestartAt = hrtime(true) + 30_000_000_000;
        try {
            $handoff();
            $this->assertOwnership?->__invoke();
            $this->resetAdaptiveEvidence();
            $this->recovered();

            return true;
        } catch (Throwable $error) {
            $this->quarantine();
            throw $error;
        } finally {
            $release();
        }
    }

    /** Restart is synchronous from the caller's perspective but may yield. */
    public function reconnectIfIdle(callable $restart): bool
    {
        if (! $this->pending || $this->inhibited || $this->active !== 0 || $this->exclusive || hrtime(true) < $this->nextRestartAt) {
            return false;
        }
        $this->assertOwnership?->__invoke();
        $release = $this->retain();
        $this->exclusive = true;
        $this->nextRestartAt = hrtime(true) + 30_000_000_000;
        try {
            $restart();
            $this->resetAfterRecovery();
            $this->recovered();

            return true;
        } catch (Throwable $error) {
            // A failed restart may have reached the daemon. Do not issue
            // another automatic restart for this session in this worker.
            $this->inhibitReconnect();
            $this->quarantined = true;
            throw $error;
        } finally {
            $release();
        }
    }
}
