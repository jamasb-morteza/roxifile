<?php

namespace App\Domains\Telegram\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateBotConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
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
            'token' => ['required', 'string', 'min:10', 'max:64', 'regex:/^\d+:[A-Za-z0-9_-]+$/'],
        ];
    }
}
