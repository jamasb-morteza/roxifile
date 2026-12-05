<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageEncryptedCopyPlans;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Http\Requests\RegisterProtectedTusUploadRequest;
use App\Domains\Files\Http\Requests\StoreFileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EncryptedCopyPlanController
{
    private function scope(Request $request): void
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', (string) $request->header('X-Roxifile-Offline-Scope')) === 1, 403);
    }

    public function index(Request $request, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);

        return response()->json(['plans' => $action->listing($request->user())]);
    }

    public function store(Request $request, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);
        $data = $request->validate(['batch' => ['required', 'uuid'], 'entries' => ['required', 'array', 'min:1', 'max:20'],
            'entries.*' => ['required', 'array:source_id,connection_id'], 'entries.*.source_id' => ['required', 'integer', 'min:1', 'distinct'], 'entries.*.connection_id' => ['required', 'integer', 'min:1']]);

        return response()->json($action->create($request->user(), strtolower($data['batch']), array_values($data['entries'])), 201);
    }

    public function tree(Request $request, int $directory, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);

        return response()->json($action->previewTree($request->user(), $directory));
    }

    public function storeTree(Request $request, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);
        $data = $request->validate(['batch' => ['required', 'uuid'], 'source_directory_id' => ['required', 'integer', 'min:1'],
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'], 'tree_name' => ['required', 'string', 'max:128'],
            'accept_observed' => ['sometimes', 'boolean'], 'destinations' => ['required', 'array:none,contents,contents_and_metadata'], 'destinations.*' => ['required', 'integer', 'min:1']]);

        return response()->json($action->createTree($request->user(), strtolower($data['batch']), (int) $data['source_directory_id'], $data['fingerprint'], $data['tree_name'], array_map(intval(...), $data['destinations']), $request->boolean('accept_observed')), 201);
    }

    public function copyPlaintext(Request $request, string $batch, int $index, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);

        return response()->json($action->copyPlaintext($request->user(), strtolower($batch), $index), 202);
    }

    public function show(Request $request, string $batch, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);

        return response()->json($action->show($request->user(), strtolower($batch)));
    }

    public function upload(StoreFileRequest $request, string $batch, int $index, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);
        $data = $request->validate(['ciphertext_digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $operation = $action->upload($request->user(), strtolower($batch), $index, new UploadFileData(
            file: $request->file('file'), connection: $request->resolvedConnection(), directoryId: $request->resolvedDirectory()?->id,
            encrypted: $request->boolean('encrypted'), plaintextMime: $request->validated('plaintext_mime'), protectedMetadata: $request->protectedMetadata(),
        ), $data['ciphertext_digest']);

        return response()->json(['operation_id' => $operation->id, 'file_id' => $operation->file_id, 'status' => $operation->status->value], 202);
    }

    public function registerTus(RegisterProtectedTusUploadRequest $request, string $batch, int $index, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);

        return response()->json($action->registerTus($request->user(), strtolower($batch), $index, $request->toDto()), 201);
    }

    public function verify(Request $request, string $batch, int $index, ManageEncryptedCopyPlans $action): JsonResponse
    {
        $this->scope($request);
        $request->validate(['verification_id' => ['required', 'integer', 'min:1']]);

        return response()->json($action->verify($request->user(), strtolower($batch), $index, $request->integer('verification_id')));
    }

    public function cancel(Request $request, string $batch, ManageEncryptedCopyPlans $action): Response
    {
        $this->scope($request);
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $action->cancel($request->user(), strtolower($batch));

        return response()->noContent();
    }
}
