<?php

namespace Tests\Feature\Settings;

use Amp\TimeoutException;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\ManageTelegramProxies;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Services\TelegramProxyProbeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelegramProxyProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_probe_a_saved_profile_and_get_independent_results_without_credentials(): void
    {
        $proxy = TelegramProxy::factory()->create(['username' => 'fixture-user', 'password' => 'fixture-secret']);
        $config = $proxy->proxyConfig();
        $this->mock(TelegramProxyProbeTransport::class, function ($mock) use ($config): void {
            $mock->shouldReceive('mtproto')->once()->with($config)->andThrow(new TimeoutException('fixture-secret'));
            $mock->shouldReceive('https')->once()->with($config)->andReturn(302);
        });

        $response = $this->actingAs(User::factory()->superAdmin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('settings.proxies.probe'), ['telegram_proxy_id' => $proxy->id])
            ->assertOk()
            ->assertJsonPath('mtproto.ok', false)
            ->assertJsonPath('mtproto.error', 'Connection timed out.')
            ->assertJsonPath('https.ok', true)
            ->assertJsonPath('https.http_status', 302)
            ->assertJsonStructure(['mtproto' => ['latency_ms'], 'https' => ['latency_ms']]);

        $response->assertDontSee('fixture-secret')->assertDontSee('fixture-user');
    }

    public function test_direct_probe_does_not_inherit_worker_default(): void
    {
        $proxy = TelegramProxy::factory()->create();
        app(ManageTelegramProxies::class)->setDefault($proxy->id);
        $this->mock(TelegramProxyProbeTransport::class, function ($mock): void {
            $mock->shouldReceive('mtproto')->once()->with(null)->andReturnNull();
            $mock->shouldReceive('https')->once()->with(null)->andReturn(407);
        });

        $this->actingAs(User::factory()->superAdmin()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('settings.proxies.probe'), ['telegram_proxy_id' => null])
            ->assertOk()
            ->assertJsonPath('mtproto.ok', true)
            ->assertJsonPath('https.ok', false);
    }

    public function test_probe_requires_admin_and_password_confirmation_and_a_valid_profile(): void
    {
        $this->mock(TelegramProxyProbeTransport::class, function ($mock): void {
            $mock->shouldNotReceive('mtproto');
            $mock->shouldNotReceive('https');
        });
        $route = route('settings.proxies.probe');
        $this->postJson($route, ['telegram_proxy_id' => null])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->postJson($route, ['telegram_proxy_id' => null])->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->postJson($route, ['telegram_proxy_id' => null])->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->postJson($route, [])->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->postJson($route, ['telegram_proxy_id' => 99999])->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
    }
}
