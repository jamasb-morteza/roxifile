<?php

namespace App\Domains\Files\Data;

final readonly class FileRequestData
{
    public function __construct(public array $attributes) {}
}
