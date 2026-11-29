<?php

namespace Database\Factories;

use App\Domains\Telegram\Models\TelegramProxy;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TelegramProxy> */
class TelegramProxyFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->word(), 'type' => 'socks5', 'host' => 'proxy.example.test', 'port' => 1080];
    }
}
