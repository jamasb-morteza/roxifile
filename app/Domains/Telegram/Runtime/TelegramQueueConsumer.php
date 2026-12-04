<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Files\Actions\ForwardResumableUploadPart;
use Illuminate\Support\Facades\Queue;
use Throwable;

use function Amp\async;

class TelegramQueueConsumer
{
    private int $activeJobs = 0;

    private ?float $stoppingAt = null;

    private bool $activePart = false;

    private bool $recoveryRequested = false;

    private float $nextPartPoll = 0;

    private bool $preferPart = false;

    private bool $dispatching = false;

    public function __construct(private readonly WorkerHealth $health, private readonly ForwardResumableUploadPart $parts, private readonly WorkerTransferScheduler $scheduler) {}

    public function tick(bool $allowParts = true, ?int $limitOverride = null): void
    {
        if ($this->stoppingAt !== null || $this->dispatching) {
            return;
        }
        $this->dispatching = true;
        try {
            $limit = max(1, $limitOverride ?? (int) config('telegram.worker.max_concurrent_operations', 4));
            $queueEmpty = false;
            $partPolled = false;
            while ($this->stoppingAt === null && $this->activeJobs < $limit) {
                // A bridge upload needs a queue consumer to drain its pipe.
                // With a single coordinator slot, never choose a part first
                // while such a session is waiting and queue work exists.
                $partFirst = $this->preferPart && ! ($limit === 1 && $this->scheduler->hasBridgeUpload() && ! $queueEmpty);
                $started = false;
                foreach ($partFirst ? ['part', 'queue'] : ['queue', 'part'] as $kind) {
                    if ($kind === 'part') {
                        if ($allowParts && ! $partPolled && ! $this->activePart && microtime(true) >= $this->nextPartPoll && $this->parts->enabled()) {
                            $partPolled = true;
                            $started = $this->startPart();
                            if ($started) {
                                $this->preferPart = false;
                            }
                        }
                    } elseif (! $queueEmpty) {
                        $started = $this->startJob();
                        if ($started) {
                            $this->preferPart = true;
                        } else {
                            $queueEmpty = true;
                        }
                    }
                    if ($started || $this->stoppingAt !== null) {
                        break;
                    }
                }
                if (! $started) {
                    break;
                }
            }
        } catch (Throwable $error) {
            $this->health->recordError($error);
        } finally {
            $this->dispatching = false;
        }
    }

    private function startJob(): bool
    {
        $release = $this->scheduler->acquireQueue();
        if ($release === null) {
            return false;
        }
        try {
            $job = Queue::connection('redis')->pop((string) config('telegram.worker.queue', 'telegram'));
        } catch (Throwable $error) {
            $release();
            throw $error;
        }
        if ($job === null) {
            $release();

            return false;
        }
        $this->activeJobs++;
        async(function () use ($job, $release): void {
            try {
                $job->fire();
            } catch (Throwable $error) {
                $this->health->recordError($error);
                $job->fail(new \RuntimeException(TelegramErrors::message($error->getMessage())));
            } finally {
                $this->activeJobs--;
                $release();
            }
        })->ignore();

        return true;
    }

    private function startPart(): bool
    {
        $reservation = $this->scheduler->acquireTus();
        if ($reservation === null) {
            return false;
        }
        $release = $reservation['release'];
        $this->nextPartPoll = microtime(true) + 0.5;
        try {
            $claim = $this->parts->claim($reservation['width']);
        } catch (Throwable $error) {
            $release();
            throw $error;
        }
        if ($claim === null) {
            $release();

            return false;
        }
        $this->activePart = true;
        $this->activeJobs++;
        async(function () use ($claim, $release): void {
            try {
                $this->parts->forward($claim);
            } catch (NativeIpcRecoveryRequired $error) {
                $this->recoveryRequested = true;
                $this->invalidateParts();
                RoxiEventHandler::$stopRequested = true;
                $this->health->recordError($error);
            } catch (Throwable $error) {
                $this->health->recordError(new \RuntimeException('Native part coordinator failed: '.$error::class));
            } finally {
                $this->activeJobs--;
                $this->activePart = false;
                $release();
            }
        })->ignore();

        return true;
    }

    public function invalidateParts(): void
    {
        $this->parts->invalidate();
        $this->stop();
    }

    public function stop(): void
    {
        $this->stoppingAt ??= microtime(true);
    }

    public function recoveryRequested(): bool
    {
        return $this->recoveryRequested;
    }

    public function isStopping(): bool
    {
        return $this->stoppingAt !== null;
    }

    public function isDrained(): bool
    {
        return $this->activeJobs === 0;
    }

    public function shouldExit(): bool
    {
        return $this->stoppingAt !== null && (($this->isDrained() && $this->scheduler->isIdle())
            || microtime(true) - $this->stoppingAt >= max(1, (int) config('telegram.worker.drain_seconds', 60)));
    }
}
