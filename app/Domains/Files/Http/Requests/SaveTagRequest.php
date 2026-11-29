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
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'aliases' => ['sometimes', 'array', 'max:20'],
            'aliases.*' => ['required', 'string', 'max:32', 'distinct'],
        ];
    }

    public function toDto(): TagData
    {
        $metadata = $this->safe()->only(['color', 'icon', 'description', 'category', 'parent_id', 'aliases']);
        if (isset($metadata['parent_id'])) {
            $metadata['parent_id'] = (int) $metadata['parent_id'];
        }

        return new TagData($this->validated('name'), $metadata);
    }
}
