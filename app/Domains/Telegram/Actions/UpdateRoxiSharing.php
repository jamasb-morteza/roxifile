<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Models\TelegramAccount;
use Illuminate\Support\Facades\DB;

class UpdateRoxiSharing
{
    public function handle(bool $enabled): void
    {
        DB::transaction(function () use ($enabled): void {
            $account = app(EnsureRoxiAccount::class)();
            $account = TelegramAccount::query()->lockForUpdate()->findOrFail($account->id);
            $metadata = $account->metadata ?? [];
            $metadata['sharing_enabled'] = $enabled;
            $account->forceFill(['metadata' => $metadata])->save();
        });
    }
}
