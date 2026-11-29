<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageFileRequests;
use App\Domains\Files\Http\Requests\SaveFileRequest;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class FileRequestController
{
    public function index(Request $request, ManageFileRequests $requests): Response
    {
        abort_if($request->user()->email_verified_at === null, 403);

        return Inertia::render('file-requests/Index', $requests->listing($request->user()))->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(SaveFileRequest $request, ManageFileRequests $requests): Response
    {
        return response()->json(['request' => $requests->save($request->user(), $request->toDto())], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function update(SaveFileRequest $request, int $fileRequest, ManageFileRequests $requests): Response
    {
        return response()->json(['request' => $requests->save($request->user(), $request->toDto(), $fileRequest)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function revoke(Request $request, int $fileRequest, ManageFileRequests $requests): Response
    {
        $requests->revoke($request->user(), $fileRequest);

        return response()->noContent();
    }

    public function submissions(Request $request, int $fileRequest, ManageFileRequests $requests): Response
    {
        return response()->json($requests->submissions($request->user(), $fileRequest), 200, ['Cache-Control' => 'private, no-store']);
    }
}
