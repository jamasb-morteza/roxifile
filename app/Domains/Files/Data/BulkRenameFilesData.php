<?php

namespace App\Domains\Files\Data;

final readonly class BulkRenameFilesData
{
    /** @param list<array{id: int, name: string, expected_name: string}> $entries */
    public function __construct(public array $entries) {}
}
