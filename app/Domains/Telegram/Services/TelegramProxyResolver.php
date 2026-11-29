<?php

namespace App\Domains\Telegram\Services;

use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;

class TelegramProxyResolver
{
    /** @return array<string, mixed>|null */
    public function workerDefault(): ?array
    {
        return TelegramWorkerSettings::query()->find(1)?->proxyConfig();
    }

    /** @return array<string, mixed>|null */
    public function byId(?int $id): ?array
    {
        return $id === null ? $this->workerDefault() : TelegramProxy::query()->findOrFail($id)->proxyConfig();
    }

    /** @return array<string, mixed>|null */
    public function forConnection(TelegramConnection $connection): ?array
    {
        return $this->byId($connection->telegram_proxy_id);
    }

    /**
     * A bot's update stream and a personal MTProto session are account-scoped.
     * An account with mixed bot proxies uses the worker default for polling only.
     *
     * @return array<string, mixed>|null
     */
    public function forAccount(TelegramAccount $account): ?array
    {
        if (! in_array($account->method, [TelegramMethod::Bot, TelegramMethod::Personal], true)) {
            return $this->workerDefault();
        }

        $ids = $account->connections()->distinct()->pluck('telegram_proxy_id');

        return $ids->count() === 1 ? $this->byId($ids->first() === null ? null : (int) $ids->first()) : $this->workerDefault();
    }
}
