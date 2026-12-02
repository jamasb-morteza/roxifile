<?php

namespace App\Domains\Files\Data;

final readonly class CreateResumableUploadData
{
    public function __construct(
        public int $length,
        public int $connectionId,
        public ?int $directoryId,
        public string $filename,
        public string $metadata,
    ) {}
}
