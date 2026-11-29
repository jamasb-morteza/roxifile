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
            $proxy->save();
        });
    }

    public function delete(TelegramProxy $proxy): void
    {
        DB::transaction(function () use ($proxy): void {
            $proxy = TelegramProxy::query()->lockForUpdate()->findOrFail($proxy->id);
            if (TelegramConnection::withTrashed()->where('telegram_proxy_id', $proxy->id)->exists()
                || TelegramWorkerSettings::query()->where('telegram_proxy_id', $proxy->id)->exists()) {
                throw ValidationException::withMessages(['proxy' => 'Remove this proxy from its connections and worker default before deleting it.']);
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
            $settings = TelegramWorkerSettings::query()->firstOrNew(['id' => 1]);
            $settings->forceFill([
                'telegram_proxy_id' => $proxyId, 'proxy_type' => null, 'proxy_host' => null,
                'proxy_port' => null, 'proxy_username' => null, 'proxy_password' => null,
            ])->save();
        });
    }
}
