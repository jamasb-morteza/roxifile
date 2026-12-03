<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Models\ResumableUpload;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coordinator admission, not a count of physical sockets or vendor RPCs.
 * Call under the same short transaction as the parent lease acquisition.
 * A crashed coordinator retains its weighted reservation until lease expiry.
 */
final class ResumableForwardCapacity
{
    /** @return array{remaining:int, account_limit:int, used:array<int,int>, sequence:int} */
    public function lockAndSnapshot(): array
    {
        // Same lock order as ingress capacity admission: gate before rows.
        // No network IO or user locks while this gate is held.
        $gate = DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
        if ($gate === null) {
            throw new RuntimeException('Upload capacity lock missing.');
        }
        $used = ResumableUpload::query()->where('telegram_lease_expires_at', '>', now())
            ->selectRaw('telegram_account_id, sum(telegram_lease_slots) as slots')
            ->groupBy('telegram_account_id')->pluck('slots', 'telegram_account_id')
            ->map(static fn ($slots): int => (int) $slots)->all();
        $global = $this->budget('global', 16);
        $account = $this->budget('account', 10);

        return ['remaining' => max(0, $global - array_sum($used)), 'account_limit' => $account,
            'used' => $used, 'sequence' => (int) $gate->claim_sequence];
    }

    public function availableFor(array $capacity, int $accountId): int
    {
        return max(0, min($capacity['remaining'], $capacity['account_limit'] - ($capacity['used'][$accountId] ?? 0)));
    }

    public function nextOrder(int $sequence): int
    {
        $next = $sequence + 1;
        if (DB::table('resumable_upload_capacity')->where('id', 1)->where('claim_sequence', $sequence)
            ->update(['claim_sequence' => $next]) !== 1) {
            throw new RuntimeException('Forward capacity gate lost.');
        }

        return $next;
    }

    private function budget(string $scope, int $default): int
    {
        $total = max(1, min(128, (int) config("resumable-upload.max_{$scope}_parts", $default)));
        $reserve = max(0, min($total - 1, (int) config("resumable-upload.reserved_{$scope}_parts", 2)));

        return $total - $reserve;
    }
}
