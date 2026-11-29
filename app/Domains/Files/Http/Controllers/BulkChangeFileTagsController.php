<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\BulkChangeFileTags;
use App\Domains\Files\Http\Requests\BulkChangeFileTagsRequest;
use Illuminate\Http\JsonResponse;

class BulkChangeFileTagsController
{
    public function __invoke(BulkChangeFileTagsRequest $request, BulkChangeFileTags $action): JsonResponse
    {
        return response()->json(['updated' => $action->handle($request->user(), $request->toDto())]);
    }
}
