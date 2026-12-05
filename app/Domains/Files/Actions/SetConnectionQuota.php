<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\ConnectionQuotaData;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Facades\DB;

class SetConnectionQuota
{
    public function handle(User $user, int $connectionId, ConnectionQuotaData $data): void
    {
        DB::transaction(function () use ($user, $connectionId, $data): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $connection = TelegramConnection::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($connectionId);
            abort_unless($connection->storage_quota_revision === $data->revision, 409, 'Quota settings changed. Refresh and retry.');
            $connection->forceFill([
                'storage_limit_bytes' => $data->limitBytes,
                'storage_warning_percent' => $data->warningPercent,
                'storage_quota_revision' => $connection->storage_quota_revision + 1,
            ])->save();
        });
    }
}
