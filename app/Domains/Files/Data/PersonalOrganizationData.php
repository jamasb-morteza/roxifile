<?php

namespace App\Domains\Files\Data;

final readonly class PersonalOrganizationData
{
    /** @param list<int> $fileIds */
    public function __construct(
        public string $operation,
        public array $fileIds,
        public ?int $directoryId,
        public ?int $collectionId,
        public ?string $name,
        public bool $enabled,
    ) {}
}
