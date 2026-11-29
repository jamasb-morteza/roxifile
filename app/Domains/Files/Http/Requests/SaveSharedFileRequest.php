<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\SaveSharedFileData;
use Illuminate\Foundation\Http\FormRequest;

class SaveSharedFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->email_verified_at !== null && $this->user()->deletion_requested_at === null;
    }

    public function rules(): array
    {
        return [
            'connection_id' => ['required', 'integer', 'min:1'],
            'directory_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1f\/\\\\]/u'],
            'request_id' => ['required', 'uuid'],
        ];
    }

    public function toDto(): SaveSharedFileData
    {
        return new SaveSharedFileData($this->integer('connection_id'), $this->integer('directory_id') ?: null, $this->validated('name'), $this->validated('request_id'));
    }
}
