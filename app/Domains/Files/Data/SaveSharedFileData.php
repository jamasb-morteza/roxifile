<?php

namespace App\Domains\Files\Data;

final readonly class SaveSharedFileData
{
    public function __construct(public int $connectionId, public ?int $directoryId, public ?string $name, public string $requestId) {}
}
