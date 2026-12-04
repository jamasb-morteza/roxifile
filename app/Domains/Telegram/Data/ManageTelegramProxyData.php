<?php

namespace App\Domains\Telegram\Data;

final readonly class ManageTelegramProxyData
{
    public function __construct(
        public string $name,
        public string $type,
        public string $host,
        public int $port,
        public ?string $username,
        public ?string $password,
        public bool $clearCredentials = false,
        public ?int $fallbackProxyId = null,
        public bool $updateFallback = false,
    ) {}
}
