<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\PreviewPdf;
use App\Domains\Files\Http\Requests\PdfPreviewRequest;
use App\Domains\Files\Models\File;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PdfPreviewController
{
    public function __invoke(PdfPreviewRequest $request, File $file, PreviewPdf $action): JsonResponse|Response
    {
        $result = $action->handle($file, $request->integer('operation_id'), $request->validated('mode'), $request->integer('page'), $request->validated('checksum'));

        return is_array($result) ? response()->json($result) : response($result, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }
}
