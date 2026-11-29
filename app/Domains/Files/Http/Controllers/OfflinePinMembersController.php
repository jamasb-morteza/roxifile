<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ListOfflineFileMembers;
use App\Domains\Media\Actions\ListOfflineMediaMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfflinePinMembersController
{
    public function __invoke(Request $request, string $kind, string $id, ListOfflineFileMembers $files, ListOfflineMediaMembers $media): JsonResponse
    {
        $identifier = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9007199254740991]]);
        abort_if($identifier === false, 404);
        abort_unless($kind === 'favorites' ? $identifier === 0 : $identifier > 0, 404);
        $account = (int) $request->user()->id;
        $members = in_array($kind, ['file', 'folder'], true)
            ? $files->handle($account, $kind, $identifier)
            : $media->handle($account, $kind, $identifier);

        return response()->json(['account' => $account, 'members' => $members])->header('Cache-Control', 'private, no-store');
    }
}
