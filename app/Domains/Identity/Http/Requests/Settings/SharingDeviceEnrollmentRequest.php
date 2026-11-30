<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Data\SharingDeviceEnrollmentData;
use Illuminate\Foundation\Http\FormRequest;

class SharingDeviceEnrollmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'public_key' => ['required', 'string', 'max:1024', 'regex:/^[A-Za-z0-9+\/=]+$/D'],
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): SharingDeviceEnrollmentData
    {
        return new SharingDeviceEnrollmentData($this->validated('name'), $this->validated('public_key'), $this->validated('fingerprint'));
    }
}
