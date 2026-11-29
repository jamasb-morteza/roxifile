<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\ManagePersonalTelegramConnection;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PollPersonalTelegramLoginController
{
    public function __invoke(Request $request, TelegramConnection $connection, ManagePersonalTelegramConnection $action): JsonResponse
    {
        $connection = $action->pollLogin($request->user(), $connection->id);
        $step = $connection->metadata['personal_login_step'] ?? null;
        $qr = null;

        if (in_array($step, ['awaiting_qr', 'checking_qr'], true)) {
            $credentials = json_decode((string) $connection->account->credentials, true);

            if (is_array($credentials) && isset($credentials['svg'], $credentials['expiry']) && $credentials['expiry'] > time()) {
                $qr = 'data:image/svg+xml;base64,'.base64_encode($credentials['svg']);
            }
        }

        return response()->json([
            'step' => $step,
            'status' => $connection->status->value,
            'error' => $connection->last_error,
            'qr' => $qr,
        ])->header('Cache-Control', 'no-store, private');
    }
}
