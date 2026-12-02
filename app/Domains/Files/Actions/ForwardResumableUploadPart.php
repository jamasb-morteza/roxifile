<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Data\RetryDecision;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\ErrorClassifier;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use danog\MadelineProto\FileRedirect;
use Illuminate\Support\Facades\DB;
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

    public function __construct(private readonly ManageResumableUpload $ingress, private readonly MadelineProtoPartTransport $transport) {}

    public function enabled(): bool
    {
        return ! $this->invalidated && config('resumable-upload.enabled') && config('resumable-upload.forward_enabled')
            && (config('resumable-upload.allow_encrypted') || config('resumable-upload.allow_plaintext'));
    }

    /** @return array{id: string, token: string, deadline: MadelineProtoTransferDeadline}|null */
    public function claim(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        return DB::transaction(function (): ?array {
            $part = PipelinedUploadSpool::PART_BYTES;
            $query = ResumableUpload::query()->whereIn('state', ['receiving', 'received'])
                ->whereIn('telegram_state', ['waiting', 'retrying', 'forwarding'])
                ->where('expires_at', '>', now())
                ->whereColumn('telegram_acked_bytes', '<', 'length')
                ->where(fn ($q) => $q->whereRaw('"offset" - telegram_acked_bytes >= ?', [$part])
                    ->orWhere(fn ($q) => $q->where('state', 'received')->whereColumn('offset', 'length')))
                ->where(fn ($q) => $q->whereNull('telegram_lease_expires_at')->orWhere('telegram_lease_expires_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('telegram_available_at')->orWhere('telegram_available_at', '<=', now()));
            if (! config('resumable-upload.allow_plaintext')) {
                $query->where('encryption_mode', '!=', 'none');
            }
            if (! config('resumable-upload.allow_encrypted')) {
                $query->where('encryption_mode', 'none');
            }
            $upload = $query->orderBy('updated_at')->orderBy('id')->lockForUpdate()->first();
            if ($upload === null) {
                return null;
            }
            if ($upload->telegram_attempts >= $this->maxAttempts()) {
                $upload->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'attempts_exhausted',
                    'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();

                return null;
            }
            // Start the monotonic attempt budget at claim time, not when
            // the consumer fiber eventually starts. The DB lease includes
            // a separate grace period for IPC cancellation and fencing.
            $deadline = new MadelineProtoTransferDeadline($this->timeout());
            $token = (string) Str::uuid();
            $upload->forceFill(['telegram_state' => 'forwarding', 'telegram_lease_token' => $token,
                'telegram_lease_expires_at' => now()->addSeconds($this->timeout() + 30),
                'telegram_attempts' => $upload->telegram_attempts + 1])->save();

            return ['id' => $upload->id, 'token' => $token, 'deadline' => $deadline];
        });
    }

    /** @param array{id: string, token: string, deadline: MadelineProtoTransferDeadline} $claim */
    public function forward(array $claim): void
    {
        $deadline = $claim['deadline'];
        try {
            $deadline->throwIfRequested();
            $connection = $this->withOwned($claim, fn (ResumableUpload $upload, TelegramConnection $connection) => $connection);
            $result = $this->transport->send($connection, function (int $self, int $dc, string $route) use ($claim, $deadline): array {
                $deadline->throwIfRequested();

                return $this->withOwned($claim, function (ResumableUpload $upload) use ($self, $dc, $route): array {
                    if ($upload->telegram_file_id === null) {
                        $upload->forceFill(['telegram_file_id' => random_int(1, PHP_INT_MAX), 'telegram_self_id' => $self,
                            'telegram_dc' => $dc, 'telegram_route' => $route, 'telegram_started_at' => now()]);
                    }
                    if ($upload->telegram_self_id !== $self || $upload->telegram_dc !== $dc
                        || ! is_string($upload->telegram_route) || ! hash_equals($upload->telegram_route, $route)) {
                        throw new RuntimeException('Part generation affinity changed.');
                    }
                    // Bound reuse conservatively. Expiry/replay/new generation
                    // reconciliation belongs to FILE-10D.
                    if ($upload->telegram_started_at === null || $upload->telegram_started_at->lte(now()->subHour())) {
                        throw new RuntimeException('Part generation age limit reached.');
                    }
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
                    // Commit pending identity/digest before the network call.
                    $upload->forceFill(['telegram_pending_digest' => $digest])->save();
                    $args = ['file_id' => $upload->telegram_file_id, 'file_part' => $index, 'bytes' => $bytes];
                    $big = $upload->length > 10 * 1024 * 1024;
                    if ($big) {
                        $args['file_total_parts'] = intdiv($upload->length - 1, $part) + 1;
                    }

                    return ['method' => $big ? 'upload.saveBigFilePart' : 'upload.saveFilePart', 'args' => $args];
                });
            }, $deadline);
            if ($result !== true) {
                throw new RuntimeException('Telegram part temporarily unavailable.');
            }
            $deadline->throwIfRequested();
            $this->withOwned($claim, function (ResumableUpload $upload): void {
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
            });
        } catch (Throwable $error) {
            $decision = $error instanceof FileRedirect
                ? new RetryDecision(retryable: false, delaySeconds: null, kind: 'route_redirected')
                : ErrorClassifier::classify($error);
            DB::transaction(function () use ($claim, $decision): void {
                $upload = ResumableUpload::query()->whereKey($claim['id'])->where('telegram_lease_token', $claim['token'])
                    ->where('telegram_lease_expires_at', '>', now())->lockForUpdate()->first();
                if ($upload === null) {
                    return;
                }
                if ($this->invalidated) {
                    return;
                }
                $retry = $upload->state !== 'retiring' && $decision->retryable && $upload->telegram_attempts < $this->maxAttempts();
                $delay = max(5 * 2 ** min(6, max(0, $upload->telegram_attempts - 1)), $decision->delaySeconds ?? 0);
                $upload->forceFill(['telegram_state' => $retry ? 'retrying' : 'failed', 'telegram_error' => $decision->kind,
                    'telegram_available_at' => $retry ? now()->addSeconds($delay) : null,
                    'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
            });
        }
    }

    /** @template T
     * @param  array{id: string, token: string, deadline: MadelineProtoTransferDeadline}  $claim
     * @param  callable(ResumableUpload, TelegramConnection): T  $action
     * @return T
     */
    private function withOwned(array $claim, callable $action): mixed
    {
        return DB::transaction(function () use ($claim, $action): mixed {
            $ownerId = ResumableUpload::query()->whereKey($claim['id'])->value('user_id');
            $user = User::query()->whereKey($ownerId)->lockForUpdate()->first();
            $upload = ResumableUpload::query()->whereKey($claim['id'])->where('telegram_lease_token', $claim['token'])
                ->where('telegram_lease_expires_at', '>', now())->lockForUpdate()->first();
            if ($user === null || $user->deletion_requested_at !== null || $upload === null || $upload->user_id !== $user->id
                || ! $this->enabled() || ! in_array($upload->state, ['receiving', 'received'], true) || $upload->expires_at->lte(now())
                || ! config($upload->encryption_mode === 'none' ? 'resumable-upload.allow_plaintext' : 'resumable-upload.allow_encrypted')) {
                throw new RuntimeException('Part execution lease or authorization lost.');
            }
            $connection = TelegramConnection::query()->whereKey($upload->telegram_connection_id)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($connection === null || $connection->status !== TelegramConnectionStatus::Connected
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
