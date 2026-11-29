<?php

namespace App\Domains\Media\Http\Requests;

use App\Domains\Media\Data\SetMediaTagsData;
use Illuminate\Foundation\Http\FormRequest;

class SetMediaTagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'tag_ids' => ['present', 'array', 'list', 'max:100'],
            'tag_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    public function toDto(): SetMediaTagsData
    {
        return new SetMediaTagsData(array_values(array_map(intval(...), $this->validated('tag_ids'))));
    }
}
