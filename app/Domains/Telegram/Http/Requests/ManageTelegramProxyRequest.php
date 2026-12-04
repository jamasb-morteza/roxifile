<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\ManageTelegramProxyData;
use App\Domains\Telegram\Models\TelegramProxy;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManageTelegramProxyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('start-telegram-worker');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $proxy = $this->route('proxy');
        $name = Rule::unique('telegram_proxies', 'name');
        if ($proxy instanceof TelegramProxy) {
            $name->ignore($proxy);
        }

        return [
            'name' => ['required', 'string', 'max:100', $name],
            'type' => ['required', Rule::in(['socks5', 'http'])],
            'host' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_IP) === false && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    $fail('Enter a valid hostname or IP address.');
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'required_with:password', 'string', 'max:255'],
            'password' => ['nullable', 'required_with:username', 'string', 'max:1024'],
            'clear_credentials' => ['sometimes', 'boolean'],
            'fallback_proxy_id' => ['sometimes', 'nullable', 'integer', 'exists:telegram_proxies,id', Rule::notIn([$proxy instanceof TelegramProxy ? $proxy->id : 0])],
        ];
    }

    public function toDto(): ManageTelegramProxyData
    {
        return new ManageTelegramProxyData(
            $this->validated('name'), $this->validated('type'), $this->validated('host'),
            (int) $this->validated('port'), $this->validated('username'), $this->validated('password'),
            $this->boolean('clear_credentials'),
            $this->validated('fallback_proxy_id') === null ? null : (int) $this->validated('fallback_proxy_id'),
            array_key_exists('fallback_proxy_id', $this->validated()),
        );
    }
}
