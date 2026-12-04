<?php

namespace App\Domains\Telegram\Data;

final readonly class UpdateWorkerResourceModeData
{
    public function __construct(public string $mode) {}
}
