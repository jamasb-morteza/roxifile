<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Data\UpdateWorkerResourceModeData;
use Illuminate\Support\Facades\DB;

final class UpdateWorkerResourceMode
{
    public function handle(UpdateWorkerResourceModeData $data): void
    {
        // Do not overwrite proxy settings or encrypted credentials.
        DB::table('telegram_worker_settings')->upsert([
            ['id' => 1, 'resource_mode' => $data->mode, 'created_at' => now(), 'updated_at' => now()],
        ], ['id'], ['resource_mode', 'updated_at']);
    }
}
