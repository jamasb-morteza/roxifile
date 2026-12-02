<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class ProtectWebShell
{
    public function handle(Request $request, Closure $next): Response
    {
        // Vite is a singleton under Octane. Always replace the nonce, never
        // reuse a value from the previous request, including in development.
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $shell = $request->attributes->get('roxifile.web_shell') === true;
        if ($shell || $response->headers->has('X-Inertia')) {
            $response = ProtectSharingResponse::apply($response);
        }
        if (! $shell) {
            return $response;
        }

        $mode = config('web-security.csp_mode');
        if ($mode === 'off') {
            return $response;
        }
        if (Vite::isRunningHot()) {
            // HMR needs a different policy. Never silently weaken enforcement.
            return $mode === 'enforce'
                ? ProtectSharingResponse::apply(response('Built application assets are required.', 503))
                : $response;
        }

        // Every Inertia entry document needs the same policy: subsequent SPA
        // navigation cannot replace the original document's CSP.
        $connect = implode(' ', config('web-security.connect_origins', []));
        $policy = "default-src 'none'; script-src 'nonce-{$nonce}' 'strict-dynamic' 'self'; script-src-attr 'none'; "
            ."style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; "
            ."connect-src 'self'".($connect === '' ? '' : ' '.$connect).'; '
            ."media-src 'self' blob:; frame-src 'self' blob:; worker-src 'self' blob:; manifest-src 'self'; "
            ."object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
        $response->headers->set($mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only', $policy);

        return $response;
    }
}
