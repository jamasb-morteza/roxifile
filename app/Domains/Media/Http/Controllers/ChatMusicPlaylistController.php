<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\RecordMediaPlayback;
use App\Domains\Media\Actions\SyncChatMusic;
use App\Domains\Media\Actions\UpdateChatTrackPreference;
use App\Domains\Media\Http\Requests\RecordChatPlaybackRequest;
use App\Domains\Media\Http\Requests\UpdateChatTrackPreferenceRequest;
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
        $data = $request->validate(['page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|in:10,20,30,40,50,100,500', 'search' => 'nullable|string|max:200', 'focus_id' => 'sometimes|integer|min:1', 'tag_id' => 'sometimes|integer|min:1']);

        return response()->json($music->tracks($request->user(), $playlist, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50), trim($data['search'] ?? ''), isset($data['focus_id']) ? (int) $data['focus_id'] : null, isset($data['tag_id']) ? (int) $data['tag_id'] : null))->header('Cache-Control', 'private, no-store');
    }

    public function queue(Request $request, int $playlist, SyncChatMusic $music): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:200', 'tag_id' => 'sometimes|integer|min:1']);

        return response()->json(['queue' => $music->queue($request->user(), $playlist, trim($data['search'] ?? ''), isset($data['tag_id']) ? (int) $data['tag_id'] : null)])->header('Cache-Control', 'private, no-store');
    }

    public function membership(Request $request, int $playlist, int $track, SyncChatMusic $music): Response
    {
        $music->membership($request->user(), $playlist, $track, $request->isMethod('DELETE'));

        return response()->noContent();
    }

    public function playback(RecordChatPlaybackRequest $request, int $track, RecordMediaPlayback $action): \Illuminate\Http\Response
    {
        $action->chat($request->toDto(), $track);

        return response()->noContent();
    }

    public function preference(UpdateChatTrackPreferenceRequest $request, int $track, UpdateChatTrackPreference $action): JsonResponse
    {
        $action->handle($request->toDto(), $track);

        return response()->json(['updated' => true]);
    }

    public function stream(Request $request, int $track, SyncChatMusic $music): Response
    {
        return $music->stream($request->user(), $track, $request->isMethod('HEAD'), $request->hasHeader('If-Range') ? null : $request->header('Range'));
    }
}
