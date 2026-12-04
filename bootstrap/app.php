<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectSharingResponse;
use App\Http\Middleware\ProtectWebShell;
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
            ProtectWebShell::class,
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
            'r/*', 'file-requests', 'file-requests/*',
            'shared-copy-options', 's/*', 'shares', 'shares/*', 'workspaces/*/files/*/save', 'shared-playlists', 'shared-playlists/*', 'p/*',
            'workspace-notifications', 'workspace-notifications/*', 'workspaces/*/files/*/comments', 'workspaces/invitations/*', 'workspaces/*/invitations/*',
            'encrypted-grants', 'encrypted-grants/*', 'encrypted-collections', 'encrypted-collections/*',
            'settings/sharing-devices', 'settings/sharing-devices/*', 'settings/trusted-recipients', 'settings/trusted-recipients/*',
        );
        $vaultSurface = static fn (Request $request): bool => $request->is(
            'files', 'files/*/protected-metadata', 'telegram/connections', 'telegram/connections/*/encryption',
        );
        $tusSurface = static fn (Request $request): bool => $request->is('files/tus', 'files/tus/*');
        $sensitiveSurface = static fn (Request $request): bool => $sharingSurface($request) || $vaultSurface($request) || $tusSurface($request);
        $sharingApi = static fn (Request $request): bool => $sharingSurface($request)
            && ! ($request->isMethod('GET') && ($request->is('encrypted-grants/manage', 'encrypted-collections/manage', 'settings/sharing-devices', 'settings/trusted-recipients', 'file-requests', 'shares')
                || ($request->is('r/*', 'p/*', 's/*') && ! $request->is('r/*/*', 'p/*/*', 's/*/*'))
                || ($request->is('shared-playlists', 'shared-playlists/*') && ! $request->is('shared-playlists/*/*', 'shared-playlists/candidates'))));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $tusSurface($request) || $sharingApi($request) || $request->is('api/*') || $request->expectsJson(),
        );
        $neverFlash = ['current_password', 'password', 'password_confirmation', 'proof', 'sender_card', 'recipient_card',
            'signed_envelope', 'presentation_manifest', 'metadata_sidecar', 'protected_metadata', 'previous_metadata', 'vault_envelope',
            'envelope', 'previous_envelope', 'encryption_header', 'expected_sha256', 'credential', 'private_key', 'recovery_secret'];
        $exceptions->dontFlash($neverFlash);
        // Query/worker exceptions can contain SQL bindings, ciphertext envelopes,
        // operation paths and credentials. Preserve a minimal diagnostic, not raw
        // exception messages or request bodies, for these sensitive endpoints.
        $exceptions->report(function (Throwable $exception) use ($sensitiveSurface, $sharingSurface): ?bool {
            if (app()->runningInConsole() && ! app()->bound('request')) {
                return null;
            }
            if (! $sensitiveSurface(request())) {
                return null;
            }
            Log::error($sharingSurface(request()) ? 'Sharing operation failed.' : 'Vault operation failed.', ['exception_type' => $exception::class]);

            return false;
        });
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) use ($sharingApi, $sharingSurface, $sensitiveSurface, $tusSurface): Response {
            if (! $sensitiveSurface($request)) {
                return $response;
            }
            if ($tusSurface($request)) {
                $response = response('', $response->getStatusCode(), array_filter([
                    'Retry-After' => $response->headers->get('Retry-After'),
                    'Roxi-Tus-Admission' => $response->getStatusCode() === 503 && $response->headers->get('Roxi-Tus-Admission') === 'paused' ? 'paused' : null,
                ]));
                $response->headers->set('Tus-Resumable', '1.0.0');
                $response->headers->set('Tus-Version', '1.0.0');

                return ProtectSharingResponse::apply($response);
            }
            if ($response->getStatusCode() >= 500) {
                $message = $sharingSurface($request) ? 'Sharing operation failed.' : 'Vault operation failed.';
                $response = $sharingApi($request) || $request->expectsJson()
                    ? response()->json(['message' => $message], $response->getStatusCode())
                    : response($message, $response->getStatusCode(), ['Content-Type' => 'text/plain; charset=UTF-8']);
            }

            if ($request->is('r/*', 'p/*', 's/*')) {
                $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            }

            return ProtectSharingResponse::apply($response);
        });

        // Domain-level validation failures (duplicate sibling names, moving a
        // directory into its own subtree, invalid provisioning codes, ...)
        // surface as validation errors, not server faults.
        $exceptions->render(function (InvalidArgumentException $e, Request $request) use ($sharingApi, $neverFlash, $tusSurface) {
            if ($tusSurface($request)) {
                return response('', 422);
            }
            if ($sharingApi($request)) {
                return response()->json(['message' => 'Invalid sharing operation.'], 422);
            }
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput($request->except($neverFlash))->withErrors(['message' => $e->getMessage()]);
        });
    })->create();
