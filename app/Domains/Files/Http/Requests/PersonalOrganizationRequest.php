<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\PersonalOrganizationData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PersonalOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $op = $this->input('operation');

        return [
            'operation' => ['required', Rule::in(['star_files', 'star_directory', 'pin_directory', 'record_open', 'create_collection', 'rename_collection', 'delete_collection', 'add_files', 'remove_files', 'clear_recent'])],
            'file_ids' => [Rule::requiredIf(in_array($op, ['star_files', 'record_open', 'add_files', 'remove_files'], true)), 'array', 'min:1', 'max:'.($op === 'record_open' ? 1 : 100)],
            'file_ids.*' => ['integer', 'min:1', 'distinct'],
            'directory_id' => [Rule::requiredIf(in_array($op, ['star_directory', 'pin_directory'], true)), 'nullable', 'integer', 'min:1'],
            'collection_id' => [Rule::requiredIf(in_array($op, ['rename_collection', 'delete_collection', 'add_files', 'remove_files'], true)), 'nullable', 'integer', 'min:1'],
            'name' => [Rule::requiredIf(in_array($op, ['create_collection', 'rename_collection'], true)), 'nullable', 'string', 'max:100', 'regex:/^[^\x00-\x1f\x7f]+$/u'],
            'enabled' => [Rule::requiredIf(in_array($op, ['star_files', 'star_directory', 'pin_directory'], true)), 'boolean'],
        ];
    }

    public function toDto(): PersonalOrganizationData
    {
        return new PersonalOrganizationData(
            $this->validated('operation'),
            array_values(array_map(intval(...), $this->validated('file_ids', []))),
            $this->integer('directory_id') ?: null,
            $this->integer('collection_id') ?: null,
            $this->validated('name'),
            $this->boolean('enabled'),
        );
    }
}
