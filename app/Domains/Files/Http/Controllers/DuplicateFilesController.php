<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageDuplicateFiles;
use App\Domains\Files\Http\Requests\CleanupDuplicatesRequest;
use App\Domains\Files\Models\File;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DuplicateFilesController
{
    use AuthorizesRequests;

    public function index(Request $request, File $file, ManageDuplicateFiles $action): JsonResponse
    {
        $this->authorize('view', $file);

        return response()->json($action->preview($request->user(), $file));
    }

    public function store(CleanupDuplicatesRequest $request, File $file, ManageDuplicateFiles $action): JsonResponse
    {
        return response()->json($action->cleanup($request->user(), $file, $request->toDto()));
    }
}
