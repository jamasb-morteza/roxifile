<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\PersonalTelegramConnectionData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartPersonalTelegramConnectionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'telegram_proxy_id' => $this->user()->isSuperAdmin()
                ? ['sometimes', 'nullable', 'integer', 'exists:telegram_proxies,id', Rule::prohibitedIf(fn (): bool => $this->boolean('proxy_bypass'))]
                : ['prohibited'],
            'proxy_bypass' => $this->user()->isSuperAdmin() ? ['sometimes', 'required', 'boolean'] : ['missing'],
            'name' => ['required', 'string', 'min:1', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'login_method' => ['sometimes', 'required', 'in:code,qr'],
            'phone' => ['exclude_if:login_method,qr', 'required_unless:login_method,qr', 'string', 'max:16', 'regex:/^\+[1-9][0-9]{5,14}$/'],
        ];
    }

    public function toDto(): PersonalTelegramConnectionData
    {
        return new PersonalTelegramConnectionData(
            $this->string('name')->trim()->toString(),
            $this->input('login_method') === 'qr' ? null : $this->string('phone')->trim()->toString(),
            $this->filled('description') ? $this->string('description')->trim()->toString() : null,
            $this->string('login_method', 'code')->toString(),
            $this->validated('telegram_proxy_id') === null ? null : (int) $this->validated('telegram_proxy_id'),
            $this->boolean('proxy_bypass'),
        );
    }

    public function messages(): array
    {
        return ['phone.regex' => 'Enter a valid phone number with its country code.'];
    }
}
