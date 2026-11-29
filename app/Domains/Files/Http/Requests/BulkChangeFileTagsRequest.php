<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\BulkChangeFileTagsData;
use Illuminate\Foundation\Http\FormRequest;

class BulkChangeFileTagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file_ids' => ['required', 'array', 'min:1', 'max:100'],
            'file_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'tags' => ['required', 'array', 'min:1', 'max:20'],
            'tags.*' => ['required', 'string', 'max:32', 'distinct'],
            'replacement_tags' => ['present', 'array', 'max:20'],
            'replacement_tags.*' => ['required', 'string', 'max:32', 'distinct'],
        ];
    }

    public function toDto(): BulkChangeFileTagsData
    {
        return new BulkChangeFileTagsData(
            array_values(array_map(intval(...), $this->validated('file_ids'))),
            array_values($this->validated('tags')),
            array_values($this->validated('replacement_tags')),
        );
    }
}
