<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\SetConnectionQuota;
use App\Domains\Files\Http\Requests\ConnectionQuotaRequest;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Http\Response;

class ConnectionQuotaController
{
    public function __invoke(ConnectionQuotaRequest $request, TelegramConnection $telegramConnection, SetConnectionQuota $action): Response
    {
        $action->handle($request->user(), $telegramConnection->id, $request->toDto());

        return response()->noContent();
    }
}
