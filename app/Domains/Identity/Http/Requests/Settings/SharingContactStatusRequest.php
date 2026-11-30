<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Data\SharingContactStatusData;
use Illuminate\Foundation\Http\FormRequest;

class SharingContactStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'recipient_id' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function toDto(): SharingContactStatusData
    {
        return new SharingContactStatusData((int) $this->validated('recipient_id'), $this->validated('fingerprint'), $this->validated('digest'));
    }
}
