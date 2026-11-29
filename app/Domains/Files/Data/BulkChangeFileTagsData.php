<?php

namespace App\Domains\Files\Data;

final readonly class BulkChangeFileTagsData
{
    /**
     * @param  list<int>  $fileIds
     * @param  list<string>  $tags
     * @param  list<string>  $replacementTags
     */
    public function __construct(public array $fileIds, public array $tags, public array $replacementTags = []) {}
}
