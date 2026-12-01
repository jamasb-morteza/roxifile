<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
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
