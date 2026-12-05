<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramImportRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class StorageAccounting
{
    public const ACTIVE_OPERATIONS = ['pending', 'processing', 'uploading', 'downloading', 'retrying', 'needs_review'];

    public const RESERVED_IMPORTS = ['copying', 'uncertain', 'conflict', 'cancelling'];

    public function chargedFiles(User $user): Builder
    {
        return File::withTrashed()->where('files.user_id', $user->id)->where('files.status', '!=', 'failed');
    }

    public function reservedImports(User $user): Builder
    {
        return TelegramImportRequest::query()->where('user_id', $user->id)->whereIn('state', self::RESERVED_IMPORTS);
    }

    public function reservedUploads(User $user): Builder
    {
        return ResumableUpload::query()->where('user_id', $user->id)->where('state', '!=', 'cleaned');
    }

    public function operations(User $user): Builder
    {
        return FileOperation::query()->where('user_id', $user->id);
    }

    /**
     * All charged logical bytes and admission reservations in one SQL snapshot.
     * Publication exchanges a TUS/import reservation for a file atomically,
     * so separate SELECTs at READ COMMITTED could undercount that exchange.
     */
    private function ledger(User $user, ?int $connectionId = null): QueryBuilder
    {
        $scope = fn (Builder $query) => $query->when($connectionId !== null, fn ($q) => $q->where('telegram_connection_id', $connectionId));
        $files = $scope($this->chargedFiles($user))->selectRaw('telegram_connection_id AS connection_id, COALESCE(SUM(size), 0) AS file_bytes, 0 AS import_bytes, 0 AS unpublished_upload_bytes, 0 AS operation_temp_bytes, 0 AS ingress_temp_bytes, 0 AS active_file_operations, 0 AS reserved_imports, 0 AS reserved_uploads')->groupBy('telegram_connection_id')->toBase();
        $imports = $scope($this->reservedImports($user))->selectRaw('telegram_connection_id AS connection_id, 0 AS file_bytes, COALESCE(SUM(size), 0) AS import_bytes, 0 AS unpublished_upload_bytes, 0 AS operation_temp_bytes, 0 AS ingress_temp_bytes, 0 AS active_file_operations, COUNT(*) AS reserved_imports, 0 AS reserved_uploads')->groupBy('telegram_connection_id')->toBase();
        $uploads = $scope($this->reservedUploads($user))->selectRaw('telegram_connection_id AS connection_id, 0 AS file_bytes, 0 AS import_bytes, COALESCE(SUM(CASE WHEN publication_file_id IS NULL THEN length ELSE 0 END), 0) AS unpublished_upload_bytes, 0 AS operation_temp_bytes, COALESCE(SUM(length), 0) AS ingress_temp_bytes, 0 AS active_file_operations, 0 AS reserved_imports, COUNT(*) AS reserved_uploads')->groupBy('telegram_connection_id')->toBase();
        $operations = $scope($this->operations($user))->selectRaw(
            'telegram_connection_id AS connection_id, 0 AS file_bytes, 0 AS import_bytes, 0 AS unpublished_upload_bytes, COALESCE(SUM(reserved_temp_bytes), 0) AS operation_temp_bytes, 0 AS ingress_temp_bytes, COALESCE(SUM(CASE WHEN status IN ('.implode(',', array_fill(0, count(self::ACTIVE_OPERATIONS), '?')).') THEN 1 ELSE 0 END), 0) AS active_file_operations, 0 AS reserved_imports, 0 AS reserved_uploads',
            self::ACTIVE_OPERATIONS,
        )->groupBy('telegram_connection_id')->toBase();

        return DB::query()->fromSub($files->unionAll($imports)->unionAll($uploads)->unionAll($operations), 'ledger');
    }

    /** @return array<string, int> */
    public function totals(User $user, ?int $connectionId = null): array
    {
        $columns = ['file_bytes', 'import_bytes', 'unpublished_upload_bytes', 'operation_temp_bytes', 'ingress_temp_bytes', 'active_file_operations', 'reserved_imports', 'reserved_uploads'];
        $row = $this->ledger($user, $connectionId)->selectRaw(implode(', ', array_map(fn (string $column): string => "COALESCE(SUM($column), 0) AS $column", $columns)))->first();
        $totals = [];
        foreach ($columns as $column) {
            $totals[$column] = (int) $row->$column;
        }

        return [
            ...$totals,
            'used_bytes' => $totals['file_bytes'] + $totals['import_bytes'] + $totals['unpublished_upload_bytes'],
            'temp_bytes' => $totals['operation_temp_bytes'] + $totals['ingress_temp_bytes'],
            'active_operations' => $totals['active_file_operations'] + $totals['reserved_imports'] + $totals['reserved_uploads'],
            'limit_bytes' => (int) config('telegram.storage.max_user_bytes', 10 * 1024 ** 3),
            'temp_limit_bytes' => (int) config('telegram.storage.max_temp_user_bytes', 2 * 1024 ** 3),
            'active_limit' => (int) config('telegram.storage.max_active_operations', 10),
        ];
    }

    public function placementConnections(User $user): array
    {
        $usage = $this->ledger($user)->selectRaw('connection_id, SUM(file_bytes + import_bytes + unpublished_upload_bytes) AS used_bytes')->groupBy('connection_id');

        return DB::table('telegram_connections as c')->where('c.user_id', $user->id)->whereNull('c.deleted_at')
            ->leftJoinSub($usage, 'usage', 'usage.connection_id', '=', 'c.id')
            ->orderBy('c.name')->orderBy('c.id')->limit(201)
            ->get(['c.id', 'c.name', 'c.status', 'c.method', 'c.encryption_mode', 'c.chat_id', 'c.storage_limit_bytes', 'usage.used_bytes'])
            ->map(function (object $row): array {
                $limit = $row->storage_limit_bytes === null ? null : (int) $row->storage_limit_bytes;

                return [
                    'id' => (int) $row->id, 'name' => $row->name,
                    'available' => $row->status === 'connected' && $row->chat_id !== null,
                    'method' => $row->method, 'encryption_mode' => $row->encryption_mode,
                    'remaining_bytes' => $limit === null ? null : max(0, $limit - (int) ($row->used_bytes ?? 0)),
                ];
            })->all();
    }

    public function connectionQuotas(User $user, int $page, int $userRemaining): array
    {
        $usage = $this->ledger($user)->selectRaw('connection_id, SUM(file_bytes + import_bytes + unpublished_upload_bytes) AS used_bytes')->groupBy('connection_id');
        $rows = DB::table('telegram_connections as c')->where('c.user_id', $user->id)->whereNull('c.deleted_at')
            ->leftJoinSub($usage, 'usage', 'usage.connection_id', '=', 'c.id')
            ->orderBy('c.name')->orderBy('c.id')
            ->paginate(20, ['c.id', 'c.name', 'c.status', 'c.storage_limit_bytes', 'c.storage_warning_percent', 'c.storage_quota_revision', 'usage.used_bytes'], 'quota_page', $page);

        return $rows->through(function (object $row) use ($userRemaining): array {
            $used = (int) ($row->used_bytes ?? 0);
            $limit = $row->storage_limit_bytes === null ? null : (int) $row->storage_limit_bytes;
            $remaining = $limit === null ? null : max(0, $limit - $used);

            return [
                'id' => (int) $row->id, 'name' => $row->name, 'status' => $row->status,
                'used_bytes' => $used, 'limit_bytes' => $limit, 'remaining_bytes' => $remaining,
                'effective_remaining_bytes' => $remaining === null ? $userRemaining : min($remaining, $userRemaining),
                'warning_percent' => (int) $row->storage_warning_percent, 'revision' => (int) $row->storage_quota_revision,
            ];
        })->toArray();
    }
}
