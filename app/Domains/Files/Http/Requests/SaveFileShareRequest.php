<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\FileShareData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveFileShareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'name' => ['required', 'string', 'max:100'],
            'kind' => [$create ? 'required' : 'prohibited', Rule::in(['files', 'folder'])],
            'file_ids' => [$create ? 'required_if:kind,files' : 'prohibited', 'nullable', 'array', 'list', 'max:100'],
            'file_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'directory_id' => [$create ? 'required_if:kind,folder' : 'prohibited', 'nullable', 'integer', 'min:1'],
            'audience' => ['required', Rule::in(['link', 'recipient'])],
            'recipient_email' => ['required_if:audience,recipient', 'nullable', 'email', 'max:255'],
            'permission' => ['required', Rule::in(['viewer', 'downloader'])],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'download_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'password' => ['nullable', 'string', 'min:8', 'max:72'],
            'clear_password' => ['sometimes', 'boolean'],
        ];
    }

    public function toDto(): FileShareData
    {
        return new FileShareData($this->validated());
    }
}
