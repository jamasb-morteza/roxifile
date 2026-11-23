<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\UpdateTelegramWorkerSettings;
use App\Domains\Telegram\Http\Requests\UpdateTelegramWorkerSettingsRequest;
use Illuminate\Http\JsonResponse;

class UpdateTelegramWorkerSettingsController
{
    public function __invoke(
        UpdateTelegramWorkerSettingsRequest $request,
        UpdateTelegramWorkerSettings $update,
    ): JsonResponse {
        $settings = $update->handle($request->toDto());

        return response()->json([
            'type' => $settings->proxy_type,
            'host' => $settings->proxy_host,
            'port' => $settings->proxy_port,
            'username_configured' => filled($settings->proxy_username),
            'password_configured' => filled($settings->proxy_password),
        ]);
    }
}
