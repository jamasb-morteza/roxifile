<?php

namespace App\Domains\Files\Data;

final readonly class CreateResumableUploadData
{
    /** @param array{version: int, salt: string, iv: string, ciphertext: string}|null $protectedMetadata */
    public function __construct(
        public int $length,
        public int $connectionId,
        public ?int $directoryId,
        public string $filename,
        public string $metadata,
        public ?string $encryptionHeader = null,
        public ?string $expectedSha256 = null,
        public ?array $protectedMetadata = null,
        public ?string $plaintextMime = null,
    ) {}
}
