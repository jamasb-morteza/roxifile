<?php

namespace App\Domains\Files\Data;

final readonly class TagData
{
    /** @param array{color?: ?string, icon?: ?string, description?: ?string, category?: ?string, parent_id?: ?int, aliases?: list<string>} $metadata */
    public function __construct(public string $name, public array $metadata = []) {}
}
