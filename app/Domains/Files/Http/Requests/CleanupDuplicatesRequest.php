<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\CleanupDuplicatesData;
use Illuminate\Foundation\Http\FormRequest;

class CleanupDuplicatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('delete', $this->route('file')) ?? false;
    }

    public function rules(): array
    {
        return [
            'keep_id' => ['required', 'integer', 'min:1'],
            'file_ids' => ['required', 'array', 'min:1', 'max:99'],
            'file_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'confirmed' => ['required', 'accepted'],
        ];
    }

    public function toDto(): CleanupDuplicatesData
    {
        return new CleanupDuplicatesData($this->integer('keep_id'), array_values(array_map(intval(...), $this->validated('file_ids'))), $this->validated('fingerprint'));
    }
}
