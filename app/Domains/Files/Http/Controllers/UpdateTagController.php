<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\RenameTag;
use App\Domains\Files\Http\Requests\SaveTagRequest;
use App\Domains\Files\Models\Tag;
use Illuminate\Http\JsonResponse;

class UpdateTagController
{
    public function __invoke(SaveTagRequest $request, Tag $tag, RenameTag $action): JsonResponse
    {
        $data = $request->toDto();
        $tag = $action->handle($tag, $data->name, $data->metadata);

        return response()->json(['tag' => $tag->organizationData()]);
    }
}
