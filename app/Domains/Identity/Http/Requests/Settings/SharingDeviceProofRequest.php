<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Data\SharingDeviceProofData;
use Illuminate\Foundation\Http\FormRequest;

class SharingDeviceProofRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'uuid'],
            'proof' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): SharingDeviceProofData
    {
        return new SharingDeviceProofData($this->validated('challenge_id'), $this->validated('proof'));
    }
}
