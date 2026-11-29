<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\SyncChatMusic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ChatMusicPlaylistController
{
    public function store(Request $request, SyncChatMusic $music): JsonResponse
    {
        $data = $request->validate(['account_id' => 'required|integer|min:1', 'chat_id' => 'required|integer|not_in:0']);

        return response()->json(['id' => $music->create($request->user(), (int) $data['account_id'], (int) $data['chat_id'])], 201);
    }

    public function sync(Request $request, int $playlist, SyncChatMusic $music): JsonResponse
    {
        return response()->json($music->sync($request->user(), $playlist));
    }

    public function tracks(Request $request, int $playlist, SyncChatMusic $music): JsonResponse
    {
        return response()->json(['tracks' => $music->tracks($request->user(), $playlist)])->header('Cache-Control', 'private, no-store');
    }

    public function stream(Request $request, int $track, SyncChatMusic $music): Response
    {
        return $music->stream($request->user(), $track, $request->isMethod('HEAD'), $request->hasHeader('If-Range') ? null : $request->header('Range'));
    }
}
