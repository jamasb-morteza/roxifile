<?php

namespace App\Domains\Telegram\Data;

final readonly class PersonalTelegramConnectionData
{
    public function __construct(public string $name, public ?string $phone, public ?string $description = null, public string $loginMethod = 'code', public ?int $proxyId = null, public bool $proxyBypass = false) {}
}
