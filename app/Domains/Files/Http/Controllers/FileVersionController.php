<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageFileVersions;
use App\Domains\Files\Http\Requests\ChangeFileVersionRequest;
use App\Domains\Files\Models\File;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FileVersionController
{
    use AuthorizesRequests;

    public function index(Request $request, File $file, ManageFileVersions $action): JsonResponse
    {
        $this->authorize('view', $file);

        return response()->json($action->history($request->user(), $file));
    }

    public function update(ChangeFileVersionRequest $request, File $file, ManageFileVersions $action): JsonResponse
    {
        return response()->json($action->change($request->user(), $file, $request->toDto()));
    }
}
