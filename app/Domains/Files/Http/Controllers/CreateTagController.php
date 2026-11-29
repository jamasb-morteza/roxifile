<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\CreateTag;
use App\Domains\Files\Http\Requests\SaveTagRequest;
use Illuminate\Http\JsonResponse;

class CreateTagController
{
    public function __invoke(SaveTagRequest $request, CreateTag $action): JsonResponse
    {
        $data = $request->toDto();
        $tag = $action->handle($request->user(), $data->name, $data->metadata);

        return response()->json(['tag' => $tag->organizationData()], 201);
    }
}
