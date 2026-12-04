<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\UpdateWorkerResourceMode;
use App\Domains\Telegram\Http\Requests\UpdateWorkerResourceModeRequest;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Http\JsonResponse;

final class WorkerResourceModeController
{
    public function show(): JsonResponse
    {
        return response()->json(['mode' => TelegramWorkerSettings::query()->whereKey(1)->value('resource_mode') ?? 'manual'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(UpdateWorkerResourceModeRequest $request, UpdateWorkerResourceMode $update): JsonResponse
    {
        $data = $request->toDto();
        $update->handle($data);

        return response()->json(['mode' => $data->mode])->header('Cache-Control', 'private, no-store');
    }
}
