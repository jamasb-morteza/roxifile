<?php

namespace App\Domains\Files\Data;

final readonly class ImportDirectoriesData
{
    /** @param list<string> $paths */
    public function __construct(public ?int $parentId, public array $paths) {}
}
