<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireEncryptedGrantCandidate
{
    public static function enforce(): void
    {
        abort_unless(app()->environment('testing')
            && config('encrypted-sharing.test_candidate') === true
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:', 404);
    }

    public function handle(Request $request, Closure $next): Response
    {
        self::enforce();

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
