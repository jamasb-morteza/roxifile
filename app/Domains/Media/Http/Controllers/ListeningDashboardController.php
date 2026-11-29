<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Media\Actions\ListeningStatistics;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ListeningDashboardController
{
    public function __invoke(Request $request, ListeningStatistics $statistics): Response
    {
        return Inertia::render('Dashboard', ['listening' => $statistics->handle($request->user()->id)]);
    }
}
