<?php

namespace App\Domains\Files\Data;

final readonly class SavedFileSearchData
{
    /** @param array<string, mixed> $filters */
    public function __construct(public string $name, public string $kind, public array $filters) {}
}
