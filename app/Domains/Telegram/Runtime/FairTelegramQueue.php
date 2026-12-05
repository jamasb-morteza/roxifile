<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Telegram\Jobs\DeliverRoxiConfirmationCode;
use App\Domains\Telegram\Jobs\ProcessPersonalTelegramLoginJob;
use App\Domains\Telegram\Jobs\ProvisionInviteConnection;
use App\Domains\Telegram\Jobs\RetractInviteCode;
use App\Domains\Telegram\Jobs\RevokePersonalTelegramConnectionJob;
use App\Domains\Telegram\Jobs\RunRoxiStorageChatSetup;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Jobs\VerifyTelegramConnectionJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Queue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\Events\JobReserved;

/**
 * Bounded ready-list lookahead, retaining Laravel's original queue, delayed
 * and reserved sets. Selection never pops/re-releases a blocked tenant's job.
 * The queue remains consumable by the previous worker during rollback.
 */
final class FairTelegramQueue
{
    private const WINDOW = 64;

    private const REFERENCES = [
        TelegramOperationJob::class => ['operation', 'operationId'],
        ProcessPersonalTelegramLoginJob::class => ['account', 'accountId'],
        DeliverRoxiConfirmationCode::class => ['connection', 'connectionId'],
        ProvisionInviteConnection::class => ['connection', 'connectionId'],
        RetractInviteCode::class => ['connection', 'connectionId'],
        RevokePersonalTelegramConnectionJob::class => ['connection', 'connectionId'],
        RunRoxiStorageChatSetup::class => ['connection', 'connectionId'],
        VerifyTelegramConnectionJob::class => ['connection', 'connectionId'],
    ];

    private int $cursor = self::WINDOW;

    private int $lastOwner = 0;

    private int $urgentBurst = 0;

    private int $selected = 0;

    private int $blockedPolls = 0;

    private int $ownerBlockedCandidates = 0;

    private int $lastWait = 0;

    private int $maxWait = 0;

    private int $visibleOldestAge = 0;

    private int $visibleOwners = 0;

    private int $visibleBlocked = 0;

    private int $sampleSize = 0;

    private ?string $sampledAt = null;

    /** @var list<array{owner_id:int,ready:int,blocked:int,oldest_age_seconds:int}> */
    private array $ownerSample = [];

    public function snapshot(): array
    {
        return [
            'selected' => $this->selected,
            'owner_blocked_polls' => $this->blockedPolls,
            'owner_blocked_candidate_observations' => $this->ownerBlockedCandidates,
            'last_selected_age_seconds' => $this->selected > 0 ? $this->lastWait : null,
            'max_selected_age_seconds' => $this->selected > 0 ? $this->maxWait : null,
            'sample_size' => $this->sampleSize,
            'visible_owners' => $this->visibleOwners,
            'visible_owner_blocked' => $this->visibleBlocked,
            'visible_oldest_age_seconds' => $this->sampleSize > 0 ? $this->visibleOldestAge : null,
            'sampled_at' => $this->sampledAt,
            'owners' => $this->ownerSample,
        ];
    }

    private function observe(array $candidates, array $eligible): void
    {
        $this->sampledAt = now()->toIso8601String();
        $this->sampleSize = count($candidates);
        $this->visibleOwners = count(array_unique(array_filter(array_column($candidates, 'owner'))));
        $this->visibleBlocked = count($candidates) - count($eligible);
        $this->ownerBlockedCandidates += $this->visibleBlocked;
        $this->visibleOldestAge = max([0, ...array_map(static fn (array $candidate): int => $candidate['created'] > 0 ? max(0, now()->timestamp - $candidate['created']) : 0, $candidates)]);
        $owners = [];
        $eligibleIndexes = array_fill_keys(array_column($eligible, 'index'), true);
        foreach ($candidates as $candidate) {
            $owner = $candidate['owner'];
            if ($owner < 1) {
                continue;
            }
            $owners[$owner] ??= ['owner_id' => $owner, 'ready' => 0, 'blocked' => 0, 'oldest_age_seconds' => 0];
            $owners[$owner]['ready']++;
            $owners[$owner]['blocked'] += isset($eligibleIndexes[$candidate['index']]) ? 0 : 1;
            $owners[$owner]['oldest_age_seconds'] = max($owners[$owner]['oldest_age_seconds'], $candidate['created'] > 0 ? max(0, now()->timestamp - $candidate['created']) : 0);
        }
        usort($owners, static fn (array $a, array $b): int => [$b['oldest_age_seconds'], $a['owner_id']] <=> [$a['oldest_age_seconds'], $b['owner_id']]);
        $this->ownerSample = array_slice($owners, 0, 8);
        if ($candidates !== [] && $eligible === []) {
            $this->blockedPolls++;
        }
    }

    public static function registerPayloadHook(): void
    {
        Queue::createPayloadUsing(static function ($connection, $queue, $payload): array {
            return $connection === 'redis' ? self::payloadReference($payload['data']['command'] ?? null) : [];
        });
    }

    /** Keep only server-created references, never the serialized command or credentials. */
    public static function payloadReference(mixed $command): array
    {
        if (! is_object($command) || ! isset(self::REFERENCES[$command::class])) {
            return [];
        }
        [$kind, $property] = self::REFERENCES[$command::class];

        return ['roxi_schedule' => ['kind' => $kind, 'id' => $command->{$property}]];
    }

    /** @return array{job:Job,owner:int}|null */
    public function pop(RedisQueue $queue, string $name, WorkerTransferScheduler $scheduler): ?array
    {
        $redis = $queue->getConnection();
        $key = $queue->getQueue($name);
        if ($redis->isCluster() && ! Connection::hasHashTag($key)) {
            $key = 'queues:{'.substr($key, strlen('queues:')).'}';
        }
        $retryAfter = config('queue.connections.redis.retry_after', 90);
        $queue->migrateExpiredJobs($key.':delayed', $key);
        if ($retryAfter !== null) {
            $queue->migrateExpiredJobs($key.':reserved', $key);
        }

        $head = $redis->lrange($key, 0, self::WINDOW - 1);
        if ($head === []) {
            $this->cursor = self::WINDOW;
            $this->observe([], []);

            return null;
        }
        // Always include the FIFO head; scan a second bounded window so a
        // long single-tenant backlog cannot hide other tenants indefinitely.
        $tail = [];
        if (count($head) === self::WINDOW) {
            $tail = $redis->lrange($key, $this->cursor, $this->cursor + self::WINDOW - 1);
        }
        $this->cursor = count($tail) === self::WINDOW ? $this->cursor + self::WINDOW : self::WINDOW;
        $candidates = $this->classify(array_merge($head, $tail));
        $eligible = array_values(array_filter($candidates, fn (array $candidate): bool => $scheduler->canRunQueueOwner($candidate['owner'])));
        $this->observe($candidates, $eligible);
        // Keep deferred bulk envelopes in the ready list; no attempt is
        // consumed and no lease is created during the circuit cooldown.
        if (! app(AdaptiveWorkerCapacity::class)->bulkAllowed()) {
            $before = count($eligible);
            $eligible = array_values(array_filter($eligible, static fn (array $candidate): bool => ! $candidate['bulk'] || $candidate['urgent']));
            if (count($eligible) < $before) {
                $scheduler->recordQueueCircuitPressure();
            }
        }
        $health = app(TransferRouteHealth::class);
        $before = count($eligible);
        $eligible = array_values(array_filter($eligible, static fn (array $candidate): bool => ! $candidate['bulk'] || $candidate['urgent'] || ($health->allows($candidate['scope']) && $health->allows($candidate['source_scope']))));
        if (count($eligible) < $before) {
            $scheduler->recordQueueRoutePressure();
        }
        if ($eligible === []) {
            return null;
        }

        $urgent = array_values(array_filter($eligible, static fn (array $candidate): bool => $candidate['urgent']));
        $ordinary = array_values(array_filter($eligible, static fn (array $candidate): bool => ! $candidate['urgent']));
        $pool = $urgent !== [] && ($this->urgentBurst < 2 || $ordinary === []) ? $urgent : $ordinary;
        $aged = [];
        foreach ($pool as $candidate) {
            if ($candidate['created'] <= now()->timestamp - 30) {
                $aged[$candidate['owner']] = true;
            }
        }
        usort($pool, function (array $a, array $b) use ($scheduler, $aged): int {
            // Least-active tenant, cyclic owner ordering, then interactive
            // priority. Once a visible job has waited 30s, use FIFO for
            // that tenant until its aged backlog has drained.
            $key = fn (array $c): array => [
                $scheduler->queueOwnerUsage($c['owner']),
                $c['owner'] <= $this->lastOwner ? 1 : 0,
                $c['owner'],
                ! isset($aged[$c['owner']]) && $c['interactive'] ? 0 : 1,
                $c['index'],
            ];

            return $key($a) <=> $key($b);
        });
        $chosen = $pool[0];

        // Exact-payload removal and reservation are one Redis operation.
        // Validate JSON before mutation (Redis Lua errors do not roll back).
        $result = $redis->eval(<<<'LUA'
local job = ARGV[1]
local ok, payload = pcall(cjson.decode, job)
if not ok or type(payload) ~= 'table' or type(payload.attempts) ~= 'number' then
    return {}
end
payload.attempts = payload.attempts + 1
local reserved = cjson.encode(payload)
if redis.call('lrem', KEYS[1], 1, job) ~= 1 then
    return {}
end
redis.call('zadd', KEYS[2], ARGV[2], reserved)
redis.call('lpop', KEYS[3])
return {job, reserved}
LUA, 3, $key, $key.':reserved', $key.':notify', $chosen['raw'], now()->timestamp + max(1, (int) $retryAfter));
        if (count($result) !== 2) {
            return null;
        }
        $this->lastOwner = $chosen['owner'];
        $this->selected++;
        $this->lastWait = $chosen['created'] > 0 ? max(0, now()->timestamp - $chosen['created']) : 0;
        $this->maxWait = max($this->maxWait, $this->lastWait);
        app(TransferMeasurement::class)->selected($chosen['created'] > 0 ? $this->lastWait : null, (int) json_decode($result[1], true)['attempts'] > 1);

        $this->urgentBurst = $chosen['urgent'] ? min(2, $this->urgentBurst + 1) : 0;
        if ($queue instanceof \Laravel\Horizon\RedisQueue) {
            event((new JobReserved($result[1]))
                ->connection($queue->getConnectionName())->queue(substr($queue->getQueue($name), strlen('queues:'))));
        }

        return ['job' => new RedisJob(app(), $queue, $result[0], $result[1], $queue->getConnectionName(), $name), 'owner' => $chosen['owner']];
    }

    /** @return list<array{raw:string,owner:int,interactive:bool,urgent:bool,bulk:bool,scope:?array,source_scope:?array,index:int,created:int}> */
    private function classify(array $payloads): array
    {
        $references = [];
        $created = [];
        $ids = ['operation' => [], 'connection' => [], 'account' => []];
        foreach ($payloads as $index => $raw) {
            $payload = json_decode($raw, true);
            if (! is_array($payload) || ! is_int($payload['attempts'] ?? null)) {
                continue;
            }
            $created[$index] = is_numeric($payload['createdAt'] ?? null) ? (int) $payload['createdAt'] : 0;
            $reference = is_array($payload) ? $this->reference($payload) : null;
            if ($reference !== null) {
                $ids[$reference['kind']][] = $reference['id'];
                $references[$index] = $reference;
            }
        }
        $adaptive = app(AdaptiveWorkerCapacity::class)->adaptive();
        $operations = $ids['operation'] === [] ? collect() : FileOperation::query()->whereIn('id', array_unique($ids['operation']))
            ->get(['id', 'user_id', 'operation', 'telegram_connection_id', 'metadata'])->keyBy('id');
        if ($adaptive && $operations->isNotEmpty()) {
            $operations->load('connection.account');
        }
        $sourceIds = $adaptive ? $operations->filter(static fn (FileOperation $operation): bool => $operation->operation->value === 'copy' && ($operation->metadata['shared_copy'] ?? false) !== true
            && ! is_array($operation->metadata['upload_result'] ?? null))
            ->pluck('metadata.source_file_id')->filter(static fn ($id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))->unique() : collect();
        $sources = $sourceIds->isEmpty() ? collect() : File::withTrashed()->whereIn('id', $sourceIds)
            ->with('connection.account')->get(['id', 'user_id', 'telegram_connection_id', 'status'])->keyBy('id');
        $scopes = [];
        $connections = $ids['connection'] === [] ? collect() : TelegramConnection::withTrashed()->whereIn('id', array_unique($ids['connection']))
            ->pluck('user_id', 'id');
        $accounts = $ids['account'] === [] ? collect() : TelegramAccount::withTrashed()->whereIn('id', array_unique($ids['account']))
            ->pluck('user_id', 'id');

        $bridge = app(TelegramUploadStreamBridge::class);
        $candidates = [];
        foreach ($payloads as $index => $raw) {
            if (! array_key_exists($index, $created)) {
                continue;
            }
            $reference = $references[$index] ?? null;
            $kind = $reference['kind'] ?? null;
            $id = $reference['id'] ?? 0;
            $operation = $kind === 'operation' ? $operations->get($id) : null;
            $owner = match ($kind) {
                'operation' => $operation?->user_id,
                'connection' => $connections->get($id),
                'account' => $accounts->get($id),
                default => null,
            };
            $scope = null;
            if ($adaptive && $operation?->telegram_connection_id !== null) {
                $connectionId = $operation->telegram_connection_id;
                if (! array_key_exists($connectionId, $scopes)) {
                    $scopes[$connectionId] = app(TransferRouteHealth::class)->admissionScope($operation->connection);
                }
                $scope = $scopes[$connectionId];
            }
            $sourceScope = null;
            if ($adaptive && $operation?->operation->value === 'copy' && ($operation->metadata['shared_copy'] ?? false) !== true
                && ! is_array($operation->metadata['upload_result'] ?? null)) {
                $sourceId = $operation->metadata['source_file_id'] ?? null;
                $source = is_int($sourceId) || (is_string($sourceId) && ctype_digit($sourceId)) ? $sources->get($sourceId) : null;
                $path = $operation->metadata['temp_path'] ?? null;
                if ($source !== null && $source->user_id === $operation->user_id && $source->status->value === 'uploaded'
                    && $this->needsCopySource($path)) {
                    $sourceConnectionId = $source->telegram_connection_id;
                    if ($sourceConnectionId !== null && ! array_key_exists($sourceConnectionId, $scopes)) {
                        $scopes[$sourceConnectionId] = app(TransferRouteHealth::class)->admissionScope($source->connection);
                    }
                    $sourceScope = $scopes[$sourceConnectionId] ?? null;
                }
            }
            $candidates[] = ['raw' => $raw, 'owner' => max(0, (int) $owner),
                'interactive' => $kind === 'connection' || $kind === 'account' || $operation?->operation->value === 'download',
                'urgent' => $operation !== null && $operation->operation->value === 'upload' && $bridge->hasSession($id),
                'bulk' => in_array($operation?->operation->value, ['upload', 'download', 'copy'], true),
                'scope' => $scope, 'source_scope' => $sourceScope,
                'index' => $index, 'created' => $created[$index]];
        }

        return $candidates;
    }

    private function needsCopySource(mixed $path): bool
    {
        if (! is_string($path)) {
            return true;
        }
        try {
            return ! Storage::disk('local')->exists($path);
        } catch (\Throwable) {
            // Let the actual operation handle an invalid or inaccessible
            // staging path rather than stopping the entire ready-list scan.
            return false;
        }
    }

    /** @return array{kind:string,id:int}|null */
    private function reference(array $payload): ?array
    {
        $class = $payload['data']['commandName'] ?? null;
        if (! is_string($class) || ! isset(self::REFERENCES[$class])) {
            return null;
        }
        [$kind, $property] = self::REFERENCES[$class];
        $hint = $payload['roxi_schedule'] ?? null;
        if (is_array($hint) && ($hint['kind'] ?? null) === $kind && is_int($hint['id'] ?? null) && $hint['id'] > 0) {
            return ['kind' => $kind, 'id' => $hint['id']];
        }
        // Existing jobs written before rollout: recognize only the exact
        // known serialized class and public integer reference, never
        // unserialize arbitrary queue commands for scheduling.
        $command = $payload['data']['command'] ?? null;
        $prefix = 'O:'.strlen($class).':"'.$class.'":';
        $field = 's:'.strlen($property).':"'.$property.'";i:';
        if (is_string($command) && str_starts_with($command, $prefix)
            && preg_match('/'.preg_quote($field, '/').'([1-9][0-9]*);/', $command, $match) === 1) {
            $id = filter_var($match[1], FILTER_VALIDATE_INT);
            if ($id !== false) {
                return ['kind' => $kind, 'id' => $id];
            }
        }

        return null;
    }
}
