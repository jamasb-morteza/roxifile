<?php

namespace Tests\Feature\Settings;

use Amp\TimeoutException;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\ManageTelegramProxies;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Services\TelegramProxyProbeHistory;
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

    public function test_packet_probe_reports_partial_failure_without_secrets_in_panel_api_and_cli(): void
    {
        $proxy = TelegramProxy::factory()->create(['username' => 'fixture-user', 'password' => 'fixture-secret']);
        $config = $proxy->proxyConfig();
        $success = ['ok' => true, 'stage' => 'complete', 'error' => null, 'tunnel_ms' => 10,
            'rtt_ms' => 40, 'sent_bytes' => 42, 'received_bytes' => 101];
        $failure = ['ok' => false, 'stage' => 'response', 'error' => 'response_timeout', 'tunnel_ms' => 12,
            'rtt_ms' => null, 'sent_bytes' => 42, 'received_bytes' => 0];
        $this->mock(TelegramProxyProbeTransport::class, function ($mock) use ($config, $success, $failure): void {
            $mock->shouldReceive('mtproto')->twice()->with($config)->andReturnNull();
            $mock->shouldReceive('https')->twice()->with($config)->andReturn(302);
            $mock->shouldReceive('httpsDestination')->twice()->with($config, 'telegram_web')->andReturn(200);
            $mock->shouldReceive('httpsDestination')->twice()->with($config, 'google')->andReturn(204);
            $mock->shouldReceive('httpsDestination')->twice()->with($config, 'cloudflare')->andThrow(new TimeoutException('fixture-secret'));
            $mock->shouldReceive('httpsDestination')->twice()->with($config, 'cloudflare_ip')->andReturn(301);
            $mock->shouldReceive('gateway')->twice()->andReturn(['status' => 'reachable', 'interface' => 'eth0', 'sent' => 2, 'received' => 2, 'avg_rtt_ms' => 2.5]);
            $mock->shouldReceive('tcpCounters')->times(4)->andReturn(['out_segments' => 100, 'retransmitted_segments' => 3], ['out_segments' => 120, 'retransmitted_segments' => 5], ['out_segments' => 200, 'retransmitted_segments' => 5], ['out_segments' => 220, 'retransmitted_segments' => 5]);
            $mock->shouldReceive('dns')->twice()->with($config)->andReturn(['ok' => true, 'latency_ms' => 45, 'http_status' => 200, 'answer_count' => 1, 'error' => null]);
            $mock->shouldReceive('proxyTcp')->twice()->with($config)->andReturnNull();
            $mock->shouldReceive('packet')->times(6)->with($config)->andReturn($success, $failure, $success, $success, $failure, $success);
        });
        $route = route('api.v1.admin.telegram.proxy-probe');
        $this->postJson($route, ['telegram_proxy_id' => $proxy->id, 'include_packets' => true])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->postJson($route, ['telegram_proxy_id' => $proxy->id, 'include_packets' => true])->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->postJson($route, ['telegram_proxy_id' => $proxy->id, 'include_packets' => true])->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->postJson($route, ['telegram_proxy_id' => $proxy->id, 'include_packets' => 'invalid'])->assertUnprocessable();
        $response = $this->postJson($route, ['telegram_proxy_id' => $proxy->id, 'include_packets' => true])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('proxy_tcp.ok', true)->assertJsonPath('packets.ok', false)->assertJsonPath('packets.attempts', 3)
            ->assertJsonPath('packets.successful', 2)->assertJsonPath('packets.failed', 1)
            ->assertJsonPath('packets.avg_rtt_ms', 40)->assertJsonPath('packets.sent_bytes', 126)
            ->assertJsonPath('packets.received_bytes', 202)->assertJsonPath('packets.samples.1.error', 'response_timeout')
            ->assertJsonCount(5, 'destinations')
            ->assertJsonPath('destinations.0.id', 'telegram_api')
            ->assertJsonPath('destinations.0.http_status', 302)
            ->assertJsonPath('destinations.2.http_status', 204)
            ->assertJsonPath('destinations.3.error', 'Connection timed out.')
            ->assertJsonPath('destinations.4.host', '1.1.1.1')
            ->assertJsonPath('dns.answer_count', 1)
            ->assertJsonPath('host_network.gateway.status', 'reachable')
            ->assertJsonPath('host_network.tcp_delta.out_segments', 20)
            ->assertJsonPath('host_network.tcp_delta.retransmitted_segments', 2);
        $response->assertDontSee('fixture-user')->assertDontSee('fixture-secret');
        $this->artisan('telegram:proxy-probe', ['--proxy' => $proxy->id, '--json' => true])->assertExitCode(1);
        $this->assertIsInt($response->json('history_id'));
        $history = $this->getJson(route('api.v1.admin.telegram.proxy-probe.history', ['telegram_proxy_id' => $proxy->id]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.source', 'cli')->assertJsonPath('items.1.source', 'api')
            ->assertJsonPath('items.1.id', $response->json('history_id'))
            ->assertJsonPath('items.1.result.destinations.3.ok', false);
        $history->assertDontSee('fixture-user')->assertDontSee('fixture-secret');
        $this->getJson(route('settings.proxies.probe.history'))->assertOk()->assertJsonCount(0, 'items');
        $this->artisan('telegram:proxy-probe', ['--proxy' => $proxy->id, '--history' => true])->assertExitCode(0);
    }

    public function test_history_is_authorized_bounded_paginated_and_profile_scoped(): void
    {
        $route = route('api.v1.admin.telegram.proxy-probe.history');
        $this->getJson($route)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->getJson($route)->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->getJson($route)->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $proxy = TelegramProxy::factory()->create();
        $history = app(TelegramProxyProbeHistory::class);
        $ids = [];
        for ($i = 0; $i < 103; $i++) {
            $ids[] = $history->record($proxy->id, false, 'socks5', 'panel', now(), $i, ['mtproto' => ['ok' => true]]);
        }
        $this->assertNotContains(null, $ids);
        $this->assertDatabaseCount('telegram_proxy_probe_history', 100);
        $direct = $history->record(null, false, 'direct', 'cli', now(), 0, ['mtproto' => ['ok' => false]]);
        $worker = $history->record(null, true, 'http', 'cli', now(), 0, ['mtproto' => ['ok' => true]]);
        $this->getJson($route)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $direct);
        $this->getJson($route.'?worker=1')->assertOk()->assertJsonPath('items.0.id', $worker);
        $first = $this->getJson($route.'?telegram_proxy_id='.$proxy->id)->assertOk()->assertJsonCount(20, 'items')
            ->assertJsonPath('items.0.id', $ids[102])->assertJsonPath('next_before', $ids[83]);
        $this->getJson($route.'?telegram_proxy_id='.$proxy->id.'&before='.$first->json('next_before'))
            ->assertOk()->assertJsonPath('items.0.id', $ids[82]);
        $this->getJson($route.'?telegram_proxy_id='.$proxy->id.'&worker=1')->assertUnprocessable();
        $this->getJson($route.'?before=0')->assertUnprocessable();
        $proxy->delete();
        $this->assertDatabaseCount('telegram_proxy_probe_history', 2);
    }

    public function test_fixed_destination_allowlist_rejects_arbitrary_url_before_network(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TelegramProxyProbeTransport)->httpsDestination(null, 'http://127.0.0.1/');
    }

    public function test_cli_requires_explicit_route_selection_and_supports_quick_direct_probe(): void
    {
        $this->mock(TelegramProxyProbeTransport::class, function ($mock): void {
            $mock->shouldReceive('mtproto')->once()->with(null)->andReturnNull();
            $mock->shouldReceive('https')->once()->with(null)->andReturn(200);
            $mock->shouldNotReceive('packet');
        });
        $this->artisan('telegram:proxy-probe')->assertExitCode(2);
        $this->artisan('telegram:proxy-probe', ['--direct' => true, '--worker' => true])->assertExitCode(2);
        $this->artisan('telegram:proxy-probe', ['--direct' => true, '--quick' => true])->assertExitCode(0);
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
