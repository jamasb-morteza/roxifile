<?php

namespace App\Domains\Files\Data;

final readonly class CleanupDuplicatesData
{
    /** @param list<int> $fileIds */
    public function __construct(public int $keepId, public array $fileIds, public string $fingerprint) {}
}
