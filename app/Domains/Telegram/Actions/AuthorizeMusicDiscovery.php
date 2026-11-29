<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use Illuminate\Database\Eloquent\Builder;

class AuthorizeMusicDiscovery
{
    private function accounts(User $user): Builder
    {
        return TelegramAccount::query()->where('status', TelegramAccountStatus::Connected)
            ->where(function (Builder $query) use ($user): void {
                $query->where(function (Builder $personal) use ($user): void {
                    $personal->where('method', TelegramMethod::Personal)->where('is_system', false)
                        ->where('user_id', $user->id)
                        ->whereHas('connections', fn (Builder $connection) => $connection->where('user_id', $user->id)
                            ->where('method', TelegramMethod::Personal)->where('status', TelegramConnectionStatus::Connected)
                            ->where('encryption_mode', 'none'));
                });
                if ($user->isSuperAdmin()) {
                    $query->orWhere(fn (Builder $shared) => $shared->where('is_system', true)->where('method', TelegramMethod::Roxi));
                }
            });
    }

    public function options(User $user): array
    {
        return $this->accounts($user)->orderBy('name')->orderBy('id')->get()
            ->map(fn (TelegramAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'shared' => $account->is_system,
            ])->all();
    }

    public function account(User $user, int $accountId): TelegramAccount
    {
        return $this->accounts($user)->findOrFail($accountId);
    }
}
