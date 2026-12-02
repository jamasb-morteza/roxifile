<?php

namespace Database\Factories;

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ResumableUpload> */
class ResumableUploadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telegram_connection_id' => TelegramConnection::factory()->connected(),
            'user_id' => fn (array $attributes) => TelegramConnection::findOrFail($attributes['telegram_connection_id'])->user_id,
            'telegram_account_id' => fn (array $attributes) => TelegramConnection::findOrFail($attributes['telegram_connection_id'])->telegram_account_id,
            'telegram_chat_id' => fn (array $attributes) => TelegramConnection::findOrFail($attributes['telegram_connection_id'])->chat_id,
            'length' => 1024, 'offset' => 0, 'state' => 'receiving', 'filename' => 'fixture.bin',
            'upload_metadata' => '', 'expires_at' => now()->addDay(),
        ];
    }
}
