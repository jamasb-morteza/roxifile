<?php

namespace App\Domains\Telegram\Runtime;

class MusicDiscoveryCapability
{
    public static function create(int $accountId, int $userId, int $expires, string $scope = 'dialogs'): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new \RuntimeException('Worker capability key is missing.');
        }

        return hash_hmac('sha256', "music-discovery:{$accountId}:{$userId}:{$expires}:{$scope}", $key);
    }

    public static function matches(int $accountId, int $userId, int $expires, ?string $token, string $scope = 'dialogs'): bool
    {
        return $token !== null && $expires >= time() && $expires <= time() + 60
            && hash_equals(self::create($accountId, $userId, $expires, $scope), $token);
    }
}
