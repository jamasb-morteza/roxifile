<?php

namespace App\Domains\Identity\Data;

readonly class SharingContactCardData
{
    public function __construct(
        public string $fingerprint,
        public ?string $expected,
        public ?string $digest,
    ) {}
}
