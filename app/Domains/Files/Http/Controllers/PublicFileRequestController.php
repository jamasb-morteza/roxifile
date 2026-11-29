<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\SubmitFileRequest;
use App\Domains\Files\Http\Requests\SubmitFileRequestRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PublicFileRequestController
{
    public function show(Request $request, string $token, SubmitFileRequest $action): Response
    {
        $row = $action->resolve($token);
        $authorized = $action->authorized($row, $request);
        $nonce = bin2hex(random_bytes(16));

        return response()->view('public-file-request', [
            'token' => $token, 'nonce' => $nonce, 'csrf' => $request->session()->token(), 'authorized' => $authorized,
            'title' => $authorized ? $row->name : null, 'description' => $authorized ? $row->description : null,
            'remaining' => $authorized ? max(0, $row->max_files - $row->submission_count) : null,
            'maxBytes' => $authorized ? $action->maximumBytes($row) : 0,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"]);
    }

    public function unlock(Request $request, string $token, SubmitFileRequest $action): Response
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:72']]);
        $action->unlock($token, $request, $data['password']);

        return response()->json(['unlocked' => true], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function submit(SubmitFileRequestRequest $request, string $token, SubmitFileRequest $action): Response
    {
        try {
            $result = $action->submit($token, $request, $request->toDto());
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => __('Upload unavailable. Contact the request owner or try again later.')]);
        }

        return response()->json($result, 202, ['Cache-Control' => 'private, no-store']);
    }

    public function status(Request $request, string $token, string $receipt, SubmitFileRequest $action): Response
    {
        return response()->json($action->status($token, $receipt, $request), 200, ['Cache-Control' => 'private, no-store']);
    }
}
