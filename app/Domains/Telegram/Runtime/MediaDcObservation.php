<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Advisory last-observed authenticated route; never used for routing or recovery. */
final class MediaDcObservation
{
    private const TTL = 300;

    private const REFRESH = 30;

    /** @var array<string, array{dc: int, at: int}> */
    private static array $recent = [];

    public static function record(TelegramConnection $connection, int $authorized): void
    {
        $dc = abs($authorized);
        if (! self::eligible($connection) || $dc < 1 || $dc > 5) {
            return;
        }

        try {
            $key = self::key($connection);
            $now = now()->timestamp;
            $prior = self::$recent[$key] ?? null;
            if ($prior !== null && $prior['dc'] === $dc && $now >= $prior['at'] && $now - $prior['at'] < self::REFRESH) {
                return;
            }
            // Bounded worker-local throttling; a changed DC refreshes immediately.
            if (count(self::$recent) >= 256 && ! isset(self::$recent[$key])) {
                array_shift(self::$recent);
            }
            if (Cache::put($key, ['dc' => $dc, 'at' => $now], self::TTL)) {
                self::$recent[$key] = ['dc' => $dc, 'at' => $now];
            }
        } catch (Throwable) {
            // Monitoring is best effort; never change transfer admission.
        }
    }

    /** @param iterable<TelegramConnection> $connections
     * @return array<int, array{dc: int, observed_at: string}>
     */
    public static function snapshots(iterable $connections): array
    {
        try {
            $keys = [];
            foreach ($connections as $connection) {
                if (self::eligible($connection)) {
                    $keys[$connection->id] = self::key($connection);
                }
            }
            if ($keys === []) {
                return [];
            }
            $values = Cache::many(array_values($keys));
            $result = [];
            $now = now();
            foreach ($keys as $id => $key) {
                $value = $values[$key] ?? null;
                if (! is_array($value) || ! is_int($value['dc'] ?? null) || $value['dc'] < 1 || $value['dc'] > 5
                    || ! is_int($value['at'] ?? null) || $value['at'] > $now->timestamp
                    || $now->timestamp - $value['at'] >= self::TTL) {
                    continue;
                }
                $result[$id] = ['dc' => $value['dc'], 'observed_at' => $now->copy()->setTimestamp($value['at'])->toIso8601String()];
            }

            return $result;
        } catch (Throwable) {
            return [];
        }
    }

    private static function eligible(TelegramConnection $connection): bool
    {
        return $connection->exists && ! $connection->trashed() && $connection->status === TelegramConnectionStatus::Connected && $connection->chat_id !== null
            && in_array($connection->method, [TelegramMethod::Personal, TelegramMethod::Roxi, TelegramMethod::Invite], true);
    }

    private static function key(TelegramConnection $connection): string
    {
        return 'telegram:dc-observation:v1:'.hash('sha256', serialize([
            $connection->id, $connection->user_id, $connection->telegram_account_id,
            $connection->chat_id, $connection->method->value, $connection->telegram_proxy_id, $connection->proxy_bypass,
        ]));
    }
}
