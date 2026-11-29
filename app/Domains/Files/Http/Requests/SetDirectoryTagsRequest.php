<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\SetDirectoryTagsData;
use Illuminate\Foundation\Http\FormRequest;

class SetDirectoryTagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('directory')) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tag_ids' => ['present', 'array', 'max:100'],
            'tag_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    public function toDto(): SetDirectoryTagsData
    {
        return new SetDirectoryTagsData(array_values(array_map(intval(...), $this->validated('tag_ids'))));
    }
}
