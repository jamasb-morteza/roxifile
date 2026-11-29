<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\SetDirectoryTags;
use App\Domains\Files\Http\Requests\SetDirectoryTagsRequest;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\Tag;
use Illuminate\Http\JsonResponse;

class SetDirectoryTagsController
{
    public function __invoke(SetDirectoryTagsRequest $request, Directory $directory, SetDirectoryTags $action): JsonResponse
    {
        $directory = $action->handle($request->user(), $directory, $request->toDto());

        return response()->json([
            'directory' => ['id' => $directory->id],
            'tags' => $directory->tags->map(fn (Tag $tag): array => $tag->organizationData())->all(),
        ]);
    }
}
