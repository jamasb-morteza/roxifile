<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dual-mode endpoint: renders the Tags management page for Inertia visits
 * and serves JSON for API-style fetches (Accept: application/json).
 */
class ListTagsController
{
    public function __invoke(Request $request): Response|JsonResponse
    {
        $tags = Tag::query()
            ->where('user_id', $request->user()->id)
            ->with('aliases')->withCount(['files', 'directories'])
            ->orderBy('name')
            ->get();

        $payload = $tags->map(fn (Tag $t): array => [
            ...$t->organizationData(),
            'files_count' => $t->files_count,
            'directories_count' => $t->directories_count,
        ])->all();

        if ($request->expectsJson()) {
            return response()->json(['tags' => $payload]);
        }

        return Inertia::render('tags/Index', [
            'tags' => $payload,
        ]);
    }
}
