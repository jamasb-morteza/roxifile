<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\RecordMediaPlayback;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SharedPlaylistPlaybackController
{
    public function __invoke(Request $request, string $token, int $entry, RecordMediaPlayback $action): Response
    {
        abort_if($request->user()?->email_verified_at === null || $request->user()->deletion_requested_at !== null, 403);
        $data = $request->validate(['event_id' => ['required', 'uuid'], 'listened_ms' => ['required', 'integer', 'min:0', 'max:86400000']]);
        $action->shared(new UpdateMediaLibraryData($request->user()->id, $data), $token, $entry);

        return response()->noContent();
    }
}
