<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\SubmitFileRequestData;
use Illuminate\Foundation\Http\FormRequest;

class SubmitFileRequestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.(int) config('telegram.storage.max_upload_kib', 204800)],
            'sender_name' => ['nullable', 'string', 'max:100'],
            'directory_id' => ['prohibited'],
            'connection_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'encrypted' => ['prohibited'],
        ];
    }

    public function toDto(): SubmitFileRequestData
    {
        return new SubmitFileRequestData($this->file('file'), $this->validated('sender_name'));
    }
}
