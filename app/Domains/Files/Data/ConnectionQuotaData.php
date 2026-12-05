<?php

namespace App\Domains\Files\Data;

final readonly class ConnectionQuotaData
{
    public function __construct(
        public ?int $limitBytes,
        public int $warningPercent,
        public int $revision,
    ) {}
}
