<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\UpdateRoxiSharing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UpdateRoxiSharingController
{
    public function __invoke(Request $request, UpdateRoxiSharing $action): JsonResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $action->handle($request->boolean('enabled'));

        return response()->json(['enabled' => $request->boolean('enabled')]);
    }
}
