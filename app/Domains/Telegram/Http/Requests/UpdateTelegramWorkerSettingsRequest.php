<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\UpdateTelegramWorkerSettingsData;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTelegramWorkerSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('start-telegram-worker') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['nullable', 'string', Rule::in(['socks5', 'http'])],
            'host' => [
                'nullable',
                'required_with:type',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (filter_var($value, FILTER_VALIDATE_IP) === false
                        && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                        $fail('Enter a valid proxy hostname or IP address.');
                    }
                },
            ],
            'port' => ['nullable', 'required_with:type', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'required_with:password', 'string', 'max:255'],
            'password' => ['nullable', 'required_with:username', 'string', 'max:1024'],
        ];
    }

    public function toDto(): UpdateTelegramWorkerSettingsData
    {
        $type = $this->validated('type');

        return new UpdateTelegramWorkerSettingsData([
            'type' => $type,
            'host' => $type ? $this->validated('host') : null,
            'port' => $type ? (int) $this->validated('port') : null,
            'username' => $type ? $this->validated('username') : null,
            'password' => $type ? $this->validated('password') : null,
        ]);
    }
}
