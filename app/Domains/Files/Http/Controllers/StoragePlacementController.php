<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageStoragePlacement;
use App\Domains\Files\Http\Requests\StoragePlacementRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StoragePlacementController
{
    public function index(Request $request, ManageStoragePlacement $action): JsonResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', (string) $request->header('X-Roxifile-Offline-Scope')) === 1, 403);

        return response()->json($action->snapshot($request->user()));
    }

    public function update(StoragePlacementRequest $request, ManageStoragePlacement $action): Response
    {
        $action->save($request->user(), $request->toDto());

        return response()->noContent();
    }
}
