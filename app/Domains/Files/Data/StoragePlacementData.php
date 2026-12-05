<?php

namespace App\Domains\Files\Data;

final readonly class StoragePlacementData
{
    public function __construct(public int $revision, public array $rules) {}
}
