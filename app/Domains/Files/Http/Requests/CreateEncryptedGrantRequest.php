<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\EncryptedGrantData;
use Illuminate\Foundation\Http\FormRequest;

class CreateEncryptedGrantRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid', 'regex:/^[a-f0-9-]{36}$/D'],
            'file_id' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'recipient_id' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'sender_card' => ['required', 'string', 'max:8192'],
            'recipient_card' => ['required', 'string', 'max:8192'],
            'sender_digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'recipient_digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'signed_envelope' => ['required', 'string', 'max:8192'],
            'collection_context' => ['sometimes', 'nullable', 'array', 'list', 'size:4'],
            'collection_context.*' => ['required', 'uuid', 'regex:/^[a-f0-9-]{36}$/D'],
            'presentation_manifest' => ['required', 'string', 'max:8192'],
            'metadata_sidecar' => ['present', 'nullable', 'array:header,ciphertext,signed_envelope', 'required_array_keys:header,ciphertext,signed_envelope'],
            'metadata_sidecar.header' => ['required_with:metadata_sidecar', 'string', 'size:88'],
            'metadata_sidecar.ciphertext' => ['required_with:metadata_sidecar', 'string', 'max:22032'],
            'metadata_sidecar.signed_envelope' => ['required_with:metadata_sidecar', 'string', 'max:8192'],
            'expires_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z', 'after:now', 'before_or_equal:'.now()->addDays(30)->toISOString()],
            'download_limit' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function toDto(): EncryptedGrantData
    {
        return new EncryptedGrantData($this->validated());
    }
}
