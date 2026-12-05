<?php

namespace App\Domains\Files\Data;

use Illuminate\Http\UploadedFile;

final readonly class SaveTextVersionData
{
    public function __construct(
        public UploadedFile $file,
        public string $requestId,
        public int $expectedRevision,
        public string $expectedChecksum,
    ) {}
}
