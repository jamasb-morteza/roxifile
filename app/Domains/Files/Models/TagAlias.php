<?php

namespace App\Domains\Files\Models;

use Database\Factories\TagAliasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $tag_id
 * @property string $name
 */
#[UseFactory(TagAliasFactory::class)]
#[Fillable(['user_id', 'tag_id', 'name'])]
class TagAlias extends Model
{
    /** @use HasFactory<TagAliasFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return BelongsTo<Tag, $this> */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }
}
