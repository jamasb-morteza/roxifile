<?php

namespace App\Domains\Files\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PdfPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('view', $this->route('file')) ?? false)
            && preg_match('/^[a-f0-9]{64}$/D', (string) $this->header('X-Roxifile-Offline-Scope')) === 1;
    }

    public function rules(): array
    {
        return [
            'operation_id' => ['required', 'integer', 'min:1'],
            'mode' => ['required', Rule::in(['info', 'page', 'thumbnail', 'text'])],
            'page' => ['required_if:mode,page,thumbnail', 'integer', 'min:1', 'max:100'],
            'checksum' => ['required_unless:mode,info', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }
}
