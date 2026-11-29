<?php

namespace App\Domains\Telegram\Data;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Controller→action contract for connecting a Telegram Bot (spec §6).
 */
final readonly class CreateBotConnectionData
{
    public function __construct(
        public string $name,
        public string $token,
        public ?int $proxyId = null,
        public bool $proxyBypass = false,
    ) {}

    public static function fromRequest(FormRequest $request): self
    {
        return new self(
            name: (string) $request->string('name'),
            token: (string) $request->string('token'),
            proxyId: $request->validated('telegram_proxy_id') === null ? null : (int) $request->validated('telegram_proxy_id'),
            proxyBypass: $request->boolean('proxy_bypass'),
        );
    }
}
