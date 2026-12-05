<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageEncryptedGrants;
use App\Domains\Files\Http\Requests\CreateEncryptedGrantRequest;
use App\Domains\Files\Http\Requests\EncryptedGrantProofRequest;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EncryptedGrantController
{
    public function page(Request $request): Response
    {
        return Inertia::render('settings/EncryptedGrantCandidate')->toResponse($request);
    }

    public function index(Request $request, ManageEncryptedGrants $grants): Response
    {
        return response()->json($grants->listing($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope')));
    }

    public function source(Request $request, int $file, ManageEncryptedGrants $grants): Response
    {
        return response()->json($grants->sourceDetails($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $file));
    }

    public function destinations(Request $request, ManageEncryptedGrants $grants): Response
    {
        return response()->json(['connections' => $grants->destinations($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'))]);
    }

    public function received(Request $request, ManageEncryptedGrants $grants): Response
    {
        $filters = $request->validate(['collection' => ['nullable', 'uuid'], 'entry' => ['nullable', 'uuid']]);
        abort_if(isset($filters['entry']) && ! isset($filters['collection']), 422);

        return response()->json($grants->received($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $filters['collection'] ?? null, $filters['entry'] ?? null));
    }

    public function store(CreateEncryptedGrantRequest $request, ManageEncryptedGrants $grants): Response
    {
        return response()->json($grants->create($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $request->toDto()), 201);
    }

    public function reissue(CreateEncryptedGrantRequest $request, string $grant, string $batch, ManageEncryptedGrants $grants): Response
    {
        return response()->json($grants->reissue($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $grant, $batch, $request->toDto()), 201);
    }

    public function revoke(Request $request, string $grant, ManageEncryptedGrants $grants): Response
    {
        $grants->revoke($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $grant);

        return response()->noContent();
    }

    public function challenge(Request $request, string $grant, string $operation, ManageEncryptedGrants $grants): Response
    {
        return response()->json($grants->challenge($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $request->session()->getId(), $grant, $operation));
    }

    public function access(EncryptedGrantProofRequest $request, string $grant, string $operation, ManageEncryptedGrants $grants): Response
    {
        $result = $grants->access($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'), $request->session()->getId(), $grant, $operation, $request->toDto());

        return $result instanceof Response ? $result : response()->json($result, $operation === 'prepare' ? 202 : 200);
    }
}
