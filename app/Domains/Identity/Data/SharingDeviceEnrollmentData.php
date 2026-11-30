<?php

namespace App\Domains\Identity\Data;

readonly class SharingDeviceEnrollmentData
{
    public function __construct(
        public string $name,
        public string $publicKey,
        public string $fingerprint,
    ) {}
}
