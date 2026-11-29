<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageFileShares;
use App\Domains\Files\Http\Requests\SaveFileShareRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class FileShareController
{
    public function index(Request $request, ManageFileShares $shares): Response
    {
        return Inertia::render('shares/Index', $shares->dashboard($request->user()))->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(SaveFileShareRequest $request, ManageFileShares $shares): JsonResponse
    {
        return response()->json(['share' => $shares->save($request->user(), $request->toDto())], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function update(SaveFileShareRequest $request, int $share, ManageFileShares $shares): JsonResponse
    {
        return response()->json(['share' => $shares->save($request->user(), $request->toDto(), $share)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function revoke(Request $request, int $share, ManageFileShares $shares): Response
    {
        $shares->revoke($request->user(), $share);

        return response()->noContent();
    }

    public function activity(Request $request, int $share, ManageFileShares $shares): JsonResponse
    {
        return response()->json(['events' => $shares->activity($request->user(), $share)]);
    }
}
