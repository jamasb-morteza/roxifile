<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\UploadProtectedGrantCopy;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Http\Requests\StoreFileRequest;
use Illuminate\Http\JsonResponse;

class UploadProtectedGrantCopyController
{
    public function __invoke(StoreFileRequest $request, UploadProtectedGrantCopy $copies): JsonResponse
    {
        $operation = $copies->handle($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), new UploadFileData(
            file: $request->file('file'),
            connection: $request->resolvedConnection(),
            directoryId: $request->resolvedDirectory()?->id,
            encrypted: $request->boolean('encrypted'),
            plaintextMime: $request->validated('plaintext_mime'),
            protectedMetadata: $request->protectedMetadata(),
        ));

        return response()->json(['operation_id' => $operation->id, 'file_id' => $operation->file_id, 'status' => $operation->status->value], 202);
    }
}
