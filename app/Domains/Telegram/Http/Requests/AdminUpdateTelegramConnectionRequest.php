<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\UpdateTelegramConnectionData;
use Illuminate\Validation\Rule;

class AdminUpdateTelegramConnectionRequest extends UpdateTelegramConnectionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'telegram_proxy_id' => ['sometimes', 'nullable', 'integer', 'exists:telegram_proxies,id', Rule::prohibitedIf(fn (): bool => $this->boolean('proxy_bypass'))],
            'proxy_bypass' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function toDto(): UpdateTelegramConnectionData
    {
        $data = parent::toDto();

        return new UpdateTelegramConnectionData(
            $data->name, $data->enabled, $data->syncCaptionTags,
            $this->validated('telegram_proxy_id') === null ? null : (int) $this->validated('telegram_proxy_id'),
            $this->hasAny(['telegram_proxy_id', 'proxy_bypass']),
            $this->boolean('proxy_bypass'),
            $data->description, $data->updateDescription,
        );
    }

    public function authorize(): bool
    {
        return $this->user()->can('administer-telegram-connections');
    }
}
