<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Data\UpdateTelegramWorkerSettingsData;
use App\Domains\Telegram\Models\TelegramWorkerSettings;

class UpdateTelegramWorkerSettings
{
    public function handle(UpdateTelegramWorkerSettingsData $data): TelegramWorkerSettings
    {
        $settings = TelegramWorkerSettings::query()->firstOrNew(['id' => 1]);
        $proxy = $data->proxy;

        $settings->telegram_proxy_id = null;
        $settings->proxy_type = $proxy['type'];
        $settings->proxy_host = $proxy['host'];
        $settings->proxy_port = $proxy['port'];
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
    }
}
