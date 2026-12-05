<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\BulkRenameFiles;
use App\Domains\Files\Http\Requests\BulkRenameFilesRequest;
use Illuminate\Http\JsonResponse;

class BulkRenameFilesController
{
    public function __invoke(BulkRenameFilesRequest $request, BulkRenameFiles $action): JsonResponse
    {
        return response()->json(['renamed' => $action->handle($request->user(), $request->toDto())]);
    }
}
