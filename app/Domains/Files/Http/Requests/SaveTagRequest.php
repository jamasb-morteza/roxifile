<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\TagData;
use App\Domains\Files\Models\Tag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        $tag = $this->route('tag');

        return $tag instanceof Tag
            ? ($this->user()?->can('update', $tag) ?? false)
            : $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:32'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'icon' => ['sometimes', 'nullable', Rule::in(Tag::ICONS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'category' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    public function toDto(): TagData
    {
        return new TagData($this->validated('name'), $this->safe()->only(['color', 'icon', 'description', 'category']));
    }
}
