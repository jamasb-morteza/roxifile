<?php

namespace App\Domains\Files\Models;

use App\Domains\Identity\Models\User;
use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $color
 * @property string|null $icon
 * @property string|null $description
 * @property string|null $category
 * @property int|null $parent_id
 * @property-read Collection<int, TagAlias> $aliases
 * @property-read int $files_count
 * @property-read int $directories_count
 * @property-read Collection<int, Directory> $directories
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User $user
 * @property-read Collection<int, File> $files
 */
#[UseFactory(TagFactory::class)]
#[Fillable(['user_id', 'name', 'color', 'icon', 'description', 'category', 'parent_id'])]
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory, SoftDeletes;

    public const ICONS = ['tag', 'folder', 'music', 'image', 'file-text', 'briefcase', 'heart', 'star', 'book', 'code', 'archive', 'flag'];

    /** @return array{id: int, name: string, color: ?string, icon: ?string, description: ?string, category: ?string, parent_id: ?int, aliases: list<string>} */
    public function organizationData(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'color' => $this->color,
            'icon' => $this->icon,
            'description' => $this->description,
            'category' => $this->category,
            'parent_id' => $this->parent_id,
            'aliases' => $this->aliases->pluck('name')->values()->all(),
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<TagAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(TagAlias::class)->orderBy('name');
    }

    /** @return BelongsToMany<Directory, $this> */
    public function directories(): BelongsToMany
    {
        return $this->belongsToMany(Directory::class, 'directory_tags');
    }

    /** @return BelongsToMany<File, $this> */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'file_tags');
    }
}
