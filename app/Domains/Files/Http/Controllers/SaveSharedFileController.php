<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\SaveSharedFile;
use App\Domains\Files\Http\Requests\SaveSharedFileRequest;
use App\Domains\Files\Models\FileOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SaveSharedFileController
{
    public function options(Request $request, SaveSharedFile $action): JsonResponse
    {
        return response()->json($action->options($request->user()), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function link(SaveSharedFileRequest $request, string $token, int $file, SaveSharedFile $action): JsonResponse
    {
        return $this->reserve(fn () => $action->fromLink($request, $token, $file, $request->toDto()));
    }

    public function workspace(SaveSharedFileRequest $request, int $workspace, int $file, SaveSharedFile $action): JsonResponse
    {
        return $this->reserve(fn () => $action->fromWorkspace($request->user(), $workspace, $file, $request->toDto()));
    }

    public function playlist(SaveSharedFileRequest $request, string $token, int $entry, SaveSharedFile $action): JsonResponse
    {
        return $this->reserve(fn () => $action->fromPlaylist($request->user(), $token, $entry, $request->toDto()));
    }

    private function reserve(callable $callback): JsonResponse
    {
        try {
            /** @var FileOperation $operation */
            $operation = $callback();
        } catch (\InvalidArgumentException $error) {
            throw ValidationException::withMessages(['file' => $error->getMessage()]);
        }

        return response()->json(['operation_id' => $operation->id, 'file_id' => $operation->file_id, 'status' => $operation->status->value], 202, ['Cache-Control' => 'private, no-store']);
    }
}
