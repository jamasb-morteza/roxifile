<?php

namespace App\Domains\Telegram\Runtime;

use Closure;
use Throwable;

/** One instance per owner-scoped session, shared by all worker fibers. */
final class PersonalSessionActivity
{
    private int $active = 0;

    private bool $exclusive = false;

    private bool $pending = false;

    private bool $inhibited = false;

    private bool $quarantined = false;

    private int $nextRestartAt = 0;

    /** @return Closure(): void */
    public function enter(): Closure
    {
        if ($this->quarantined) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable; reconnect verification failed.');
        }
        if ($this->exclusive) {
            throw new PersonalSessionBusy;
        }

        return $this->retain();
    }

    /** Retain actual asynchronous work, including work outliving its caller.
     * @return Closure(): void
     */
    public function retain(): Closure
    {
        $this->active++;
        $released = false;

        return function () use (&$released): void {
            if ($released) {
                return;
            }
            $released = true;
            if (--$this->active === 0) {
                $this->exclusive = false;
            }
        };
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
        $this->exclusive = true;
        $release = $this->retain();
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
