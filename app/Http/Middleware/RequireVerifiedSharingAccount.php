<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireVerifiedSharingAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->hasVerifiedEmail()) {
            return $next($request);
        }

        $message = __('Verify your email address to use sharing and collaboration.');
        if ($request->expectsJson() || ! $request->isMethodSafe() || ! $request->routeIs('workspaces.index', 'workspaces.show', 'file-requests.index', 'shared-playlists.index', 'shared-playlists.show')) {
            abort(403, $message);
        }

        return redirect()->guest(route('verification.notice'));
    }
}
