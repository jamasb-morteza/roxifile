<?php

namespace App\Domains\Identity\Data;

readonly class SharingContactStatusData
{
    public function __construct(
        public int $recipientId,
        public string $fingerprint,
        public string $digest,
    ) {}
}
