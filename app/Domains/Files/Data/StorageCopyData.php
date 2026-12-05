<?php

namespace App\Domains\Files\Data;

final readonly class StorageCopyData
{
    public function __construct(public int $connectionId, public ?int $directoryId, public string $requestId, public array $entries, public bool $acceptObserved = false, public ?int $sourceDirectoryId = null, public ?string $treeFingerprint = null, public ?string $treeName = null) {}
}
