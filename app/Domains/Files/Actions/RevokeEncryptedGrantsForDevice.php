<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Services\EncryptedGrantTransactions;
use Illuminate\Support\Facades\DB;

class RevokeEncryptedGrantsForDevice
{
    public function __construct(private readonly EncryptedGrantTransactions $transactions) {}

    /** Caller holds the affected account lock in the device/card retirement transaction. */
    public function handle(int $userId, string $fingerprint, ?string $digest = null): void
    {
        $grants = DB::table('encrypted_file_grants')->where(function ($query) use ($userId, $fingerprint, $digest): void {
            $query->where(function ($query) use ($userId, $fingerprint, $digest): void {
                $query->where('owner_id', $userId)->where('sender_fingerprint', $fingerprint)
                    ->when($digest !== null, fn ($query) => $query->where('sender_digest', $digest));
            })->orWhere(function ($query) use ($userId, $fingerprint, $digest): void {
                $query->where('recipient_id', $userId)->where('recipient_fingerprint', $fingerprint)
                    ->when($digest !== null, fn ($query) => $query->where('recipient_digest', $digest));
            });
        });

        // Retirement must also work when the candidate is disabled. This action
        // only removes delivery material; it cannot create or authorize grants.
        $this->transactions->retire($grants, $userId, $digest === null ? 'device_revoked' : 'contact_retired');
    }
}
