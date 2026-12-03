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

    public function __construct(private readonly WorkerHealth $health, private readonly ForwardResumableUploadPart $parts) {}

    public function tick(): void
    {
        if ($this->stoppingAt !== null) {
            return;
        }
        try {
            $limit = max(1, (int) config('telegram.worker.max_concurrent_operations', 4));
            while ($this->stoppingAt === null && $this->activeJobs < $limit) {
                $job = Queue::connection('redis')->pop((string) config('telegram.worker.queue', 'telegram'));
                if ($job === null) {
                    break;
                }
                $this->activeJobs++;
                async(function () use ($job): void {
                    try {
                        $job->fire();
                    } catch (Throwable $error) {
                        $this->health->recordError($error);
                        $job->fail(new \RuntimeException(TelegramErrors::message($error->getMessage())));
                    } finally {
                        $this->activeJobs--;
                    }
                });
            }
            if ($this->stoppingAt === null && ! $this->activePart && $this->activeJobs < $limit && microtime(true) >= $this->nextPartPoll && $this->parts->enabled()) {
                $this->nextPartPoll = microtime(true) + 0.5;
                $claim = $this->parts->claim();
                if ($claim !== null) {
                    $this->activePart = true;
                    $this->activeJobs++;
                    async(function () use ($claim): void {
                        try {
                            $this->parts->forward($claim);
                        } catch (NativeIpcRecoveryRequired $error) {
                            // Stop admission before diagnostics (which may fail).
                            // Do not release the runtime or vendor lock here.
                            $this->recoveryRequested = true;
                            $this->invalidateParts();
                            RoxiEventHandler::$stopRequested = true;
                            $this->health->recordError($error);
                        } catch (Throwable $error) {
                            $this->health->recordError(new \RuntimeException('Native part coordinator failed: '.$error::class));
                        } finally {
                            $this->activeJobs--;
                            $this->activePart = false;
                        }
                    })->ignore();
                }
            }
        } catch (Throwable $error) {
            $this->health->recordError($error);
        }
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
        return $this->stoppingAt !== null && ($this->isDrained()
            || microtime(true) - $this->stoppingAt >= max(1, (int) config('telegram.worker.drain_seconds', 60)));
    }
}
