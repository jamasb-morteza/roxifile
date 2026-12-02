<?php

namespace Tests\Feature;

use App\Domains\Identity\Models\User;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class WebShellSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_built_shell_enforces_unique_nonces_and_does_not_cache_authenticated_pages(): void
    {
        $this->withoutVite();
        config(['web-security.csp_mode' => 'enforce', 'web-security.connect_origins' => ['wss://socket.example.test:443']]);
        $this->actingAs(User::factory()->create());
        $nonces = [];
        foreach (['/files', '/telegram/connections'] as $path) {
            $response = $this->get($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $policy = $response->headers->get('Content-Security-Policy');
            $this->assertMatchesRegularExpression("/script-src 'nonce-[A-Za-z0-9]+' 'strict-dynamic' 'self'/", $policy);
            $this->assertStringContainsString("connect-src 'self' wss://socket.example.test:443", $policy);
            $this->assertStringContainsString("script-src-attr 'none'", $policy);
            $this->assertStringContainsString("object-src 'none'", $policy);
            preg_match("/'nonce-([A-Za-z0-9]+)'/", $policy, $match);
            $response->assertSee('nonce="'.$match[1].'"', false);
            $nonces[] = $match[1];
        }
        $this->assertNotSame($nonces[0], $nonces[1]);
        $this->get('/files', ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_report_only_keeps_existing_enforced_baseline_and_rejects_appearance_injection(): void
    {
        $this->withoutVite();
        config(['web-security.csp_mode' => 'report-only']);
        $response = $this->withUnencryptedCookie('appearance', "';window.syntheticInjected=true;//")
            ->get('/login')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Frame-Options', 'DENY')->assertDontSee('syntheticInjected', false);
        $this->assertStringContainsString("script-src 'nonce-", $response->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_enforce_mode_fails_closed_when_hot_assets_are_enabled(): void
    {
        $this->withoutVite();
        config(['web-security.csp_mode' => 'enforce']);
        // The testing Vite instance renders no assets; simulate its hot state.
        Vite::partialMock()->shouldReceive('isRunningHot')->andReturn(true);
        $this->get('/login')->assertStatus(503)->assertSeeText('Built application assets are required.');
    }
}
