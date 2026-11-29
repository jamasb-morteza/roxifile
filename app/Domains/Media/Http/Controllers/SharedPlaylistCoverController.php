<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\ManageSharedPlaylists;
use App\Domains\Media\Actions\PrepareSharedPlaylistCover;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SharedPlaylistCoverController
{
    public function show(Request $request, string $token, ManageSharedPlaylists $shares): Response
    {
        $share = $shares->resolve($request->user()?->email_verified_at !== null ? $request->user() : null, $token);
        abort_if($share->cover_jpeg === null, 404);
        $image = base64_decode($share->cover_jpeg, true);
        abort_if($image === false, 404);

        return response($image, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    public function store(Request $request, string $token, ManageSharedPlaylists $shares, PrepareSharedPlaylistCover $cover): Response
    {
        $share = $shares->resolve($request->user(), $token, false, true);
        abort_unless($share->role === 'owner', 403);
        $request->validate(['cover' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096', 'dimensions:max_width=3000,max_height=3000']]);
        $shares->setCover($request->user(), $token, $cover->handle($request->file('cover')));

        return response()->noContent();
    }

    public function destroy(Request $request, string $token, ManageSharedPlaylists $shares): Response
    {
        $shares->setCover($request->user(), $token, null);

        return response()->noContent();
    }
}
