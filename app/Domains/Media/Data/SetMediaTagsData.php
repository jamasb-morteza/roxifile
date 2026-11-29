<?php

namespace App\Domains\Media\Data;

final readonly class SetMediaTagsData
{
    /** @param list<int> $tagIds */
    public function __construct(public array $tagIds) {}
}
