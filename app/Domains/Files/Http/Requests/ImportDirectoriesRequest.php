<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\ImportDirectoriesData;
use Illuminate\Foundation\Http\FormRequest;

class ImportDirectoriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'parent_id' => ['present', 'nullable', 'integer', 'min:1'],
            'paths' => ['required', 'array', 'min:1', 'max:500'],
            'paths.*' => ['required', 'string', 'max:255', 'distinct'],
        ];
    }

    public function toDto(): ImportDirectoriesData
    {
        $parent = $this->validated('parent_id');

        return new ImportDirectoriesData($parent === null ? null : (int) $parent, array_values($this->validated('paths')));
    }
}
