<?php

namespace App\Domains\Files\Data;

final readonly class ChangeFileVersionData
{
    public function __construct(
        public int $fileId,
        public int $expectedRevision,
        public ?int $expectedCurrentFileId,
        public string $operation,
    ) {}
}
