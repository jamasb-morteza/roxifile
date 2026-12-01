<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    public function test_direct_client_cannot_spoof_forwarded_origin_or_address(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '::1']]);
        Route::get('/_proxy-qa', fn (Request $request) => [
            'ip' => $request->ip(), 'host' => $request->getHost(), 'secure' => $request->isSecure(),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->getJson('http://localhost/_proxy-qa', [
            'X-Forwarded-For' => '192.0.2.25', 'X-Forwarded-Host' => 'spoofed.example', 'X-Forwarded-Proto' => 'https',
        ])->assertOk()->assertExactJson(['ip' => '198.51.100.10', 'host' => 'localhost', 'secure' => false]);
    }

    public function test_configured_reverse_proxy_preserves_forwarded_https_and_client_ip(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '::1', '10.20.30.0/24']]);
        Route::get('/_proxy-qa', fn (Request $request) => [
            'ip' => $request->ip(), 'host' => $request->getHost(), 'secure' => $request->isSecure(),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.5'])->getJson('http://localhost/_proxy-qa', [
            'X-Forwarded-For' => '192.0.2.25', 'X-Forwarded-Host' => 'roxifile.example', 'X-Forwarded-Proto' => 'https',
        ])->assertOk()->assertExactJson(['ip' => '192.0.2.25', 'host' => 'roxifile.example', 'secure' => true]);
    }
}
