<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\HttpFoundation\Response;

class RequireEncryptedGrantCandidate
{
    public static function enforce(): void
    {
        abort_unless(app()->environment('testing')
            && config('encrypted-sharing.test_candidate') === true
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url'), 404);

        // Configuration can diverge from a resolved connection (e.g. a URL or
        // a previously opened PDO). Do not allow an attached persistent database.
        $connection = DB::connection();
        abort_unless($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:', 404);
        $pdo = $connection->getPdo();
        abort_unless($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite', 404);
        $databases = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        abort_unless(collect($databases)->contains(fn (array $database) => $database['name'] === 'main' && $database['file'] === '')
            && collect($databases)->every(fn (array $database) => in_array($database['name'], ['main', 'temp'], true) && $database['file'] === ''), 404);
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
