<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class SecurityPreflightTest extends TestCase
{
    public function test_preflight_reports_unsafe_configuration_without_printing_secrets(): void
    {
        config([
            'app.env' => 'local', 'app.debug' => true, 'app.key' => 'synthetic-key-do-not-print',
            'session.secure' => false, 'web-security.csp_mode' => 'off',
            'reverb.apps.apps' => [['allowed_origins' => ['*']]],
        ]);
        $this->artisan('security:preflight')
            ->expectsOutput('FAIL Production environment')
            ->expectsOutput('FAIL Debug disabled')
            ->expectsOutput('FAIL Secure session cookies')
            ->expectsOutput('FAIL CSP enforcement enabled')
            ->expectsOutput('FAIL Explicit Reverb browser origin hosts')
            ->doesntExpectOutputToContain('synthetic-key-do-not-print')
            ->assertFailed();
    }

    public function test_preflight_accepts_hardened_configuration_but_not_an_open_candidate_gate(): void
    {
        config([
            'app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://roxifile.example.test',
            'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax', 'session.encrypt' => true,
            'trustedproxy.proxies' => ['127.0.0.1'], 'web-security.csp_mode' => 'enforce',
            'telegram.worker.upload_bridge_address' => '127.0.0.1:18751',
            'telegram.worker.upload_bridge_url' => 'http://127.0.0.1:18751',
            'reverb.apps.apps' => [['allowed_origins' => ['roxifile.example.test']]],
            'encrypted-sharing.test_candidate' => false,
        ]);
        // An external environment needs no local .env file. Keep the primary
        // environment and real credentials untouched.
        $this->app->loadEnvironmentFrom('.env.security-preflight-fixture-absent');
        Vite::partialMock()->shouldReceive('isRunningHot')->andReturn(false);
        $this->artisan('security:preflight')->expectsOutput('PASS Candidate gate closed')->assertSuccessful();
        config(['encrypted-sharing.test_candidate' => true]);
        $this->artisan('security:preflight')->expectsOutput('FAIL Candidate gate closed')->assertFailed();
    }
}
