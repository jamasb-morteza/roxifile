<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\UpdateTelegramConnectionData;

class AdminUpdateTelegramConnectionRequest extends UpdateTelegramConnectionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...parent::rules(), 'telegram_proxy_id' => ['sometimes', 'nullable', 'integer', 'exists:telegram_proxies,id']];
    }

    public function toDto(): UpdateTelegramConnectionData
    {
        $data = parent::toDto();

        return new UpdateTelegramConnectionData(
            $data->name, $data->enabled, $data->syncCaptionTags,
            $this->validated('telegram_proxy_id') === null ? null : (int) $this->validated('telegram_proxy_id'),
            $this->has('telegram_proxy_id'),
        );
    }

    public function authorize(): bool
    {
        return $this->user()->can('administer-telegram-connections');
    }
}
