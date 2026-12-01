<?php

namespace App\Domains\Identity\Http\Requests\Settings;

use App\Domains\Identity\Concerns\PasswordValidationRules;
use App\Domains\Identity\Concerns\ProfileValidationRules;
use App\Domains\Identity\Data\ManageUserData;
use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class ManageUserRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    public function authorize(): bool
    {
        return $this->user()->can('manage-users');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $target = $this->route('user');

        return [
            ...$this->profileRules($target instanceof User ? $target->id : null),
            'role' => ['required', 'in:super_admin,user'],
            'connection_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2147483647'],
            'personal_telegram_account_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2147483647'],
            'password' => $target instanceof User ? ['prohibited'] : $this->passwordRules(),
        ];
    }

    public function toDto(): ManageUserData
    {
        return new ManageUserData(
            name: $this->validated('name'),
            email: $this->validated('email'),
            isSuperAdmin: $this->validated('role') === 'super_admin',
            password: $this->validated('password'),
            connectionLimit: $this->validated('connection_limit') === null ? null : (int) $this->validated('connection_limit'),
            updateConnectionLimit: $this->has('connection_limit'),
            personalTelegramAccountLimit: $this->validated('personal_telegram_account_limit') === null ? null : (int) $this->validated('personal_telegram_account_limit'),
            updatePersonalTelegramAccountLimit: $this->has('personal_telegram_account_limit'),
        );
    }
}
