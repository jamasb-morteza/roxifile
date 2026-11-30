<?php

namespace App\Http\Middleware;

use App\Domains\Identity\Services\OfflineScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyOfflineScope
{
    public function __construct(private readonly OfflineScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('X-Roxifile-Offline-Scope')) {
            $user = $request->user();
            abort_unless($user && hash_equals($this->scope->forUser($user)['account'], (string) $request->header('X-Roxifile-Offline-Scope')), 409, 'The active account changed. Reopen Offline storage.');

            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return $next($request);
    }
}
