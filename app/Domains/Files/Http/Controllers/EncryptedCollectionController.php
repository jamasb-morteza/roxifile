<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageEncryptedCollections;
use App\Domains\Files\Http\Requests\EncryptedCollectionRequest;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EncryptedCollectionController
{
    public function page(Request $request): Response
    {
        return Inertia::render('settings/EncryptedCollectionsCandidate')->toResponse($request);
    }

    public function index(Request $request, ManageEncryptedCollections $collections): Response
    {
        return response()->json($collections->listing($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope')));
    }

    public function store(EncryptedCollectionRequest $request, ManageEncryptedCollections $collections): Response
    {
        return response()->json($collections->create($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $request->toDto()->attributes), 201);
    }

    public function show(Request $request, string $collection, ManageEncryptedCollections $collections): Response
    {
        return response()->json($collections->show($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $collection));
    }

    public function invite(EncryptedCollectionRequest $request, string $collection, ManageEncryptedCollections $collections): Response
    {
        $data = $request->toDto()->attributes;

        return response()->json($collections->invite($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $collection, (int) $data['user_id'], $data['role']), 201);
    }

    public function add(EncryptedCollectionRequest $request, string $collection, ManageEncryptedCollections $collections): Response
    {
        $data = $request->toDto()->attributes;

        return response()->json($collections->add($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $collection, (int) $data['file_id'], isset($data['source_playlist_id']) ? (int) $data['source_playlist_id'] : null), 201);
    }

    public function retire(Request $request, string $collection, ManageEncryptedCollections $collections, ?string $kind = null, ?string $target = null): Response
    {
        $collections->retire($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $collection, $kind ?? 'collection', $target);

        return response()->noContent();
    }
}
