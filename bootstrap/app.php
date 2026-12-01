<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectSharingResponse;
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
        // Laravel TrustProxies reads the explicit allowlist from
        // config/trustedproxy.php; never trust arbitrary direct clients.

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
        $sharingSurface = static fn (Request $request): bool => $request->is(
            'encrypted-grants', 'encrypted-grants/*', 'encrypted-collections', 'encrypted-collections/*',
            'settings/sharing-devices', 'settings/sharing-devices/*', 'settings/trusted-recipients', 'settings/trusted-recipients/*',
        );
        $sharingApi = static fn (Request $request): bool => $sharingSurface($request)
            && ! ($request->isMethod('GET') && $request->is('encrypted-grants/manage', 'encrypted-collections/manage', 'settings/sharing-devices', 'settings/trusted-recipients'));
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
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) use ($sharingApi, $sharingSurface): Response {
            if (! $sharingSurface($request)) {
                return $response;
            }
            if ($response->getStatusCode() >= 500 && $sharingApi($request)) {
                $response = response()->json(['message' => 'Sharing operation failed.'], $response->getStatusCode());
            }

            return ProtectSharingResponse::apply($response);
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
