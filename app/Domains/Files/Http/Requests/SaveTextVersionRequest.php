<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\SaveTextVersionData;
use Illuminate\Foundation\Http\FormRequest;

class SaveTextVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('file')) ?? false;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.min(256, (int) config('telegram.storage.max_upload_kib', 204800))],
            'request_id' => ['required', 'uuid'],
            'expected_revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'expected_checksum' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): SaveTextVersionData
    {
        return new SaveTextVersionData($this->file('file'), strtolower($this->validated('request_id')), $this->integer('expected_revision'), $this->validated('expected_checksum'));
    }
}
