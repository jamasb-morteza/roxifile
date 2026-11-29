<?php

namespace Database\Factories;

use App\Domains\Files\Models\Tag;
use App\Domains\Files\Models\TagAlias;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TagAlias> */
class TagAliasFactory extends Factory
{
    protected $model = TagAlias::class;

    public function definition(): array
    {
        return [
            'tag_id' => Tag::factory(),
            'user_id' => fn (array $attributes) => Tag::query()->findOrFail($attributes['tag_id'])->user_id,
            'name' => fake()->unique()->word(),
        ];
    }
}
