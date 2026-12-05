<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class StorageDashboard
{
    private const LIMIT = 20;

    public function __construct(private readonly StorageAccounting $accounting) {}

    /** Read-only owner-scoped snapshot; not a new quota admission decision. */
    public function handle(User $user, int $quotaPage = 1): array
    {
        $outerTransaction = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($user, $outerTransaction, $quotaPage): array {
            // A read-only repeatable snapshot does not take the owner admission
            // lock or block transfer workers. Nested callers own their isolation.
            if (! $outerTransaction && DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }

            return $this->snapshot($user, $quotaPage);
        });
    }

    private function snapshot(User $user, int $quotaPage): array
    {
        $totals = $this->accounting->totals($user);
        $charged = $this->accounting->chargedFiles($user);
        $states = (clone $charged)->selectRaw("CASE WHEN deleted_at IS NOT NULL THEN 'trash' WHEN status = 'uploaded' THEN 'stored' ELSE 'other' END AS bucket, COUNT(*) AS total, COALESCE(SUM(size), 0) AS bytes")
            ->groupBy('bucket')->get()->keyBy('bucket');
        $state = fn (string $key): array => ['count' => (int) ($states->get($key)->total ?? 0), 'bytes' => (int) ($states->get($key)->bytes ?? 0)];
        // Names for missing/revoked/foreign associations never leak. All
        // charged bytes are still included under an unattributed bucket.
        $account = (clone $charged)->leftJoin('telegram_accounts as a', function ($join) use ($user): void {
            $join->on('files.telegram_account_id', '=', 'a.id')->whereNull('a.deleted_at')
                ->where(fn ($query) => $query->where('a.user_id', $user->id)->orWhere(fn ($shared) => $shared->whereNull('a.user_id')->where('a.is_system', true)));
        });
        $chat = (clone $charged)->leftJoin('telegram_connections as c', fn ($join) => $join->on('files.telegram_connection_id', '=', 'c.id')->where('c.user_id', $user->id)->whereNull('c.deleted_at'));
        $folder = (clone $charged)->leftJoin('directories as d', fn ($join) => $join->on('files.directory_id', '=', 'd.id')->where('d.user_id', $user->id)->whereNull('d.deleted_at')->where('d.purging', false));
        $byAccount = $this->breakdown($account, 'a.id', 'CASE WHEN a.is_system THEN NULL ELSE a.name END', ['a.is_system']);
        $byChat = $this->breakdown($chat, 'c.id', 'c.name');
        $byFolder = $this->breakdown($folder, 'd.id', 'd.path');
        $byType = $this->breakdown(clone $charged, 'files.file_type', 'files.file_type');
        // Protected metadata is not interpreted or exposed in the large-file
        // list, including names on inconsistent/missing connections.
        $plain = (clone $charged)->whereNull('files.deleted_at')->where('files.status', 'uploaded')->whereNull('files.encryption_header')
            ->whereHas('connection', fn ($query) => $query->where('user_id', $user->id)->where('encryption_mode', 'none'));
        $largest = (clone $plain)->orderByDesc('files.size')->orderBy('files.id')->limit(10)->get(['files.id', 'files.uuid', 'files.name', 'files.size', 'files.file_type'])
            ->map(fn ($file): array => ['id' => $file->id, 'uuid' => $file->uuid, 'name' => $file->name, 'bytes' => $file->size, 'type' => $file->file_type->value])->all();
        $hashPredicate = DB::getDriverName() === 'pgsql' ? "files.checksum ~ '^[a-f0-9]{64}$'" : "length(files.checksum) = 64 AND files.checksum NOT GLOB '*[^a-f0-9]*'";
        $groups = (clone $plain)->whereRaw($hashPredicate)->where('files.size', '>', 0)
            ->selectRaw('files.checksum, files.size, COUNT(*) AS copies')->groupBy('files.checksum', 'files.size')->havingRaw('COUNT(*) > 1');
        $duplicates = DB::query()->fromSub($groups->toBase(), 'duplicate_groups')
            ->selectRaw('COUNT(*) AS groups, COALESCE(SUM(copies - 1), 0) AS extra_files, COALESCE(SUM((copies - 1) * size), 0) AS bytes')->first();
        $transfer = $this->accounting->operations($user)->selectRaw('operation, COALESCE(SUM(reserved_temp_bytes), 0) AS bytes, COUNT(*) AS total')
            ->where('reserved_temp_bytes', '>', 0)->groupBy('operation')->orderByDesc('bytes')->get()
            ->map(fn ($row): array => ['operation' => $row->operation->value, 'bytes' => (int) $row->bytes, 'count' => (int) $row->total])->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'quota' => [...$totals, 'remaining_bytes' => max(0, $totals['limit_bytes'] - $totals['used_bytes']), 'remaining_temp_bytes' => max(0, $totals['temp_limit_bytes'] - $totals['temp_bytes'])],
            'connection_quotas' => $this->accounting->connectionQuotas($user, $quotaPage, max(0, $totals['limit_bytes'] - $totals['used_bytes'])),
            'stored' => $state('stored'), 'trash' => $state('trash'), 'other' => $state('other'),
            'accounts' => $byAccount, 'connections' => $byChat, 'folders' => $byFolder, 'types' => $byType,
            'largest' => $largest, 'temporary_operations' => $transfer,
            'duplicates' => ['groups' => (int) $duplicates->groups, 'extra_files' => (int) $duplicates->extra_files, 'potential_bytes' => (int) $duplicates->bytes],
        ];
    }

    /** Bounded response; grouped totals remain on the database. */
    private function breakdown(Builder $query, string $key, string $label, array $extra = []): array
    {
        $grouped = $query->selectRaw("$key AS group_id, $label AS label, COUNT(*) AS total, COALESCE(SUM(files.size), 0) AS bytes, COALESCE(SUM(CASE WHEN files.deleted_at IS NOT NULL THEN files.size ELSE 0 END), 0) AS trash_bytes")
            ->groupBy($key, 'label', ...$extra);
        $top = DB::query()->fromSub($grouped->toBase(), 'groups')->selectRaw('groups.*, COUNT(*) OVER () AS all_groups, SUM(bytes) OVER () AS all_bytes, SUM(total) OVER () AS all_count, SUM(trash_bytes) OVER () AS all_trash')
            ->orderByDesc('bytes')->orderBy('group_id')->limit(self::LIMIT)->get();
        $all = $top->first();
        $rows = $top->map(fn ($row): array => [
            'id' => $row->group_id, 'label' => $row->label, 'bytes' => (int) $row->bytes, 'count' => (int) $row->total, 'trash_bytes' => (int) $row->trash_bytes,
        ])->all();

        return [
            'rows' => $rows,
            'remaining_groups' => max(0, (int) ($all->all_groups ?? 0) - count($rows)),
            'remaining_bytes' => max(0, (int) ($all->all_bytes ?? 0) - array_sum(array_column($rows, 'bytes'))),
            'remaining_count' => max(0, (int) ($all->all_count ?? 0) - array_sum(array_column($rows, 'count'))),
            'remaining_trash_bytes' => max(0, (int) ($all->all_trash ?? 0) - array_sum(array_column($rows, 'trash_bytes'))),
        ];
    }
}
