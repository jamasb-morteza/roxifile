<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\BulkRenameFilesData;
use Illuminate\Foundation\Http\FormRequest;

class BulkRenameFilesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'entries' => ['required', 'array', 'min:1', 'max:100'],
            'entries.*' => ['required', 'array:id,name,expected_name'],
            'entries.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'entries.*.name' => ['required', 'string', 'max:255'],
            'entries.*.expected_name' => ['required', 'string', 'max:255'],
        ];
    }

    public function toDto(): BulkRenameFilesData
    {
        return new BulkRenameFilesData(array_values(array_map(
            static fn (array $entry): array => ['id' => (int) $entry['id'], 'name' => $entry['name'], 'expected_name' => $entry['expected_name']],
            $this->validated('entries'),
        )));
    }
}
