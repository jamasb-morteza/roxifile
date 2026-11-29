<?php

namespace App\Domains\Files\Data;

final readonly class SetDirectoryTagsData
{
    /** @param list<int> $tagIds */
    public function __construct(public array $tagIds) {}
}
