<?php

namespace App\Domains\Files\Data;

readonly class EncryptedGrantData
{
    public function __construct(public array $attributes) {}
}
