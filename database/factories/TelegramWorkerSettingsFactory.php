<?php

namespace Database\Factories;

use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TelegramWorkerSettings> */
class TelegramWorkerSettingsFactory extends Factory
{
    public function definition(): array
    {
        return [
            'proxy_type' => 'socks5',
            'proxy_host' => fake()->ipv4(),
            'proxy_port' => 1080,
            'proxy_username' => null,
            'proxy_password' => null,
        ];
    }
}
