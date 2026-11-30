<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectDeletingAccount;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyOfflineScope;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // openresty terminates TLS; respect X-Forwarded-* so generated
        // asset/URLs come out https instead of mixed-content http.
        $middleware->trustProxies(at: '*');

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'locale']);

        $middleware->web(append: [
            SetLocale::class,
            RejectDeletingAccount::class,
            HandleAppearance::class,
            VerifyOfflineScope::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $sharingApi = static fn (Request $request): bool => $request->is(
            'encrypted-grants', 'encrypted-grants/*', 'encrypted-collections', 'encrypted-collections/*',
            'settings/sharing-devices/*', 'settings/trusted-recipients/*',
        ) && ! ($request->isMethod('GET') && $request->is('encrypted-grants/manage', 'encrypted-collections/manage'));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $sharingApi($request) || $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->dontFlash(['proof', 'sender_card', 'recipient_card', 'signed_envelope', 'presentation_manifest', 'metadata_sidecar', 'protected_metadata', 'vault_envelope', 'credential', 'private_key', 'recovery_secret']);
        // Query/worker exceptions can contain SQL bindings, ciphertext envelopes,
        // operation paths and credentials. Preserve a minimal diagnostic, not raw
        // exception messages or request bodies, for these sensitive endpoints.
        $exceptions->report(function (Throwable $exception) use ($sharingApi): ?bool {
            if (app()->runningInConsole() && ! app()->bound('request')) {
                return null;
            }
            if (! $sharingApi(request())) {
                return null;
            }
            Log::error('Sharing API operation failed.', ['exception_type' => $exception::class]);

            return false;
        });
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) use ($sharingApi): Response {
            if (! $sharingApi($request)) {
                return $response;
            }
            if ($response->getStatusCode() >= 500) {
                $response = response()->json(['message' => 'Sharing operation failed.'], $response->getStatusCode());
            }
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        });

        // Domain-level validation failures (duplicate sibling names, moving a
        // directory into its own subtree, invalid provisioning codes, ...)
        // surface as validation errors, not server faults.
        $exceptions->render(function (InvalidArgumentException $e, Request $request) use ($sharingApi) {
            if ($sharingApi($request)) {
                return response()->json(['message' => 'Invalid sharing operation.'], 422);
            }
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->withErrors(['message' => $e->getMessage()]);
        });
    })->create();
