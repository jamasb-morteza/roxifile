<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Data\ManageTelegramProxyData;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageTelegramProxies
{
    public function save(?TelegramProxy $proxy, ManageTelegramProxyData $data): void
    {
        DB::transaction(function () use ($proxy, $data): void {
            $proxy = $proxy === null ? new TelegramProxy : TelegramProxy::query()->lockForUpdate()->findOrFail($proxy->id);
            $proxy->fill(['name' => $data->name, 'type' => $data->type, 'host' => $data->host, 'port' => $data->port]);
            if ($data->clearCredentials || $data->username !== null) {
                $proxy->username = $data->clearCredentials ? null : $data->username;
                $proxy->password = $data->clearCredentials ? null : $data->password;
            }
            if ($data->updateFallback) {
                if ($data->fallbackProxyId !== null) {
                    if ($proxy->exists && $proxy->id === $data->fallbackProxyId) {
                        throw ValidationException::withMessages(['fallback_proxy_id' => 'A proxy cannot be its own fallback.']);
                    }
                    TelegramProxy::query()->lockForUpdate()->findOrFail($data->fallbackProxyId);
                }
                $proxy->fallback_proxy_id = $data->fallbackProxyId;
            }
            $proxy->save();
        }, 3);
    }

    public function delete(TelegramProxy $proxy): void
    {
        DB::transaction(function () use ($proxy): void {
            $proxy = TelegramProxy::query()->lockForUpdate()->findOrFail($proxy->id);
            if (TelegramConnection::withTrashed()->where('telegram_proxy_id', $proxy->id)->exists()
                || TelegramWorkerSettings::query()->where('telegram_proxy_id', $proxy->id)->exists()
                || TelegramProxy::query()->where('fallback_proxy_id', $proxy->id)->exists()) {
                throw ValidationException::withMessages(['proxy' => 'Remove this proxy from its connections, fallback assignments and worker default before deleting it.']);
            }
            $proxy->delete();
        });
    }

    public function setDefault(?int $proxyId): void
    {
        DB::transaction(function () use ($proxyId): void {
            if ($proxyId !== null) {
                TelegramProxy::query()->lockForUpdate()->findOrFail($proxyId);
            }
            $settings = TelegramWorkerSettings::lockedSingleton();
            $settings->forceFill([
                'telegram_proxy_id' => $proxyId, 'proxy_type' => null, 'proxy_host' => null,
                'proxy_port' => null, 'proxy_username' => null, 'proxy_password' => null,
            ])->save();
        });
    }
}
