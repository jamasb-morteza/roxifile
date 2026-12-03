<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use Closure;
use InvalidArgumentException;

/**
 * An absolute monotonic deadline for same-host IPC. Serialize only the
 * expiration, never Amp's closures, subscribers or event-loop watchers.
 * Each process creates its own native timeout with the remaining budget.
 */
final class MadelineProtoTransferDeadline implements Cancellation
{
    private int $expiresAt;

    private TimeoutCancellation $local;

    // Local caller lifetime only; never serialized to the IPC daemon.
    private int $activeIpcCalls = 0;

    private ?DeferredFuture $ipcDrain = null;

    private int $ipcCallSequence = 0;

    /** @var array<int, PersonalSessionActivity> */
    private array $fencedIpcCalls = [];

    /** @return Closure(): void */
    public function retainIpcCall(?PersonalSessionActivity $activity = null): Closure
    {
        if ($this->activeIpcCalls++ === 0) {
            $this->ipcDrain = new DeferredFuture;
        }
        $id = ++$this->ipcCallSequence;
        if ($activity?->isFenced() && $activity->hasNativeCalls()) {
            $this->fencedIpcCalls[$id] = $activity;
        }
        $released = false;

        return function () use ($id, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            unset($this->fencedIpcCalls[$id]);
            if (--$this->activeIpcCalls === 0) {
                $drain = $this->ipcDrain;
                $this->ipcDrain = null;
                $drain?->complete();
            }
        };
    }

    public function hasPendingIpcCalls(): bool
    {
        return $this->activeIpcCalls !== 0;
    }

    public function canQuarantinePendingIpcCalls(): bool
    {
        return $this->activeIpcCalls > 0 && count($this->fencedIpcCalls) === $this->activeIpcCalls;
    }

    /**
     * All outstanding calls must have entered a durable activity fence.
     * Keep the dirty marker even if the late local reply arrives before exit.
     */
    public function quarantinePendingIpcCalls(): bool
    {
        if (! $this->canQuarantinePendingIpcCalls()) {
            return false;
        }
        foreach ($this->fencedIpcCalls as $activity) {
            $activity->quarantine();
        }

        return true;
    }

    /** Wait only for local IPC settlement, never extend the RPC deadline. */
    public function awaitIpcDrain(float $seconds): bool
    {
        $drain = $this->ipcDrain;
        if ($drain === null) {
            return true;
        }
        try {
            $drain->getFuture()->await(new TimeoutCancellation($seconds));
        } catch (CancelledException) {
            return ! $this->hasPendingIpcCalls();
        }

        return ! $this->hasPendingIpcCalls();
    }

    public function __construct(float $seconds)
    {
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('A positive transfer deadline is required.');
        }

        $this->expiresAt = hrtime(true) + (int) ($seconds * 1_000_000_000);
        $this->initialize();
    }

    /** @return array{expires_at: int} */
    public function __serialize(): array
    {
        return ['expires_at' => $this->expiresAt];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (! is_int($data['expires_at'] ?? null) || $data['expires_at'] <= 0) {
            throw new InvalidArgumentException('Invalid transfer deadline.');
        }

        $this->expiresAt = $data['expires_at'];
        $this->initialize();
    }

    public function subscribe(Closure $callback): string
    {
        return $this->local->subscribe($callback);
    }

    public function unsubscribe(string $id): void
    {
        $this->local->unsubscribe($id);
    }

    public function isRequested(): bool
    {
        return hrtime(true) >= $this->expiresAt || $this->local->isRequested();
    }

    public function throwIfRequested(): void
    {
        if (hrtime(true) >= $this->expiresAt) {
            throw new CancelledException(new TimeoutException('Telegram transfer attempt timed out.'));
        }

        $this->local->throwIfRequested();
    }

    public function remainingSeconds(): float
    {
        return max(0, ($this->expiresAt - hrtime(true)) / 1_000_000_000);
    }

    private function initialize(): void
    {
        $this->local = new TimeoutCancellation($this->remainingSeconds(), 'Telegram transfer attempt timed out.');
    }
}
