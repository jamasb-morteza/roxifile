<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Identity\Models\User;

class CheckConnectionQuota
{
    /**
     * Must run inside the same transaction that creates the connection.
     * All creation paths lock the owner before counting existing connections.
     */
    public function lockOwnerWithCapacity(User $user): User
    {
        $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $this->assertCapacity($owner);

        return $owner;
    }

    public function assertCapacity(User $user): void
    {
        abort_if($user->deletion_requested_at !== null, 403, 'Account deletion is in progress.');

        $limit = $user->effectiveConnectionLimit();
        abort_if($limit !== null && $user->telegramConnections()->count() >= $limit, 409,
            'Your storage connection limit has been reached. Remove a connection or contact your administrator.');
    }
}
