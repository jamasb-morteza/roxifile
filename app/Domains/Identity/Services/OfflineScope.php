<?php

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Models\User;

class OfflineScope
{
    /** @return array{instance: string, account: string} */
    public function forUser(User $user): array
    {
        $key = (string) config('app.key');
        $instance = hash_hmac('sha256', 'roxifile-offline-instance-v1:'.config('app.offline_instance_id'), $key);

        return [
            'instance' => $instance,
            'account' => hash_hmac('sha256', 'roxifile-offline-account-v1:'.$instance.':'.$user->id.':'.$user->created_at?->toISOString(), $key),
        ];
    }
}
