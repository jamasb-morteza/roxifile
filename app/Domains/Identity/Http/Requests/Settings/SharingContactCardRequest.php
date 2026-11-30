<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Data\SharingContactCardData;
use Illuminate\Foundation\Http\FormRequest;

class SharingContactCardRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'expected' => ['present', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'digest' => ['present', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): SharingContactCardData
    {
        return new SharingContactCardData($this->validated('fingerprint'), $this->validated('expected'), $this->validated('digest'));
    }
}
