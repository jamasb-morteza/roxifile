<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\FileRequestData;
use Illuminate\Foundation\Http\FormRequest;

class SaveFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->email_verified_at !== null && $this->user()->deletion_requested_at === null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'directory_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', 'min:1'],
            'connection_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', 'min:1'],
            'expires_at' => ['required', 'date', 'after:now', 'before_or_equal:'.now()->addYear()->toIso8601String()],
            'max_files' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_file_mib' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) floor(config('telegram.storage.max_upload_kib', 204800) / 1024))],
            'max_total_mib' => ['required', 'integer', 'min:1', 'max:102400', 'gte:max_file_mib'],
            'password' => ['nullable', 'string', 'min:8', 'max:72'],
            'clear_password' => ['sometimes', 'boolean'],
        ];
    }

    public function toDto(): FileRequestData
    {
        return new FileRequestData($this->validated());
    }
}
