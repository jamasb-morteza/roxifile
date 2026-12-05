<?php

namespace App\Console\Commands;

use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramRecoverOperationsCommand extends Command
{
    protected $signature = 'telegram:recover-operations';

    protected $description = 'Recover abandoned operations without repeating an upload with an unknown outcome';

    public function handle(): int
    {
        $enqueueFailures = 0;
        FileOperation::query()->whereIn('status', ['pending', 'retrying', 'processing', 'uploading', 'downloading'])
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))
            ->eachById(function (FileOperation $candidate) use (&$enqueueFailures): void {
                $dispatch = DB::transaction(function () use ($candidate): bool {
                    $operation = FileOperation::query()->lockForUpdate()->findOrFail($candidate->id);

                    if (! in_array($operation->status->value, ['pending', 'retrying', 'processing', 'uploading', 'downloading'], true)) {
                        return false;
                    }
                    if ($operation->updated_at?->gt(now()->subMinutes(2))
                        || $operation->lease_expires_at?->isFuture()
                        || $operation->available_at?->isFuture()) {
                        return false;
                    }

                    $uncertain = in_array($operation->operation, [FileOperationType::Upload, FileOperationType::Copy], true)
                        && ! empty($operation->metadata['send_started_at'])
                        && empty($operation->metadata['upload_result']);
                    $metadata = $operation->metadata ?? [];
                    $retirement = $metadata['storage_retirement'] ?? [];
                    $uncertainRetirement = $operation->operation === FileOperationType::Delete && isset($retirement['remote_delete_started_at'])
                        && (! ($retirement['review_requested'] ?? false)
                            || (int) ($retirement['review_attempts'] ?? 0) >= min(3, max(1, (int) ($retirement['review_limit'] ?? 1))));
                    if ($uncertainRetirement) {
                        unset($retirement['review_requested']);
                        $retirement['observation'] = 'inconclusive';
                        $metadata['storage_retirement'] = $retirement;
                    }
                    $operation->forceFill([
                        'status' => $uncertain || $uncertainRetirement ? FileOperationStatus::NeedsReview : FileOperationStatus::Pending,
                        'metadata' => $metadata,
                        'lease_token' => null,
                        'lease_expires_at' => null,
                        'error' => $uncertainRetirement ? 'Telegram may have deleted the retired source. Verify the remote outcome before retrying.' : ($uncertain ? 'Telegram may have received this upload. Review it before retrying.' : null),
                    ])->save();
                    $operation->touch();

                    return ! $uncertain && ! $uncertainRetirement;
                });

                if ($dispatch) {
                    try {
                        TelegramOperationJob::dispatch($candidate->id);
                    } catch (Throwable $error) {
                        // The committed operation remains the source of truth.
                        // Continue retiring uncertain sends even if Redis is down.
                        $enqueueFailures++;
                        Log::warning('Abandoned Telegram operation could not be queued.', [
                            'operation_id' => $candidate->id,
                            'exception_type' => $error::class,
                        ]);
                    }
                }
            });

        $this->info('Abandoned operations inspected.');

        if ($enqueueFailures > 0) {
            $this->warn('Some operations could not be queued; the next recovery sweep will retry them.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
