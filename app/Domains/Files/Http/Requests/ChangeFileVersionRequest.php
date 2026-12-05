<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\ChangeFileVersionData;
use Illuminate\Foundation\Http\FormRequest;

class ChangeFileVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('file')) ?? false;
    }

    public function rules(): array
    {
        return [
            'file_id' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'expected_current_file_id' => ['present', 'nullable', 'integer', 'min:1'],
            'operation' => ['required', 'in:append,restore'],
        ];
    }

    public function toDto(): ChangeFileVersionData
    {
        $current = $this->validated('expected_current_file_id');

        return new ChangeFileVersionData($this->integer('file_id'), $this->integer('expected_revision'), $current === null ? null : (int) $current, $this->validated('operation'));
    }
}
