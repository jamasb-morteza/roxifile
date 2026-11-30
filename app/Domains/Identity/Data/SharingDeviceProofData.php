<?php

namespace App\Domains\Identity\Data;

readonly class SharingDeviceProofData
{
    public function __construct(
        public string $challengeId,
        public string $proof,
    ) {}
}
