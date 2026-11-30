<?php

namespace App\Domains\Files\Actions;

use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class ManageOfflineRecoveryAnchor
{
    /** @return array{digest: ?string, revoked: bool} */
    public function read(int $userId, string $scope, string $manifest): array
    {
        $row = DB::table('offline_recovery_anchors')->where('user_id', $userId)->where('manifest_id', $manifest)->first();
        abort_if($row && $row->scope !== $scope, 409, 'Offline recovery scope changed.');

        return ['digest' => $row?->digest, 'revoked' => (bool) $row?->revoked];
    }

    /** @return array{digest: ?string, revoked: bool} */
    public function update(int $userId, string $scope, string $manifest, ?string $expected, string $digest, bool $revoke): array
    {
        return DB::transaction(function () use ($userId, $scope, $manifest, $expected, $digest, $revoke): array {
            // Serialize even the first registration; no insert race on absent rows.
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $current = $this->read($userId, $scope, $manifest);
            if ($current['digest'] === $digest && $current['revoked'] === $revoke) {
                return $current;
            }
            abort_if($current['revoked'] || $current['digest'] !== $expected, 409, 'Offline recovery manifest is stale or revoked.');
            abort_if($revoke && $expected !== null && $digest !== $expected, 422);
            abort_if($current['digest'] === null && DB::table('offline_recovery_anchors')->where('user_id', $userId)->count() >= 1000, 422, 'Offline recovery anchor limit reached.');

            DB::table('offline_recovery_anchors')->updateOrInsert(
                ['user_id' => $userId, 'manifest_id' => $manifest],
                ['scope' => $scope, 'digest' => $digest, 'revoked' => $revoke],
            );

            return ['digest' => $digest, 'revoked' => $revoke];
        });
    }
}
