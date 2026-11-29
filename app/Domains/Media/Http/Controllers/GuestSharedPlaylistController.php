<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\ManageSharedPlaylists;
use App\Domains\Media\Actions\PlaySharedTrack;
use App\Domains\Media\Actions\SharedPlaylistTracks;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class GuestSharedPlaylistController
{
    public function __construct(private readonly ManageSharedPlaylists $shares, private readonly SharedPlaylistTracks $tracks, private readonly PlaySharedTrack $play) {}

    public function show(Request $request, string $token): Response
    {
        $share = $this->shares->resolve(null, $token);
        $nonce = bin2hex(random_bytes(16));

        return response()->view('guest-shared-playlist', ['playlist' => $this->shares->serialize($share), 'entries' => $this->tracks->available($share), 'token' => $token, 'nonce' => $nonce, 'csrf' => $request->session()->token()], 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; connect-src 'self'; img-src 'self'; media-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    public function prepare(Request $request, string $token, int $entry): Response
    {
        try {
            return response()->json($this->play->prepare(null, $token, $entry), 202, ['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['track' => __('This track could not be prepared.')]);
        }
    }

    public function status(Request $request, string $token, int $entry): Response
    {
        return response()->json($this->play->status(null, $token, $entry), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function stream(Request $request, string $token, int $entry): Response
    {
        return $this->play->stream(null,$token,$entry,$request);
    }
}
