<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManagePersonalOrganization;
use App\Domains\Files\Http\Requests\PersonalOrganizationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PersonalOrganizationController
{
    public function index(Request $request, ManagePersonalOrganization $organization): Response|JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(['favorites', 'recent', 'collection'])],
            'collection_id' => [Rule::requiredIf($request->input('view') === 'collection'), 'nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'folders_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $props = [...$organization->browse($user, $data['view'] ?? 'favorites', $request->integer('collection_id') ?: null), 'organization' => $organization->summary($user)];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('files/Organizer', $props);
    }

    public function store(PersonalOrganizationRequest $request, ManagePersonalOrganization $organization): JsonResponse
    {
        return response()->json(['organization' => $organization->change($request->user(), $request->toDto())]);
    }
}
