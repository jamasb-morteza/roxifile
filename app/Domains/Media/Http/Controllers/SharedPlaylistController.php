<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\ManageSharedPlaylists;
use App\Domains\Media\Actions\PlaySharedTrack;
use App\Domains\Media\Actions\SharedPlaylistTracks;
use App\Domains\Media\Http\Requests\SharedPlaylistRequest;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class SharedPlaylistController
{
    public function __construct(private readonly ManageSharedPlaylists $shares, private readonly SharedPlaylistTracks $tracks, private readonly PlaySharedTrack $play) {}

    public function index(SharedPlaylistRequest $request): Response
    {
        return Inertia::render('shared-playlists/Index', $this->shares->listing($request->user()))->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function show(SharedPlaylistRequest $request, string $token): Response
    {
        return Inertia::render('shared-playlists/Show', $this->shares->show($request->user(), $token))->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(SharedPlaylistRequest $request): Response
    {
        return response()->json(['playlist' => $this->shares->save($request->user(), $request->toDto())], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function update(SharedPlaylistRequest $request, string $token): Response
    {
        return response()->json(['playlist' => $this->shares->save($request->user(), $request->toDto(), $token)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function revoke(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->revoke($request->user(), $token);

        return response()->noContent();
    }

    public function candidates(SharedPlaylistRequest $request): Response
    {
        return response()->json(['tracks' => $this->tracks->candidates($request->user(), $request->integer('source_playlist_id'))], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function member(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->member($request->user(), $token, $request->toDto());

        return response()->noContent();
    }

    public function removeMember(SharedPlaylistRequest $request, string $token, int $member): Response
    {
        $this->shares->removeMember($request->user(), $token, $member);

        return response()->noContent();
    }

    public function add(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->add($request->user(), $token, $request->toDto());

        return response()->noContent();
    }

    public function remove(SharedPlaylistRequest $request, string $token, int $entry): Response
    {
        $this->shares->remove($request->user(), $token, $entry);

        return response()->noContent();
    }

    public function copyPermission(SharedPlaylistRequest $request, string $token, int $entry): Response
    {
        $this->shares->copyPermission($request->user(), $token, $entry, $request->boolean('allow_copy'));

        return response()->noContent();
    }

    public function prune(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->prune($request->user(), $token);

        return response()->noContent();
    }

    public function order(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->order($request->user(), $token, $request->toDto());

        return response()->noContent();
    }

    public function reaction(SharedPlaylistRequest $request, string $token): Response
    {
        $this->shares->reaction($request->user(), $token, $request->toDto());

        return response()->noContent();
    }

    public function clone(SharedPlaylistRequest $request, string $token): Response
    {
        return response()->json(['id' => $this->shares->cloneOwn($request->user(), $token)], 201);
    }

    public function prepare(SharedPlaylistRequest $request, string $token, int $entry): Response
    {
        try {
            return response()->json($this->play->prepare($request->user(), $token, $entry), 202, ['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['track' => __('This track could not be prepared.')]);
        }
    }

    public function status(SharedPlaylistRequest $request, string $token, int $entry): Response
    {
        return response()->json($this->play->status($request->user(), $token, $entry), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function stream(SharedPlaylistRequest $request, string $token, int $entry): Response
    {
        return $this->play->stream($request->user(), $token, $entry, $request);
    }
}
