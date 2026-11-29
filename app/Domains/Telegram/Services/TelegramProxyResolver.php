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
    public function byId(?int $id, bool $bypass = false): ?array
    {
        if ($bypass) {
            return null;
        }

        return $id === null ? $this->workerDefault() : TelegramProxy::query()->findOrFail($id)->proxyConfig();
    }

    /** @return array<string, mixed>|null */
    public function forConnection(TelegramConnection $connection): ?array
    {
        return $this->byId($connection->telegram_proxy_id, $connection->proxy_bypass);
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

        $choices = $account->connections()->distinct()->get(['telegram_proxy_id', 'proxy_bypass']);
        if ($choices->count() !== 1) {
            return $this->workerDefault();
        }

        $choice = $choices->firstOrFail();

        return $this->forConnection($choice);
    }
}
