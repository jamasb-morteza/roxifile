<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Data\PersonalTelegramQuotaData;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePersonalTelegramQuotaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage-users');
    }

    public function rules(): array
    {
        return ['default_personal_account_limit' => ['required', 'integer', 'min:0', 'max:2147483647']];
    }

    public function toDto(): PersonalTelegramQuotaData
    {
        return new PersonalTelegramQuotaData((int) $this->validated('default_personal_account_limit'));
    }
}
