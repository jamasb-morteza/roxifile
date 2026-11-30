<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\EncryptedGrantData;
use Illuminate\Foundation\Http\FormRequest;

class EncryptedGrantProofRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'uuid'],
            'proof' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): EncryptedGrantData
    {
        return new EncryptedGrantData($this->validated());
    }
}
