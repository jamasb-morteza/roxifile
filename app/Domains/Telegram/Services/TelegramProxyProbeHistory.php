<?php

namespace App\Domains\Telegram\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Bounded, administrative-only snapshots; no route credentials or HTTP bodies. */
final class TelegramProxyProbeHistory
{
    private const TABLE = 'telegram_proxy_probe_history';

    public const RETAIN = 100;

    public const PAGE_SIZE = 20;

    private function scope(?int $proxyId, bool $worker): string
    {
        if ($worker && $proxyId !== null) {
            throw new InvalidArgumentException('Choose one probe route.');
        }

        return $worker ? 'worker' : ($proxyId === null ? 'direct' : 'proxy:'.$proxyId);
    }

    /**
     * Only call with the sanitized, server-generated ProbeTelegramProxy result.
     * Raw proxy configuration is deliberately not accepted.
     */
    public function record(?int $proxyId, bool $worker, string $type, string $source, CarbonInterface $observedAt, int $durationMs, array $result): ?int
    {
        $scope = $this->scope($proxyId, $worker);
        if (! in_array($type, ['direct', 'http', 'socks5'], true) || ! in_array($source, ['panel', 'api', 'cli'], true)) {
            throw new InvalidArgumentException('Invalid probe history metadata.');
        }

        try {
            return DB::transaction(function () use ($proxyId, $scope, $type, $source, $observedAt, $durationMs, $result): int {
                // Serialize retention for one route on PostgreSQL; SQLite serializes writers.
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(173654921, hashtext(?))', [$scope]);
                }
                $id = DB::table(self::TABLE)->insertGetId([
                    'telegram_proxy_id' => $proxyId, 'scope' => $scope,
                    'route_type' => $type, 'source' => $source, 'observed_at' => $observedAt->utc(),
                    'duration_ms' => max(0, $durationMs), 'result' => json_encode($result, JSON_THROW_ON_ERROR),
                ]);
                $cutoff = DB::table(self::TABLE)->where('scope', $scope)->orderByDesc('id')->offset(self::RETAIN)->value('id');
                if ($cutoff !== null) {
                    DB::table(self::TABLE)->where('scope', $scope)->where('id', '<=', $cutoff)->delete();
                }

                return (int) $id;
            }, 3);
        } catch (Throwable) {
            // Diagnostics must still be delivered if persistence is unavailable.
            // Never log a database exception or its query bindings here.
            return null;
        }
    }

    public function recent(?int $proxyId, bool $worker = false, ?int $before = null): array
    {
        $rows = DB::table(self::TABLE)->where('scope', $this->scope($proxyId, $worker))
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get();
        $items = $rows->take(self::PAGE_SIZE)->map(fn ($row) => [
            'id' => (int) $row->id, 'route_type' => $row->route_type,
            'source' => $row->source, 'observed_at' => Carbon::parse($row->observed_at, 'UTC')->toIso8601String(),
            'duration_ms' => (int) $row->duration_ms,
            'result' => json_decode($row->result, true, flags: JSON_THROW_ON_ERROR),
        ])->values()->all();

        return ['items' => $items, 'next_before' => $rows->count() > self::PAGE_SIZE ? end($items)['id'] : null];
    }
}
