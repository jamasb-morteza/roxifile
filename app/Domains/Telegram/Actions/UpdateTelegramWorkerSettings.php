<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Data\UpdateTelegramWorkerSettingsData;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Support\Facades\DB;

class UpdateTelegramWorkerSettings
{
    public function handle(UpdateTelegramWorkerSettingsData $data): TelegramWorkerSettings
    {
        return DB::transaction(function () use ($data): TelegramWorkerSettings {
            $settings = TelegramWorkerSettings::lockedSingleton();
            $proxy = $data->proxy;

            $settings->telegram_proxy_id = null;
            $settings->proxy_type = $proxy['type'];
            $settings->proxy_host = $proxy['host'];
            $port = $proxy['port'];
            if ($port !== null && ($port < 1 || $port > 65535)) {
                throw new \InvalidArgumentException('Proxy port must be between 1 and 65535.');
            }
            $settings->proxy_port = $port;
            if ($proxy['type'] === null) {
                $settings->proxy_username = null;
            } elseif (($proxy['username'] ?? '') !== '') {
                $settings->proxy_username = $proxy['username'];
            }
            if ($proxy['type'] === null || ($proxy['password'] ?? '') !== '') {
                $settings->proxy_password = $proxy['password'];
            }
            $settings->save();

            return $settings;
        });
    }
}
