<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\SaveTextVersion;
use App\Domains\Files\Http\Requests\SaveTextVersionRequest;
use App\Domains\Files\Models\File;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TextVersionController
{
    use AuthorizesRequests;

    public function store(SaveTextVersionRequest $request, File $file, SaveTextVersion $action): JsonResponse
    {
        return response()->json($action->reserve($request->user(), $file, $request->toDto()), 202);
    }

    public function publish(Request $request, File $file, int $operation, SaveTextVersion $action): JsonResponse
    {
        $this->authorize('update', $file);

        return response()->json($action->publish($request->user(), $file, $operation));
    }
}
