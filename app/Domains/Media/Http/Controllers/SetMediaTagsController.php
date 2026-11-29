<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\ManageMediaTags;
use App\Domains\Media\Http\Requests\SetMediaTagsRequest;
use Illuminate\Http\JsonResponse;

class SetMediaTagsController
{
    public function file(SetMediaTagsRequest $request, int $file, ManageMediaTags $tags): JsonResponse
    {
        return response()->json(['tags' => $tags->set($request->user(), 'file', $file, $request->toDto())]);
    }

    public function playlist(SetMediaTagsRequest $request, int $playlist, ManageMediaTags $tags): JsonResponse
    {
        return response()->json(['tags' => $tags->set($request->user(), 'playlist', $playlist, $request->toDto())]);
    }

    public function track(SetMediaTagsRequest $request, int $track, ManageMediaTags $tags): JsonResponse
    {
        return response()->json(['tags' => $tags->set($request->user(), 'track', $track, $request->toDto())]);
    }
}
