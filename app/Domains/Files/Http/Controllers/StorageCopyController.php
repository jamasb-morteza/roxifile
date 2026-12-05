<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageStorageCopies;
use App\Domains\Files\Http\Requests\StorageCopyRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StorageCopyController
{
    private function scope(Request $request): void
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', (string) $request->header('X-Roxifile-Offline-Scope')) === 1, 403);
    }

    public function index(Request $request, ManageStorageCopies $action): JsonResponse
    {
        $this->scope($request);
        $data = $request->validate(['batch' => ['nullable', 'uuid'], 'source_id' => ['nullable', 'integer', 'min:1']]);

        $batch = isset($data['batch']) ? strtolower($data['batch']) : null;
        $plans = isset($data['source_id']) && $batch === null ? [] : $action->treePlans($request->user(), $batch);

        return response()->json(['copies' => $action->listing($request->user(), $batch, isset($data['source_id']) ? (int) $data['source_id'] : null), ...($plans === [] ? [] : ['plans' => $plans])]);
    }

    public function tree(Request $request, int $directory, ManageStorageCopies $action): JsonResponse
    {
        $this->scope($request);

        return response()->json($action->previewTree($request->user(), $directory));
    }

    public function store(StorageCopyRequest $request, ManageStorageCopies $action): JsonResponse
    {
        $data = $request->toDto();
        $copies = $action->reserve($request->user(), $data);
        $plans = $data->sourceDirectoryId !== null ? $action->treePlans($request->user(), $data->requestId) : [];

        return response()->json(['copies' => $copies, ...($plans === [] ? [] : ['plans' => $plans])], 202);
    }

    public function advance(Request $request, string $batch, ManageStorageCopies $action): JsonResponse
    {
        $this->scope($request);
        $request->validate(['cursor' => ['required', 'integer', 'min:0', 'max:1000']]);
        $batch = strtolower($batch);
        $action->advanceTree($request->user(), $batch, $request->integer('cursor'));

        return response()->json(['copies' => $action->listing($request->user(), $batch), 'plans' => $action->treePlans($request->user(), $batch)], 202);
    }

    public function cancelTree(Request $request, string $batch, ManageStorageCopies $action): Response
    {
        $this->scope($request);
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $action->cancelTree($request->user(), strtolower($batch));

        return response()->noContent();
    }

    public function verify(Request $request, int $operation, ManageStorageCopies $action): JsonResponse
    {
        $this->scope($request);
        $verification = $action->verify($request->user(), $operation);

        return response()->json(['operation_id' => $verification->id], 202);
    }

    public function retire(Request $request, int $operation, ManageStorageCopies $action): Response
    {
        $this->scope($request);
        $request->validate(['verification_id' => ['required', 'integer', 'min:1'], 'confirmed' => ['required', 'accepted']]);
        $request->validate(['permanent' => ['sometimes', 'boolean'], 'accept_observed_retirement' => ['sometimes', 'boolean']]);
        if ($request->boolean('permanent')) {
            $request->validate(['permanent_confirmed' => ['required', 'accepted']]);
        }
        $action->retire($request->user(), $operation, $request->integer('verification_id'), $request->boolean('permanent'), $request->boolean('accept_observed_retirement'));

        return response()->noContent();
    }

    public function review(Request $request, int $operation, ManageStorageCopies $action): Response
    {
        $this->scope($request);
        $request->validate(['verification_id' => ['required', 'integer', 'min:1'], 'retry_inconclusive' => ['sometimes', 'boolean']]);
        $action->reviewRetirement($request->user(), $operation, $request->integer('verification_id'), $request->boolean('retry_inconclusive'));

        return response()->noContent();
    }

    public function relocate(Request $request, int $operation, ManageStorageCopies $action): Response
    {
        $this->scope($request);
        $request->validate(['verification_id' => ['required', 'integer', 'min:1'], 'confirmed' => ['required', 'accepted']]);
        $action->relocate($request->user(), $operation, $request->integer('verification_id'));

        return response()->noContent();
    }
}
