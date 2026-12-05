<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Enums\FileType;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Files\Services\ResumableForwardCapacity;
use App\Domains\Files\Services\ResumablePartLedger;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Data\RetryDecision;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\ErrorClassifier;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\MediaDcPinConflict;
use App\Domains\Telegram\Runtime\MediaDcPolicy;
use App\Domains\Telegram\Runtime\NativeIpcRecoveryRequired;
use App\Domains\Telegram\Runtime\PartTiming;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use danog\DialogId\DialogId;
use danog\MadelineProto\FileRedirect;
use danog\MadelineProto\RPCErrorException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One bounded RPC per turn. Durable DB polling replaces per-PATCH jobs.
 * No transaction crosses a network yield. Only acknowledged bytes advance
 * the cursor; publication is deliberately outside this action.
 */
final class ForwardResumableUploadPart
{
    private bool $invalidated = false;

    public function invalidate(): void
    {
        $this->invalidated = true;
    }

    public function __construct(private readonly ManageResumableUpload $ingress, private readonly MadelineProtoPartTransport $transport, private readonly ResumablePartLedger $ledger, private readonly ResumableForwardCapacity $capacity) {}

    public function enabled(): bool
    {
        return ! $this->invalidated && config('resumable-upload.enabled') && config('resumable-upload.forward_enabled')
            && (config('resumable-upload.allow_encrypted') || config('resumable-upload.allow_plaintext'));
    }

    /** @return array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool}|null */
    public function claim(?int $workerWidth = null): ?array
    {
        if (! $this->enabled() || ($workerWidth !== null && $workerWidth < 1)) {
            return null;
        }

        return DB::transaction(function () use ($workerWidth): ?array {
            $capacity = $this->capacity->lockAndSnapshot();
            if ($capacity['remaining'] === 0) {
                return null;
            }
            $part = PipelinedUploadSpool::PART_BYTES;
            $now = now();
            $cutoff = $now->copy()->subSeconds($this->generationAge());
            $publicationEnabled = (bool) config('resumable-upload.publication_enabled');
            $query = ResumableUpload::query()
                ->where(fn ($q) => $q->whereNull('telegram_lease_expires_at')->orWhere('telegram_lease_expires_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('telegram_available_at')->orWhere('telegram_available_at', '<=', $now))
                ->where(function ($eligible) use ($part, $now, $cutoff, $publicationEnabled): void {
                    $eligible->where(function ($forward) use ($part, $now, $cutoff): void {
                        $forward->whereIn('state', ['receiving', 'received'])->where('expires_at', '>', $now)
                            ->whereNull('publication_started_at')
                            ->where(function ($q) use ($part, $cutoff): void {
                                $q->where(function ($active) use ($part): void {
                                    $active->whereIn('telegram_state', ['waiting', 'retrying', 'forwarding'])
                                        ->whereColumn('telegram_acked_bytes', '<', 'length')
                                        ->where(fn ($ready) => $ready->whereRaw('"offset" - telegram_acked_bytes >= ?', [$part])
                                            ->orWhere(fn ($final) => $final->where('state', 'received')->whereColumn('offset', 'length')));
                                })->orWhere(function ($expired) use ($cutoff): void {
                                    $expired->whereIn('telegram_state', ['parts_ready', 'forwarding', 'retrying'])->where('state', 'received')
                                        ->whereColumn('offset', 'length')->whereColumn('telegram_acked_bytes', 'length')
                                        ->where(fn ($due) => $due->where('telegram_started_at', '<=', $cutoff)->orWhereNotNull('telegram_recovery_reason'));
                                });
                            });
                    });
                    if ($publicationEnabled) {
                        $eligible->orWhere(function ($publish) use ($now): void {
                            $publish->where('state', 'received')->whereColumn('offset', 'length')
                                ->whereColumn('telegram_acked_bytes', 'length')->whereNull('publication_file_id')
                                ->whereIn('telegram_state', ['parts_ready', 'finalizing', 'reconciling'])
                                ->where(fn ($q) => $q->where('expires_at', '>', $now)->orWhereNotNull('publication_started_at'));
                        });
                    }
                });
            $blocked = array_keys(array_filter($capacity['used'], fn (int $slots): bool => $slots >= $capacity['account_limit']));
            if ($blocked !== []) {
                $query->whereNotIn('telegram_account_id', $blocked);
            }
            if (! config('resumable-upload.allow_plaintext')) {
                $query->where('encryption_mode', '!=', 'none');
            }
            if (! config('resumable-upload.allow_encrypted')) {
                $query->where('encryption_mode', 'none');
            }
            // Persist dispatch order separately from updated_at (PATCH/ACK
            // writes must not reset scheduling priority). New ingress joins the tail.
            $query->orderByRaw('(SELECT COALESCE(MAX(served.telegram_dispatch_order), 0) FROM resumable_uploads AS served WHERE served.user_id = resumable_uploads.user_id)')
                ->orderBy('telegram_claim_order')->orderBy('updated_at')->orderBy('id');
            $routeHealth = app(TransferRouteHealth::class);
            $scope = null;
            $upload = null;
            // Do not claim or increment attempts for an open route. Skip
            // blocked accounts for this bounded selection pass; re-evaluate
            // configured route on the next poll (including proxy edits).
            for ($scan = 0; $scan < 32; $scan++) {
                $candidate = (clone $query)->lockForUpdate()->first();
                if ($candidate === null) {
                    break;
                }
                $repairCandidate = $candidate->telegram_state === 'parts_ready' && $candidate->publication_started_at === null
                    && ($candidate->telegram_started_at?->lte($cutoff) || $candidate->telegram_recovery_reason !== null);
                $temporary = ! ($publicationEnabled && ! $repairCandidate && in_array($candidate->telegram_state, ['parts_ready', 'finalizing', 'reconciling'], true));
                $scope = app(AdaptiveWorkerCapacity::class)->adaptive()
                    ? $routeHealth->personalAdmissionScope(TelegramConnection::query()->find($candidate->telegram_connection_id), $temporary) : null;
                if ($routeHealth->allows($scope)) {
                    $upload = $candidate;
                    break;
                }
                $query->where('telegram_account_id', '!=', $candidate->telegram_account_id);
            }
            if ($upload === null) {
                return null;
            }
            $available = $this->capacity->availableFor($capacity, $upload->telegram_account_id);
            if ($available < 1) {
                return null;
            }
            // Preserve the existing priority of generation repair over
            // initial publication for a fully ACKed but expired generation.
            $repair = $upload->telegram_state === 'parts_ready' && $upload->publication_started_at === null
                && ($upload->telegram_started_at?->lte($cutoff) || $upload->telegram_recovery_reason !== null);
            if ($publicationEnabled && ! $repair && in_array($upload->telegram_state, ['parts_ready', 'finalizing', 'reconciling'], true)) {
                return $this->claimPublication($upload, $capacity);
            }
            if ($upload->telegram_attempts >= $this->maxAttempts()) {
                $upload->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'attempts_exhausted',
                    'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();

                return null;
            }
            $width = min($this->configuredWidth(), $available, $workerWidth ?? PHP_INT_MAX);
            if ($routeHealth->recovering($scope)) {
                $width = 1;
            }
            // Start the monotonic attempt budget at claim time, not when
            // the consumer fiber eventually starts. The DB lease includes
            // a separate grace period for IPC cancellation and fencing.
            $deadline = new MadelineProtoTransferDeadline($this->timeout());
            $token = (string) Str::uuid();
            $upload->forceFill(['telegram_state' => 'forwarding', 'telegram_lease_token' => $token,
                'telegram_lease_expires_at' => now()->addSeconds($this->timeout() + 30),
                'telegram_lease_slots' => $width, 'telegram_claim_order' => ($order = $this->capacity->nextOrder($capacity['sequence'])),
                'telegram_dispatch_order' => $order,
                'telegram_attempts' => $upload->telegram_attempts + 1])->save();

            return ['id' => $upload->id, 'owner_id' => (int) $upload->user_id, 'token' => $token, 'deadline' => $deadline];
        });
    }

    private function configuredWidth(): int
    {
        return max(1, min(8, (int) config('resumable-upload.parallel_parts', 1)));
    }

    /** @param array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool} $claim */
    public function forward(array $claim): void
    {
        if ($claim['publication'] ?? false) {
            $this->forwardPublication($claim);

            return;
        }
        $deadline = $claim['deadline'];
        $timing = PartTiming::make();
        $successful = false;
        $scope = null;
        try {
            $deadline->throwIfRequested();
            [$connection, $windowMode, $reservedWidth] = $timing->measure('initial_authorization', fn () => $this->withOwned($claim,
                fn (ResumableUpload $upload, TelegramConnection $connection): array => [$connection, $upload->telegram_window_mode, $upload->telegram_lease_slots]));
            $scope = app(AdaptiveWorkerCapacity::class)->adaptive() ? app(TransferRouteHealth::class)->scope($connection) : null;
            $width = max(1, min($this->configuredWidth(), $reservedWidth));
            if ($windowMode || $width > 1) {
                $timing->measure('window_total', fn () => $this->forwardWindow($claim, $connection, $width));
                $successful = true;

                return;
            }
            $result = $timing->measure('transport_total', fn () => $this->transport->send($connection, function (int $self, int $dc, string $route) use ($claim, $deadline): array {
                $deadline->throwIfRequested();

                return $this->withOwned($claim, function (ResumableUpload $upload) use ($self, $dc, $route): array {
                    $this->prepareGeneration($upload, $self, $dc, $route);
                    $part = PipelinedUploadSpool::PART_BYTES;
                    $offset = $upload->telegram_acked_bytes;
                    $length = min($part, $upload->length - $offset);
                    $index = intdiv($offset, $part);
                    if ($offset % $part !== 0 || count($upload->telegram_part_digests ?? []) !== $index
                        || $length <= 0 || $offset + $length > $upload->offset) {
                        throw new RuntimeException('Invalid part checkpoint.');
                    }
                    $bytes = $this->ingress->committedPart($upload, $offset, $length);
                    $digest = hash('sha256', $bytes);
                    if ($upload->telegram_pending_digest !== null && ! hash_equals($upload->telegram_pending_digest, $digest)) {
                        throw new RuntimeException('Pending part bytes changed.');
                    }
                    $sourceDigests = $upload->telegram_source_digests ?? [];
                    if (isset($sourceDigests[$index]) && ! hash_equals($sourceDigests[$index], $digest)) {
                        throw new RuntimeException('Previously committed source part changed.');
                    }
                    if ($index > count($sourceDigests)) {
                        throw new RuntimeException('Source digest checkpoint gap.');
                    }
                    $sourceDigests[$index] = $digest;
                    // Commit source digest and pending identity before the RPC.
                    $upload->forceFill(['telegram_pending_digest' => $digest, 'telegram_source_digests' => $sourceDigests])->save();
                    $args = ['file_id' => $upload->telegram_file_id, 'file_part' => $index, 'bytes' => $bytes];
                    $big = $upload->length > 10 * 1024 * 1024;
                    if ($big) {
                        $args['file_total_parts'] = intdiv($upload->length - 1, $part) + 1;
                    }

                    return ['method' => $big ? 'upload.saveBigFilePart' : 'upload.saveFilePart', 'args' => $args, 'dc' => $upload->telegram_dc];
                });
            }, $deadline));
            if ($result !== true) {
                throw new RuntimeException('Telegram part temporarily unavailable.');
            }
            $deadline->throwIfRequested();
            $ackBytes = $timing->measure('ack_checkpoint', fn () => $this->withOwned($claim, function (ResumableUpload $upload): int {
                $offset = $upload->telegram_acked_bytes;
                $length = min(PipelinedUploadSpool::PART_BYTES, $upload->length - $offset);
                $digest = $upload->telegram_pending_digest;
                if ($digest === null || $length <= 0 || $offset + $length > $upload->offset
                    || ! hash_equals($digest, hash('sha256', $this->ingress->committedPart($upload, $offset, $length)))) {
                    throw new RuntimeException('Acknowledged part checkpoint mismatch.');
                }
                $digests = $upload->telegram_part_digests ?? [];
                $digests[] = $digest;
                $next = $offset + $length;
                $upload->forceFill(['telegram_acked_bytes' => $next, 'telegram_part_digests' => $digests,
                    'telegram_state' => $next === $upload->length ? 'parts_ready' : 'waiting',
                    'telegram_pending_digest' => null, 'telegram_attempts' => 0, 'telegram_error' => null,
                    'telegram_available_at' => null, 'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();

                return $length;
            }));
            app(TransferMeasurement::class)->bytes('upload', $ackBytes);
            $successful = true;
        } catch (Throwable $error) {
            $error = $this->applyMediaDcPin($error);
            $redirect = $error instanceof FileRedirect && $this->validDc($error->dc) ? $error->dc : null;
            // Do not classify malformed part counts, auth failures, or
            // arbitrary RPC errors as expiration.
            $missing = $error instanceof RPCErrorException && preg_match('/^FILE_PART_[0-9]+_MISSING$/D', $error->rpc) === 1;
            $recovery = $redirect !== null ? 'route_redirected' : ($missing ? 'part_missing' : null);
            $decision = $recovery !== null
                ? new RetryDecision(retryable: true, delaySeconds: 5, kind: $recovery)
                : ($error instanceof RuntimeException && $error->getMessage() === 'Telegram generation restart budget exhausted.'
                    ? new RetryDecision(retryable: false, delaySeconds: null, kind: 'generation_exhausted')
                    : ($error instanceof RuntimeException && $error->getMessage() === 'Telegram part attempt budget exhausted.'
                        ? new RetryDecision(retryable: false, delaySeconds: null, kind: 'attempts_exhausted')
                        : ErrorClassifier::classify($error)));
            if (isset($connection) && $connection->method === TelegramMethod::Personal && app(TransferRouteHealth::class)->personalHandoffEnabled()) {
                $scope = app(TransferRouteHealth::class)->scope($connection);
            }
            // Report the observed fault while the IPC operation drains.
            // Admission may defer other work, but the active lease and native
            // session fence must remain intact until settlement or quarantine.
            $this->recordTransportFailure($claim, $error, $decision->kind, $scope);
            if (! $this->drainIpcBeforeRelease($claim)) {
                return;
            }
            DB::transaction(function () use ($claim, $decision, $recovery, $redirect, $error): void {
                $upload = ResumableUpload::query()->whereKey($claim['id'])->where('telegram_lease_token', $claim['token'])
                    ->where('telegram_lease_expires_at', '>', now())->lockForUpdate()->first();
                if ($upload === null || $upload->telegram_lease_expires_at->lte(now())) {
                    return;
                }
                if ($this->invalidated) {
                    return;
                }
                // Waiting for same-session activity is not a network attempt.
                // The claim is fenced, so refund only the increment made by it.
                $deferred = $error instanceof PersonalSessionBusy;
                if ($deferred) {
                    $upload->telegram_attempts = max(0, $upload->telegram_attempts - 1);
                }
                $retry = $upload->state !== 'retiring' && $decision->retryable && $upload->telegram_attempts < $this->maxAttempts();
                $kind = $decision->kind;
                if ($recovery !== null) {
                    if ($upload->telegram_file_id === null || $upload->telegram_generation > $this->maxRestarts()) {
                        $retry = false;
                        $kind = 'generation_exhausted';
                    } elseif ($retry) {
                        $upload->forceFill(['telegram_recovery_reason' => $recovery, 'telegram_redirect_dc' => $redirect]);
                    }
                }
                $delay = $deferred ? 5 : max(5 * 2 ** min(6, max(0, $upload->telegram_attempts - 1)), $decision->delaySeconds ?? 0);
                $upload->forceFill(['telegram_state' => $retry ? 'retrying' : 'failed', 'telegram_error' => $kind,
                    'telegram_available_at' => $retry ? now()->addSeconds($delay) : null,
                    'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
            });
        } finally {
            if ($successful) {
                if (isset($connection) && $connection->method === TelegramMethod::Personal && app(TransferRouteHealth::class)->personalHandoffEnabled()) {
                    $scope = app(TransferRouteHealth::class)->scope($connection);
                }
                app(TransferRouteHealth::class)->success($scope);
            }
            $timing->report('coordinator', $successful);
        }
    }

    /**
     * One parent lease owns the bounded window, including all RPC fibers.
     * Each successful ACK is committed independently; the existing cursor is
     * advanced only over a contiguous prefix. No SQL transaction crosses IO.
     */
    private function forwardWindow(array $claim, TelegramConnection $connection, int $width): void
    {
        $deadline = $claim['deadline'];
        $result = $this->transport->sendWindow($connection, function (int $self, int $dc, string $route, callable $rpc, ?PersonalSessionActivity $activity = null) use ($claim, $deadline, $width): bool {
            $deadline->throwIfRequested();
            $v2 = (bool) config('resumable-upload.music_latency_adaptive_enabled');
            $v3 = $v2 && (bool) config('resumable-upload.music_resilient_adaptive_enabled');
            $policy = config('resumable-upload.music_aware_adaptive_enabled') ? $activity?->adaptiveWindow($route, min(4, $this->configuredWidth()), $v2, $v3) : null;
            $musicCap = $v2 ? ($activity?->musicWidthCap() ?? 1) : 1;
            $width = $policy?->admit($width, $activity->musicPressure(), $musicCap) ?? $width;
            $musicEpoch = $policy !== null ? $activity->musicEpoch() : 0;
            $started = hrtime(true);
            $maxRpcSeconds = 0.0;
            $ackBytes = 0;
            $requests = $this->withOwned($claim, function (ResumableUpload $upload) use ($self, $dc, $route, $width): array {
                $this->prepareGeneration($upload, $self, $dc, $route);

                return $this->ledger->prepare($upload, $width, $this->maxAttempts());
            });
            $futures = [];
            foreach ($requests as $request) {
                $futures[] = \Amp\async(function () use ($claim, $request, $deadline, $rpc, &$maxRpcSeconds, &$ackBytes): void {
                    $deadline->throwIfRequested();
                    // Recheck the parent lease and destination immediately
                    // before dispatch, including cancellation/revocation.
                    $this->withOwned($claim, function (ResumableUpload $upload) use ($request): void {
                        if ($upload->telegram_generation !== $request['generation'] || $upload->telegram_file_id !== $request['file_id']
                            || $upload->telegram_dc !== $request['dc']) {
                            throw new RuntimeException('Parallel generation changed.');
                        }
                    });
                    $rpcStarted = hrtime(true);
                    try {
                        if ($rpc($request['method'], $request['args'], $request['dc']) !== true) {
                            throw new RuntimeException('Telegram part temporarily unavailable.');
                        }
                    } finally {
                        $maxRpcSeconds = max($maxRpcSeconds, (hrtime(true) - $rpcStarted) / 1e9);
                    }
                    $deadline->throwIfRequested();
                    $this->withOwned($claim, fn (ResumableUpload $upload) => $this->ledger->acknowledge($upload, $request));
                    $ackBytes += strlen($request['args']['bytes']);
                    app(TransferMeasurement::class)->bytes('upload', strlen($request['args']['bytes']));
                });
            }
            // Never use fail-fast await: retain ownership until every
            // in-flight RPC has settled, even after an individual failure.
            [$errors] = \Amp\Future\awaitAll($futures);
            if ($policy !== null) {
                $elapsed = (hrtime(true) - $started) / 1e9;
                $music = $activity->musicPressure() || $activity->musicEpoch() !== $musicEpoch;
                $nextMusicCap = $v2 ? $activity->musicWidthCap() : 1;
                $policy->observe($width, count($requests), $ackBytes, $ackBytes === count($requests) * PipelinedUploadSpool::PART_BYTES,
                    $elapsed, $maxRpcSeconds, $errors === [], $music, $nextMusicCap);
                if (config('resumable-upload.profile_parts')) {
                    try {
                        Log::debug('TUS adaptive window', [
                            'width' => $width, 'parts' => count($requests), 'ack_bytes' => $ackBytes,
                            'elapsed_ms' => round($elapsed * 1000, 3), 'max_rpc_ms' => round($maxRpcSeconds * 1000, 3),
                            'music_pressure' => $music, 'success' => $errors === [],
                            'policy_version' => $v3 ? 3 : ($v2 ? 2 : 1), 'music_cap_at_admission' => $musicCap,
                            'music_cap_next' => $nextMusicCap,
                            'next_width' => (clone $policy)->admit(min(4, $this->configuredWidth()), $activity->musicPressure(), $nextMusicCap),
                        ]);
                    } catch (Throwable) {
                        // Diagnostics must not change the durable result.
                    }
                }
            }
            if ($errors !== []) {
                // Prefer permanent security/integrity errors; otherwise
                // preserve the largest required backoff across this window.
                $selected = null;
                $delay = -1;
                $recovery = null;
                $redirectTarget = null;
                foreach ($errors as $error) {
                    if ($error instanceof FileRedirect && $this->validDc($error->dc)) {
                        if ($redirectTarget !== null && $redirectTarget !== $error->dc) {
                            throw new RuntimeException('Conflicting Telegram part redirects.');
                        }
                        $redirectTarget = $error->dc;
                        $recovery = $error;

                        continue;
                    }
                    if ($error instanceof RPCErrorException && preg_match('/^FILE_PART_[0-9]+_MISSING$/D', $error->rpc) === 1) {
                        $recovery ??= $error;

                        continue;
                    }
                    $decision = ErrorClassifier::classify($error);
                    if (! $decision->retryable) {
                        throw $error;
                    }
                    if (($decision->delaySeconds ?? 0) > $delay) {
                        $selected = $error;
                        $delay = $decision->delaySeconds ?? 0;
                    }
                }
                // Respect a rate-limit delay before any generation replay.
                // A later attempt will rediscover the redirect if necessary.
                if ($recovery !== null && $delay <= 5) {
                    throw $recovery;
                }
                throw $selected ?? reset($errors);
            }

            return true;
        }, $deadline);
        if (! $result) {
            throw new RuntimeException('Telegram part temporarily unavailable.');
        }
        $deadline->throwIfRequested();
        $this->withOwned($claim, function (ResumableUpload $upload): void {
            $upload->forceFill(['telegram_state' => $upload->telegram_acked_bytes === $upload->length ? 'parts_ready' : 'waiting',
                'telegram_attempts' => 0, 'telegram_error' => null, 'telegram_available_at' => null,
                'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
        });
    }

    /** @return array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication: bool}|null */
    private function claimPublication(ResumableUpload $upload, array $capacity): ?array
    {
        if ($upload->publication_attempts >= $this->maxAttempts()) {
            $upload->forceFill(['telegram_state' => $upload->publication_started_at === null ? 'failed' : 'needs_review',
                'telegram_error' => 'publication_attempts_exhausted', 'telegram_lease_token' => null,
                'telegram_lease_expires_at' => null])->save();

            return null;
        }
        $token = (string) Str::uuid();
        $deadline = new MadelineProtoTransferDeadline($this->timeout());
        $upload->forceFill(['telegram_state' => $upload->publication_started_at === null ? 'finalizing' : 'reconciling',
            'publication_random_id' => $upload->publication_random_id ?? random_int(1, PHP_INT_MAX),
            'publication_attempts' => $upload->publication_attempts + 1,
            'telegram_lease_token' => $token, 'telegram_lease_expires_at' => now()->addSeconds($this->timeout() + 30),
            'telegram_lease_slots' => 1, 'telegram_claim_order' => ($order = $this->capacity->nextOrder($capacity['sequence'])),
            'telegram_dispatch_order' => $order])->save();

        return ['id' => $upload->id, 'owner_id' => (int) $upload->user_id, 'token' => $token, 'deadline' => $deadline, 'publication' => true];
    }

    /** @param array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool} $claim */
    private function forwardPublication(array $claim): void
    {
        $deadline = $claim['deadline'];
        $scope = null;
        try {
            $deadline->throwIfRequested();
            $connection = $this->withOwned($claim, fn (ResumableUpload $upload, TelegramConnection $connection) => $connection);
            $scope = app(AdaptiveWorkerCapacity::class)->adaptive() ? app(TransferRouteHealth::class)->scope($connection) : null;
            $result = $this->transport->publication($connection, function (int $self, int $dc, string $route, callable $rpc) use ($claim, $deadline): bool {
                $prepared = $this->withOwned($claim, function (ResumableUpload $upload, TelegramConnection $connection) use ($self, $dc, $route, $deadline): array {
                    $deadline->throwIfRequested();
                    if (! config('resumable-upload.publication_enabled') || $upload->telegram_self_id !== $self
                        || $upload->publication_random_id === null || $upload->publication_file_id !== null) {
                        throw new RuntimeException('Publication identity or authorization changed.');
                    }
                    $peer = $connection->method === TelegramMethod::Personal ? ['_' => 'inputPeerSelf'] : $upload->telegram_chat_id;
                    $caption = 'RoxiFile transfer: '.$upload->id;
                    if ($upload->publication_started_at !== null) {
                        return ['reconcile' => true, 'peer' => $peer, 'caption' => $caption, 'candidate_id' => $upload->publication_candidate_message_id, 'chat_id' => $upload->telegram_chat_id];
                    }
                    if ($upload->telegram_file_id === null || $upload->telegram_dc === null || $upload->telegram_started_at === null) {
                        throw new RuntimeException('Missing publication generation.');
                    }
                    if (($upload->telegram_authorized_media_dc ?? $upload->telegram_dc) !== $dc
                        || $upload->telegram_route !== $route || $upload->telegram_started_at->lte(now()->subSeconds($this->generationAge()))) {
                        throw new RuntimeException('Publication generation requires recovery.');
                    }
                    $source = $this->ingress->verifyPublicationSource($upload);
                    $parts = intdiv($upload->length - 1, PipelinedUploadSpool::PART_BYTES) + 1;
                    $big = $upload->length > 10 * 1024 * 1024;
                    $file = ['_' => $big ? 'inputFileBig' : 'inputFile', 'id' => $upload->telegram_file_id,
                        'parts' => $parts, 'name' => $upload->filename];
                    if (! $big) {
                        $file['md5_checksum'] = $source['md5'];
                    }

                    return ['reconcile' => false, 'peer' => $peer, 'caption' => $caption, 'dc' => abs($upload->telegram_dc),
                        'mime' => $source['mime'], 'generation' => $upload->telegram_generation, 'file_id' => $upload->telegram_file_id,
                        'length' => $upload->length, 'filename' => $upload->filename, 'random_id' => $upload->publication_random_id,
                        'media' => ['_' => 'inputMediaUploadedDocument', 'file' => $file, 'mime_type' => $source['mime'],
                            'force_file' => true, 'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $upload->filename]]]];
                });
                if ($prepared['reconcile']) {
                    $response = $prepared['candidate_id'] === null ? [] : $this->lookupPublicationMessage($rpc, $prepared['chat_id'], $prepared['candidate_id'], abs($dc));
                    $matches = $this->withOwned($claim, fn (ResumableUpload $upload) => $this->confirmedMessageIds($upload, $response));
                    if ($matches === []) {
                        $response = $rpc('messages.search', ['peer' => $prepared['peer'], 'q' => $prepared['caption'],
                            'filter' => ['_' => 'inputMessagesFilterEmpty'], 'limit' => 100], abs($dc));
                        $matches = $this->withOwned($claim, fn (ResumableUpload $upload) => $this->confirmedMessageIds($upload, $response));
                        if ($matches === []) {
                            // Search indexing/tokenization is not a delivery
                            // guarantee (notably Saved Messages). Inspect a
                            // bounded recent history of the same destination.
                            $response = $rpc('messages.getHistory', ['peer' => $prepared['peer'], 'limit' => 100], abs($dc));
                        }
                    }
                } else {
                    // uploadMedia creates a document reference, not a chat message.
                    // A missing part/redirect here is safe to recover before send.
                    $media = $rpc('messages.uploadMedia', ['peer' => $prepared['peer'], 'media' => $prepared['media']], $prepared['dc']);
                    $document = is_array($media) && ($media['_'] ?? null) === 'messageMediaDocument' ? ($media['document'] ?? null) : null;
                    if (! is_array($document) || ($document['_'] ?? null) !== 'document' || ! is_int($document['id'] ?? null)
                        || $document['id'] === 0 || ! is_int($document['access_hash'] ?? null)
                        || ! isset($document['file_reference']) || ($document['size'] ?? null) !== $prepared['length']) {
                        throw new RuntimeException('Telegram document preflight not confirmed.');
                    }
                    $policy = MediaDcPolicy::configured();
                    if ($policy->mode !== 'auto') {
                        // uploadMedia is not FILE_RELATED: the vendor may follow
                        // a server migration internally. Check the actual
                        // document DC before committing the send marker.
                        $documentDc = $document['dc_id'] ?? null;
                        if (! is_int($documentDc) || $documentDc < 1 || $documentDc > 5) {
                            throw new RuntimeException('Telegram document media DC not confirmed.');
                        }
                        $policy->check(-$documentDc, $dc);
                        if ($policy->mode === 'preferred' && $documentDc !== $prepared['dc']) {
                            // A vendor-internal migration during uploadMedia must
                            // not publish a document on an uncheckpointed route.
                            throw new FileRedirect(-$documentDc);
                        }
                    }
                    $deadline->throwIfRequested();
                    // Durable point of no return. A crash after this commit
                    // never results in a second application sendMedia call.
                    $this->withOwned($claim, function (ResumableUpload $upload) use ($prepared, $document, $deadline): void {
                        $deadline->throwIfRequested();
                        if (! config('resumable-upload.publication_enabled') || $upload->publication_started_at !== null
                            || $upload->telegram_generation !== $prepared['generation'] || $upload->telegram_file_id !== $prepared['file_id']
                            || $upload->publication_random_id !== $prepared['random_id']) {
                            throw new RuntimeException('Publication checkpoint changed.');
                        }
                        $upload->forceFill(['publication_started_at' => now(), 'publication_document_id' => $document['id'],
                            'publication_mime' => $prepared['mime'], 'telegram_state' => 'reconciling',
                            'publication_attempts' => 0])->save();
                    });
                    $response = $rpc('messages.sendMedia', ['peer' => $prepared['peer'],
                        'media' => ['_' => 'inputMediaDocument', 'id' => ['_' => 'inputDocument', 'id' => $document['id'],
                            'access_hash' => $document['access_hash'], 'file_reference' => $document['file_reference']]],
                        'random_id' => $prepared['random_id'], 'message' => $prepared['caption'], 'entities' => []], abs($dc));
                    // A short response or updateMessageID is a lookup hint,
                    // never proof of publication. Persist it before another RPC.
                    $candidate = $this->withOwned($claim, function (ResumableUpload $upload) use ($response): ?int {
                        if ($this->confirmedMessageIds($upload, $response) !== []) {
                            return null;
                        }
                        $id = $this->publicationResponseHint($upload, $response);
                        if ($id !== null) {
                            $upload->forceFill(['publication_candidate_message_id' => $id])->save();
                        }

                        return $id;
                    });
                    if ($candidate !== null) {
                        $chat = $this->withOwned($claim, fn (ResumableUpload $upload) => $upload->telegram_chat_id);
                        $response = $this->lookupPublicationMessage($rpc, $chat, $candidate, abs($dc));
                    }
                }
                $deadline->throwIfRequested();
                $this->withOwned($claim, function (ResumableUpload $upload) use ($response): void {
                    $matches = $this->confirmedMessageIds($upload, $response);
                    if (count($matches) !== 1) {
                        throw new RuntimeException('Publication not yet confirmed.');
                    }
                    $this->recordPublication($upload, $matches[0]);
                });

                return true;
            }, $deadline);
            if (! $result) {
                throw new RuntimeException('Publication not yet confirmed.');
            }
            app(TransferRouteHealth::class)->success($scope);
        } catch (Throwable $error) {
            $error = $this->applyMediaDcPin($error);
            $this->recordTransportFailure($claim, $error, ErrorClassifier::classify($error)->kind, $scope);
            if ($this->drainIpcBeforeRelease($claim)) {
                $this->handlePublicationFailure($claim, $error);
            }
        }
    }

    /** @param callable(string, array<string, mixed>, int): mixed $rpc */
    private function lookupPublicationMessage(callable $rpc, int $chat, int $id, int $dc): mixed
    {
        return DialogId::isSupergroupOrChannel($chat)
            ? $rpc('channels.getMessages', ['channel' => $chat, 'id' => [$id]], $dc)
            : $rpc('messages.getMessages', ['id' => [$id]], $dc);
    }

    private function publicationResponseHint(ResumableUpload $upload, mixed $response): ?int
    {
        if (! is_array($response)) {
            return null;
        }
        $ids = [];
        if (($response['_'] ?? null) === 'updateShortSentMessage' && is_int($response['id'] ?? null) && $response['id'] > 0) {
            $ids[$response['id']] = true;
        }
        foreach ($response['updates'] ?? [] as $update) {
            if (($update['_'] ?? null) === 'updateMessageID' && ($update['random_id'] ?? null) === $upload->publication_random_id
                && is_int($update['id'] ?? null) && $update['id'] > 0) {
                $ids[$update['id']] = true;
            }
        }

        return count($ids) === 1 ? array_key_first($ids) : null;
    }

    /**
     * A local IPC wait can time out before the actual future settles.
     * Keep the coordinator active and its weighted lease/spool fenced
     * while draining. Renew only the DB ownership grace, never the RPC
     * deadline. Graceful shutdown uses the consumer's existing drain budget;
     * invalidation/lost ownership leaves the lease for normal crash recovery.
     * Do not mutate a replacement claim.
     */
    private function drainIpcBeforeRelease(array $claim): bool
    {
        $deadline = $claim['deadline'];
        if ($deadline->hasPendingIpcCalls()) {
            try {
                Log::warning('Native Telegram IPC drain pending', [
                    'upload_id' => $claim['id'], 'publication' => $claim['publication'] ?? false,
                ]);
            } catch (Throwable) {
                // Diagnostics must not interrupt drain ownership.
            }
        }
        $drainStarted = hrtime(true);
        $drainBudget = max(5, min(300, (int) config('resumable-upload.ipc_drain_max_seconds', 60)));
        while ($deadline->hasPendingIpcCalls()) {
            if ($this->invalidated) {
                return false;
            }
            $escalate = config('resumable-upload.auto_stuck_recovery_enabled')
                && config('resumable-upload.auto_dirty_recovery_enabled')
                && $deadline->canQuarantinePendingIpcCalls()
                && hrtime(true) - $drainStarted >= $drainBudget * 1_000_000_000;
            $retained = DB::transaction(function () use ($claim, $escalate): bool {
                $upload = ResumableUpload::query()->whereKey($claim['id'])
                    ->where('telegram_lease_token', $claim['token'])
                    ->where('telegram_lease_expires_at', '>', now())
                    ->lockForUpdate()->first();
                if ($upload === null || $upload->telegram_lease_expires_at->lte(now()) || $this->invalidated) {
                    return false;
                }
                // Do not shorten the original lease. Retiring uploads also
                // keep their permit until the local work is proven settled.
                // Leave time for the configured worker shutdown budget and
                // a fresh handoff, without clearing the reservation.
                $grace = $escalate ? 30 + max(1, (int) config('telegram.worker.drain_seconds', 60)) : 30;
                $until = now()->addSeconds($grace);
                if ($upload->telegram_lease_expires_at->lt($until)) {
                    $upload->forceFill(['telegram_lease_expires_at' => $until])->save();
                }

                return true;
            });
            if (! $retained) {
                return false;
            }
            if ($escalate && $deadline->quarantinePendingIpcCalls()) {
                // Refuse new work immediately. The owning consumer handles
                // the typed signal and exits via the existing worker lifecycle.
                $this->invalidate();
                throw new NativeIpcRecoveryRequired;
            }
            $deadline->awaitIpcDrain(5);
        }

        return true;
    }

    /** Match exact destination, outgoing marker and preflight document identity.
     * @return list<int>
     */
    private function confirmedMessageIds(ResumableUpload $upload, mixed $response): array
    {
        if (! is_array($response) || $upload->publication_document_id === null || $upload->publication_started_at === null) {
            return [];
        }
        $messages = $response['messages'] ?? [];
        foreach ($response['updates'] ?? [] as $update) {
            if (in_array($update['_'] ?? null, ['updateNewMessage', 'updateNewChannelMessage'], true)) {
                $messages[] = $update['message'] ?? null;
            }
        }
        $matches = [];
        foreach ($messages as $message) {
            if (! is_array($message) || ($message['_'] ?? null) !== 'message'
                || ($message['message'] ?? null) !== 'RoxiFile transfer: '.$upload->id
                || ! is_int($message['id'] ?? null) || $message['id'] <= 0
                || ($message['media']['_'] ?? null) !== 'messageMediaDocument'
                || ($message['media']['document']['_'] ?? null) !== 'document'
                || ($message['media']['document']['id'] ?? null) !== $upload->publication_document_id
                || ($message['media']['document']['size'] ?? null) !== $upload->length) {
                continue;
            }
            $peer = $message['peer_id'] ?? null;
            if (is_array($peer)) {
                $peer = match ($peer['_'] ?? null) {
                    'peerUser' => $peer['user_id'] ?? null,
                    'peerChat' => isset($peer['chat_id']) ? -$peer['chat_id'] : null,
                    'peerChannel' => isset($peer['channel_id']) ? -1000000000000 - $peer['channel_id'] : null,
                    default => null,
                };
            }
            // Telegram represents Saved Messages as incoming even for the
            // authenticated account's own upload. Only that exact self peer
            // may bypass the outgoing flag; reject a foreign explicit sender.
            $sender = $message['from_id'] ?? null;
            if (is_array($sender)) {
                $sender = ($sender['_'] ?? null) === 'peerUser' ? ($sender['user_id'] ?? false) : false;
            }
            $savedMessage = $upload->telegram_self_id > 0 && $peer === $upload->telegram_self_id
                && ($sender === null || $sender === $upload->telegram_self_id);
            if ($peer === $upload->telegram_chat_id && ($peer === $upload->telegram_self_id ? $savedMessage : ($message['out'] ?? false) === true)) {
                $matches[$message['id']] = true;
            }
        }

        return array_keys($matches);
    }

    /** The reservation lock and the existing unique files.uuid fence local registration. */
    private function recordPublication(ResumableUpload $upload, int $messageId): void
    {
        if ($upload->publication_file_id !== null || $upload->publication_mime === null || $upload->publication_started_at === null
            || ! config('resumable-upload.publication_enabled')) {
            throw new RuntimeException('Publication registration unavailable.');
        }
        if (File::withTrashed()->where('uuid', $upload->id)->exists()
            || File::withTrashed()->where('telegram_account_id', $upload->telegram_account_id)
                ->where('telegram_chat_id', $upload->telegram_chat_id)->where('telegram_message_id', $messageId)->exists()) {
            throw new RuntimeException('Publication registration conflicts with an existing file.');
        }
        $metadata = match ($upload->encryption_mode) {
            'contents_and_metadata' => ['protected_metadata' => $upload->protected_metadata],
            'contents' => ['plaintext_mime' => $upload->plaintext_mime ?? 'application/octet-stream'],
            default => null,
        };
        $file = new File([
            'user_id' => $upload->user_id, 'directory_id' => $upload->directory_id,
            'telegram_account_id' => $upload->telegram_account_id, 'telegram_connection_id' => $upload->telegram_connection_id,
            'telegram_chat_id' => $upload->telegram_chat_id, 'telegram_message_id' => $messageId,
            'name' => $upload->filename, 'original_name' => $upload->filename,
            'extension' => mb_substr(pathinfo($upload->filename, PATHINFO_EXTENSION), 0, 16) ?: null,
            'mime_type' => $upload->publication_mime, 'file_type' => FileType::fromMime($upload->publication_mime),
            'size' => $upload->length, 'checksum' => $upload->checksum, 'encryption_header' => $upload->encryption_header,
            'metadata' => $metadata, 'status' => FileStatus::Uploaded,
        ]);
        $file->uuid = $upload->id;
        $file->save();
        // The publication checkpoint already verifies each source part and
        // full SHA-256 before sending. Reuse those exact aligned hashes.
        $manifest = $upload->telegram_source_digests === $upload->telegram_part_digests
            ? app(PreparedDownloadIntegrity::class)->fromUploadedBlocks($file, $upload->telegram_source_digests)
            : null;
        $operation = new FileOperation(['file_id' => $file->id, 'telegram_account_id' => $upload->telegram_account_id,
            'telegram_connection_id' => $upload->telegram_connection_id, 'operation' => FileOperationType::Upload,
            'status' => FileOperationStatus::Completed, 'progress' => 100, 'reserved_temp_bytes' => 0,
            'metadata' => ['upload_source' => 'native_tus', 'random_id' => $upload->publication_random_id,
                'upload_result' => ['message_id' => $messageId, 'media_id' => null, 'file_id' => null],
                ...($manifest === null ? [] : ['integrity_manifest' => $manifest])],
            'completed_at' => now()]);
        $operation->user_id = $upload->user_id;
        $operation->save();
        if ($upload->migration_context !== null) {
            app(ManageEncryptedCopyPlans::class)->recordTusPublication($upload, $file, $operation);
        }
        $upload->forceFill(['publication_message_id' => $messageId, 'publication_file_id' => $file->id,
            'telegram_state' => 'published', 'telegram_error' => null, 'telegram_available_at' => null,
            'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
    }

    /** @param array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool} $claim */
    private function handlePublicationFailure(array $claim, Throwable $error): void
    {
        DB::transaction(function () use ($claim, $error): void {
            $upload = ResumableUpload::query()->whereKey($claim['id'])->where('telegram_lease_token', $claim['token'])
                ->where('telegram_lease_expires_at', '>', now())->lockForUpdate()->first();
            if ($upload === null || $upload->telegram_lease_expires_at->lte(now()) || $this->invalidated) {
                return;
            }
            $decision = ErrorClassifier::classify($error);
            $sent = $upload->publication_started_at !== null;
            $deferred = $error instanceof PersonalSessionBusy;
            if ($deferred) {
                $upload->publication_attempts = max(0, $upload->publication_attempts - 1);
            }
            $redirect = $error instanceof FileRedirect && $this->validDc($error->dc) ? $error->dc : null;
            $missing = $error instanceof RPCErrorException && preg_match('/^FILE_PART_[0-9]+_MISSING$/D', $error->rpc) === 1;
            $changed = $error instanceof RuntimeException && $error->getMessage() === 'Publication generation requires recovery.';
            $recovery = ! $sent && ($redirect !== null || $missing || $changed);
            $retry = $upload->state === 'received' && $upload->publication_attempts < $this->maxAttempts()
                && ($sent || $decision->retryable || $recovery);
            if ($recovery && $upload->telegram_generation > $this->maxRestarts()) {
                $retry = false;
            }
            $state = $sent ? ($retry ? 'reconciling' : 'needs_review') : ($retry ? 'finalizing' : 'failed');
            $kind = $deferred ? 'session_busy' : ($sent ? 'publication_unconfirmed' : $decision->kind);
            if ($recovery) {
                $kind = $redirect !== null ? 'route_redirected' : ($missing ? 'part_missing' : 'route_changed');
                if ($retry) {
                    $state = 'retrying';
                    $upload->forceFill(['telegram_recovery_reason' => $kind, 'telegram_redirect_dc' => $redirect, 'publication_attempts' => 0]);
                } elseif ($upload->telegram_generation > $this->maxRestarts()) {
                    $kind = 'generation_exhausted';
                }
            }
            $delay = $deferred ? 5 : max(5 * 2 ** min(6, max(0, $upload->publication_attempts - 1)), $decision->delaySeconds ?? 0);
            $upload->forceFill(['telegram_state' => $state, 'telegram_error' => $kind,
                'telegram_available_at' => $retry ? now()->addSeconds($delay) : null,
                'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
        });
    }

    /** @param array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool} $claim */
    private function recordTransportFailure(array $claim, Throwable $error, string $kind, ?array $scope): void
    {
        $chain = [];
        for ($cause = $error; $cause !== null && count($chain) < 6; $cause = $cause->getPrevious()) {
            $chain[] = $cause::class;
        }
        try {
            app(TransferRouteHealth::class)->exception($scope, $error);
        } catch (Throwable) {
            // Health telemetry must not interrupt IPC settlement or recovery.
        }
        // Never log exception messages, traces, RPC arguments or session paths.
        try {
            Log::warning('Native Telegram transfer attempt failed', [
                'upload_id' => $claim['id'], 'publication' => $claim['publication'] ?? false,
                'kind' => $kind, 'exception_chain' => $chain, 'deadline_expired' => $claim['deadline']->isRequested(),
                ...($error instanceof MediaDcPinConflict ? ['selected_media_dc' => $error->selectedDc, 'redirect_dc' => $error->redirectDc] : []),
                ...($error instanceof FileRedirect ? ['redirect_dc' => $error->dc] : []),
            ]);
        } catch (Throwable) {
            // Diagnostics must not prevent committing a retry checkpoint.
        }
    }

    /**
     * Called with the current fenced claim and reauthorized destination.
     * Only the Telegram generation changes; ingress and reservation survive.
     * Preserve digests from all earlier generations, including an uncertain part.
     */
    private function prepareGeneration(ResumableUpload $upload, int $self, int $dc, string $route): void
    {
        if ($self <= 0 || ! $this->validDc($dc) || ! preg_match('/^[a-f0-9]{64}$/D', $route)) {
            throw new RuntimeException('Invalid Telegram route identity.');
        }
        if ($upload->telegram_file_id === null) {
            $upload->forceFill(['telegram_file_id' => random_int(1, PHP_INT_MAX), 'telegram_self_id' => $self,
                'telegram_dc' => $dc, 'telegram_authorized_media_dc' => $dc, 'telegram_route' => $route,
                'telegram_started_at' => now()]);

            return;
        }
        if ($upload->telegram_self_id !== $self) {
            throw new RuntimeException('Telegram account identity changed.');
        }
        if ($upload->telegram_started_at === null || $upload->telegram_dc === null || ! is_string($upload->telegram_route)) {
            throw new RuntimeException('Incomplete Telegram generation checkpoint.');
        }
        $authorized = $upload->telegram_authorized_media_dc ?? $upload->telegram_dc;
        $changed = $authorized !== $dc || ! hash_equals($upload->telegram_route, $route);
        $expired = $upload->telegram_started_at->lte(now()->subSeconds($this->generationAge()));
        $reason = $changed ? 'route_changed' : ($upload->telegram_recovery_reason ?? ($expired ? 'generation_expired' : null));

        // Compatibility with C-era reservations: import previously recorded
        // ACK and pending digests without replacing any known source digest.
        $known = $upload->telegram_source_digests ?? [];
        $prior = $upload->telegram_part_digests ?? [];
        $part = PipelinedUploadSpool::PART_BYTES;
        $acked = $upload->telegram_acked_bytes;
        $expectedCount = $acked === 0 ? 0 : intdiv($acked - 1, $part) + 1;
        if ($acked < 0 || $acked > $upload->offset || ($acked !== $upload->length && $acked % $part !== 0)
            || count($prior) !== $expectedCount || ! array_is_list($prior) || ! array_is_list($known)
            || ($acked === $upload->length && $upload->telegram_pending_digest !== null)) {
            throw new RuntimeException('Invalid prior Telegram checkpoint.');
        }
        if ($upload->telegram_pending_digest !== null) {
            $prior[] = $upload->telegram_pending_digest;
        }
        foreach ($prior as $index => $digest) {
            if (isset($known[$index]) && ! hash_equals($known[$index], $digest)) {
                throw new RuntimeException('Conflicting source digest checkpoint.');
            }
            $known[$index] = $digest;
        }
        $upload->forceFill(['telegram_source_digests' => $known, 'telegram_authorized_media_dc' => $dc]);
        if ($reason === null) {
            return;
        }
        if ($upload->telegram_generation > $this->maxRestarts()) {
            throw new RuntimeException('Telegram generation restart budget exhausted.');
        }
        // A redirect belongs to the previously verified route. Discard its
        // target if the authorized DC or proxy fingerprint has since changed.
        $selected = $changed ? $dc : ($upload->telegram_redirect_dc ?? $upload->telegram_dc);
        if (! $this->validDc($selected)) {
            throw new RuntimeException('Invalid redirected Telegram DC.');
        }
        $previousId = $upload->telegram_file_id;
        do {
            $id = random_int(1, PHP_INT_MAX);
        } while ($id === $previousId);
        $upload->forceFill(['telegram_generation' => $upload->telegram_generation + 1,
            'telegram_file_id' => $id, 'telegram_dc' => $selected, 'telegram_route' => $route,
            'telegram_started_at' => now(), 'telegram_acked_bytes' => 0, 'telegram_part_digests' => [],
            'telegram_pending_digest' => null, 'telegram_attempts' => 1,
            'telegram_generation_reason' => $reason, 'telegram_recovery_reason' => null, 'telegram_redirect_dc' => null,
            'telegram_error' => null, 'telegram_available_at' => null]);
    }

    private function applyMediaDcPin(Throwable $error): Throwable
    {
        if (! $error instanceof FileRedirect || ! $this->validDc($error->dc)) {
            return $error;
        }
        $configured = MediaDcPolicy::configured()->strictPin();
        if ($configured === null) {
            return $error;
        }
        try {
            // The configured selection is independent of the login DC.
            $selected = MadelineProtoPartTransport::selectMediaDc(-abs($error->dc), $configured);
            MadelineProtoPartTransport::checkedPartTarget($error->dc, $selected, $configured);
        } catch (MediaDcPinConflict $conflict) {
            return $conflict;
        }

        return $error;
    }

    private function validDc(int $dc): bool
    {
        // Production Telegram only; test-mode DCs have different IDs.
        return $dc !== 0 && abs($dc) <= 5;
    }

    private function generationAge(): int
    {
        return max(60, min(3600, (int) config('resumable-upload.generation_max_age_seconds', 3600)));
    }

    private function maxRestarts(): int
    {
        return max(0, min(5, (int) config('resumable-upload.max_generation_restarts', 2)));
    }

    /** @template T
     * @param  array{id: string, owner_id: int, token: string, deadline: MadelineProtoTransferDeadline, publication?: bool}  $claim
     * @param  callable(ResumableUpload, TelegramConnection): T  $action
     * @return T
     */
    private function withOwned(array $claim, callable $action): mixed
    {
        return DB::transaction(function () use ($claim, $action): mixed {
            // Owner comes from the claimed row, not HTTP input. Revalidate it
            // against the fenced row below while retaining user-first locking.
            $user = User::query()->whereKey($claim['owner_id'])->lockForUpdate()->first();
            $upload = ResumableUpload::query()->whereKey($claim['id'])->where('telegram_lease_token', $claim['token'])
                ->where('telegram_lease_expires_at', '>', now())->lockForUpdate()->first();
            // Account deletion disables connections and blocks new sends. An
            // existing write-ahead send marker permits only read-only recovery
            // so that a known remote object can subsequently be purged.
            $deletionReconciliation = $user?->deletion_requested_at !== null && ($claim['publication'] ?? false)
                && $upload?->publication_started_at !== null && $upload->publication_file_id === null;
            if ($user === null || ($user->deletion_requested_at !== null && ! $deletionReconciliation) || $upload === null || $upload->telegram_lease_expires_at->lte(now()) || $upload->user_id !== $user->id
                || ! $this->enabled() || ! in_array($upload->state, ['receiving', 'received'], true) || ($upload->expires_at->lte(now()) && $upload->publication_started_at === null)
                || ! config($upload->encryption_mode === 'none' ? 'resumable-upload.allow_plaintext' : 'resumable-upload.allow_encrypted')) {
                throw new RuntimeException('Part execution lease or authorization lost.');
            }
            $connection = TelegramConnection::query()->whereKey($upload->telegram_connection_id)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($connection === null || ($connection->status !== TelegramConnectionStatus::Connected
                && ! ($deletionReconciliation && $connection->status === TelegramConnectionStatus::Disabled))
                || $connection->telegram_account_id !== $upload->telegram_account_id || $connection->chat_id !== $upload->telegram_chat_id
                || $connection->encryption_mode !== $upload->encryption_mode
                || ($upload->directory_id !== null && ! Directory::query()->whereKey($upload->directory_id)->where('user_id', $user->id)->exists())) {
                throw new RuntimeException('Part destination changed.');
            }

            $account = $connection->account()->first();
            if ($account === null || $account->status !== TelegramAccountStatus::Connected) {
                throw new RuntimeException('Telegram account temporarily unavailable.');
            }
            if (! (($connection->method === TelegramMethod::Personal && $account->method === TelegramMethod::Personal
                && ! $account->is_system && $account->user_id === $user->id)
                || (in_array($connection->method, [TelegramMethod::Roxi, TelegramMethod::Invite], true)
                    && $account->method === TelegramMethod::Roxi && $account->is_system))) {
                throw new RuntimeException('Part account authorization changed.');
            }

            // SQL row contention may have consumed the remaining monotonic
            // RPC budget; a renewed drain lease must not authorize late ACKs.
            $claim['deadline']->throwIfRequested();

            return $action($upload, $connection);
        });
    }

    private function timeout(): int
    {
        return max(10, min(300, (int) config('resumable-upload.part_timeout_seconds', 90)));
    }

    private function maxAttempts(): int
    {
        return max(1, min(10, (int) config('resumable-upload.max_part_attempts', 5)));
    }
}
