<?php

namespace App\Domains\Telegram\Data;

readonly class UpdateTelegramWorkerSettingsData
{
    /** @param array{type: string|null, host: string|null, port: int|null, username: string|null, password: string|null} $proxy */
    public function __construct(public array $proxy) {}
}
