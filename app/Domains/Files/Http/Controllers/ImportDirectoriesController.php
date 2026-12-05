<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ImportDirectories;
use App\Domains\Files\Http\Requests\ImportDirectoriesRequest;
use Illuminate\Http\JsonResponse;

class ImportDirectoriesController
{
    public function __invoke(ImportDirectoriesRequest $request, ImportDirectories $action): JsonResponse
    {
        return response()->json(['directories' => $action->handle($request->user(), $request->toDto())]);
    }
}
