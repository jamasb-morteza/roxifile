<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageSavedFileSearches;
use App\Domains\Files\Http\Requests\SaveFileSearchRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SavedFileSearchController
{
    public function index(Request $request, ManageSavedFileSearches $searches): JsonResponse
    {
        return response()->json(['views' => $searches->list($request->user())]);
    }

    public function store(SaveFileSearchRequest $request, ManageSavedFileSearches $searches): JsonResponse
    {
        return response()->json(['view' => $searches->save($request->user(), $request->toDto())], 201);
    }

    public function update(SaveFileSearchRequest $request, int $view, ManageSavedFileSearches $searches): JsonResponse
    {
        return response()->json(['view' => $searches->save($request->user(), $request->toDto(), $view)]);
    }

    public function destroy(Request $request, int $view, ManageSavedFileSearches $searches): Response
    {
        $searches->delete($request->user(), $view);

        return response()->noContent();
    }
}
