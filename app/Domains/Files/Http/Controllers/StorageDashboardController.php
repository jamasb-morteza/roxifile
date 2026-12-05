<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\StorageDashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StorageDashboardController
{
    public function __invoke(Request $request, StorageDashboard $dashboard): Response|JsonResponse
    {
        $request->validate(['quota_page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $props = ['storage' => $dashboard->handle($request->user(), $request->integer('quota_page', 1))];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('files/StorageDashboard', $props);
    }
}
