<?php

namespace App\Domains\Telegram\Runtime;

use Closure;
use Throwable;

/** One instance per owner-scoped session, shared by all worker fibers. */
final class PersonalSessionActivity
{
    private int $active = 0;

    private int $nativeCalls = 0;

    private bool $exclusive = false;

    private bool $pending = false;

    private bool $inhibited = false;

    private bool $quarantined = false;

    private int $nextRestartAt = 0;

    /** @param (Closure(): void)|null $assertOwnership */
    public function __construct(private readonly ?PersonalSessionFence $fence = null, private readonly ?Closure $assertOwnership = null) {}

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
            }
        };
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
            return $this->fence->recoverDirty(function () use ($recover, &$started): void {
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
