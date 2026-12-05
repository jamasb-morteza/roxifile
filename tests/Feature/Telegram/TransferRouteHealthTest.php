<?php

namespace Tests\Feature\Telegram;

use Amp\TimeoutException;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\TrackedPersonalMusicStream;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TransferRouteHealthTest extends TestCase
{
    use RefreshDatabase;

    private function bot(TelegramProxy $proxy, ?TelegramAccount $account = null): TelegramConnection
    {
        $account ??= TelegramAccount::factory()->bot()->create();

        return TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Bot, 'telegram_account_id' => $account->id,
            'user_id' => $account->user_id, 'telegram_proxy_id' => $proxy->id,
        ]);
    }

    public function test_proxy_fault_isolated_from_other_proxy_and_recovery_requires_success_on_same_route(): void
    {
        $this->freezeTime();
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $proxy = TelegramProxy::factory()->create(['host' => 'first.test', 'username' => 'fixture-user', 'password' => 'fixture-secret']);
        $a = $this->bot($proxy);
        $b = $this->bot($proxy);
        $c = $this->bot(TelegramProxy::factory()->create(['host' => 'second.test']));
        $one = $health->scope($a);
        $same = $health->scope($b);
        $other = $health->scope($c);
        $this->assertSame($one['route'], $same['route']);
        $this->assertNotSame($one['route'], $other['route']);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($one, $fault);
        }

        $this->assertFalse($health->allows($same));
        $this->assertTrue($health->allows($other));
        $this->assertSame(8, $policy->budget());
        $this->assertSame('closed', $policy->state());
        $health->success($other);
        $this->travel(30)->seconds();
        $this->assertTrue($health->allows($one));
        $this->assertTrue($health->recovering($one));
        $health->success($other);
        $health->success($one);
        $this->assertTrue($health->recovering($one));
        $health->failure($one, 'timeout');
        $this->assertFalse($health->allows($one));
        $this->travel(30)->seconds();
        $health->success($one);
        $health->success($one);
        $this->assertFalse($health->recovering($one));
        $encoded = json_encode($health->snapshot(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('fixture-secret', $encoded);
        $this->assertStringNotContainsString('first.test', $encoded);
        $this->assertStringNotContainsString($one['route'], $encoded);
    }

    public function test_sequential_rpc_timeouts_open_route_across_long_calls_and_worker_restart(): void
    {
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($this->bot(TelegramProxy::factory()->create()));
        $health->exception($scope, new TimeoutException('First RPC deadline.'));
        $this->travel(100)->seconds();
        $health->exception($scope, new TimeoutException('Second RPC deadline.'));
        $this->assertTrue($health->allows($scope));

        $this->travel(100)->seconds();
        $health = new TransferRouteHealth;
        $health->exception($scope, new TimeoutException('Third RPC deadline.'));

        $this->assertFalse($health->allows($scope));
        $this->assertSame(30, $health->remaining($scope));
        $this->assertFalse((new TransferRouteHealth)->allows($scope));
    }

    public function test_success_resets_durable_timeout_streak_and_old_timeouts_do_not_open_route(): void
    {
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($this->bot(TelegramProxy::factory()->create()));
        $health->failure($scope, 'timeout');
        $this->travel(100)->seconds();
        $health->failure($scope, 'timeout');
        $health->success($scope);
        $health = new TransferRouteHealth;
        $this->travel(100)->seconds();
        $health->failure($scope, 'timeout');
        $this->assertTrue($health->allows($scope));
        $this->travel(301)->seconds();
        $health->failure($scope, 'timeout');
        $this->travel(100)->seconds();
        $health->failure($scope, 'timeout');

        $this->assertTrue($health->allows($scope));
    }

    public function test_flood_wait_is_account_scoped_and_changed_proxy_config_has_new_identity(): void
    {
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $proxy = TelegramProxy::factory()->create();
        $first = $this->bot($proxy);
        $second = $this->bot($proxy);
        $one = $health->scope($first);
        $two = $health->scope($second);
        $health->failure($one, 'flood_wait', 45);
        $this->assertFalse($health->allows($one));
        $this->assertTrue($health->allows($two));
        $this->assertSame(1, $health->snapshot()['account_cooldowns']);
        $proxy->update(['port' => 2080]);
        $changed = $health->scope($first->fresh());
        $this->assertNotSame($one['route'], $changed['route']);
        $this->assertFalse($health->allows($changed), 'Account cooldown survives a proxy edit.');
        $this->travel(45)->seconds();
        $this->assertTrue($health->allows($changed));
        $health->failure($changed, 'unauthorized');
        $this->assertSame(1, $health->snapshot()['authorization_faults']);
        $this->assertTrue($health->allows($changed));
    }

    public function test_shared_roxi_scope_ignores_connection_proxy_and_personal_scope_is_account_local(): void
    {
        $health = app(TransferRouteHealth::class);
        $account = TelegramAccount::factory()->system()->create();
        $proxy = TelegramProxy::factory()->create();
        $roxi = TelegramConnection::factory()->connected()->create(['telegram_account_id' => $account->id]);
        $invite = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Invite, 'telegram_account_id' => $account->id, 'telegram_proxy_id' => $proxy->id]);
        $this->assertSame($health->scope($roxi), $health->scope($invite));
        $personal = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Personal, 'telegram_proxy_id' => $proxy->id]);
        $other = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Personal, 'telegram_proxy_id' => $proxy->id]);
        $this->assertNotSame($health->scope($personal)['route'], $health->scope($other)['route']);
        $this->assertNotSame($health->scope($personal)['route'], $health->scope($roxi)['route']);
    }

    public function test_durable_route_and_account_state_is_restored_and_only_approved_fallback_is_selected(): void
    {
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test', 'username' => 'private-user', 'password' => 'private-password']);
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $third = TelegramProxy::factory()->create(['host' => 'third.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $fallback->update(['fallback_proxy_id' => $third->id]);
        $connection = $this->bot($primary);
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($connection);
        $this->assertSame('primary.test', $health->botSelection($connection)['proxy']['host']);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }

        // Recreate the service to model a worker restart (real database).
        $restored = new TransferRouteHealth;
        $this->assertFalse($restored->allows($scope));
        $this->assertSame('fallback.test', $restored->botSelection($connection)['proxy']['host']);
        $this->assertSame('fallback.test', $restored->runBot($connection, fn ($proxy) => $proxy['host']));
        $this->assertSame(1, $restored->snapshot()['fallback_selections']);
        $this->assertTrue($restored->snapshot()['persistence_available']);
        $saved = DB::table('telegram_route_health_state')->where('id', 1)->value('state');
        $this->assertStringNotContainsString('private-password', $saved);
        $this->assertStringNotContainsString('primary.test', $saved);
        $this->assertStringNotContainsString('fallback.test', $saved);

        $restored->failure($scope, 'flood_wait', 45);
        $restarted = new TransferRouteHealth;
        $this->assertFalse($restarted->allows($restarted->botSelection($connection)['scope']));
        $this->assertFalse($restarted->botSelection($connection)['fallback'], 'Account cooldown cannot be bypassed.');
        $this->travel(45)->seconds();
        $this->assertSame('primary.test', $restarted->botSelection($connection)['proxy']['host']);
        // Only one primary recovery operation at a time; a new request
        // during that operation can take the explicit fallback.
        $restarted->runBot($connection, function ($proxy) use ($restarted, $connection): void {
            $this->assertSame('primary.test', $proxy['host']);
            $this->assertSame('fallback.test', $restarted->botSelection($connection)['proxy']['host']);
        });
        $this->assertTrue($restarted->recovering($scope));
        $restarted->runBot($connection, fn ($proxy) => $proxy['host']);
        $this->assertFalse($restarted->recovering($scope));
        $this->assertFalse((new TransferRouteHealth)->recovering($scope));

        foreach (['network', 'timeout', 'network'] as $fault) {
            $restarted->failure($scope, $fault);
        }
        $alternate = $restarted->botSelection($connection)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $restarted->failure($alternate, $fault);
        }
        $this->assertFalse($restarted->allows($restarted->botSelection($connection)['scope']));
        $this->assertFalse($restarted->botSelection($connection)['fallback'], 'Do not traverse fallback chains.');
        app(AdaptiveWorkerCapacity::class)->setMode('manual');
        $this->assertSame('primary.test', $restarted->botSelection($connection)['proxy']['host']);
        $connection->update(['proxy_bypass' => true]);
        $this->assertNull($restarted->botSelection($connection->fresh())['proxy']);
    }

    public function test_personal_ipc_observation_reports_mismatch_without_exposing_proxy_settings(): void
    {
        $this->freezeTime();
        $proxy = TelegramProxy::factory()->create(['host' => 'expected.test', 'username' => 'fixture-user', 'password' => 'fixture-secret']);
        $connection = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Personal, 'telegram_proxy_id' => $proxy->id]);
        $health = app(TransferRouteHealth::class);
        $settings = (new Connection)->setRetry(false)->addProxy(
            SocksProxy::class,
            ['address' => 'expected.test', 'port' => 1080, 'username' => 'fixture-user', 'password' => 'fixture-secret'],
        );
        $health->observePersonal($connection, $settings);
        $this->assertTrue($health->snapshot()['personal_observations'][0]['matches_config']);
        $health->observePersonal($connection, new Connection);
        $snapshot = $health->snapshot();
        $this->assertFalse($snapshot['personal_observations'][0]['matches_config']);
        $this->assertStringNotContainsString('fixture-secret', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('expected.test', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->travel(301)->seconds();
        $this->assertSame([], $health->snapshot()['personal_observations']);
    }

    public function test_queue_admission_uses_approved_route_and_not_revoked_cached_fallback(): void
    {
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test']);
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $health = app(TransferRouteHealth::class);
        $account = $connection->account;
        $known = ['proxy' => $fallback->proxyConfig()];
        $manager = $this->mock(PersonalTelegramRuntimeManager::class);
        $manager->shouldReceive('knownProxy')->andReturn($known);
        $active = $health->personalSelection($account, $known, false)['scope'];
        $this->assertSame($active, $health->admissionScope($connection));
        $primaryScope = $health->personalSelection($account, null, false)['scope'];
        foreach (range(1, 3) as $fault) {
            $health->failure($primaryScope, 'network');
        }
        $this->assertTrue($health->allows($health->admissionScope($connection)));
        $primary->update(['fallback_proxy_id' => null]);
        $this->assertSame($primaryScope, $health->admissionScope($connection->fresh()));
        $this->assertFalse($health->allows($health->admissionScope($connection->fresh())));
    }

    public function test_personal_handoff_uses_only_explicit_fallback_and_keeps_generation_pinned_until_safe_failback(): void
    {
        $this->freezeTime();
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test']);
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $account = $connection->account;
        $health = app(TransferRouteHealth::class);
        $knownPrimary = ['proxy' => $primary->proxyConfig()];
        $knownFallback = ['proxy' => $fallback->proxyConfig()];
        $scope = $health->personalSelection($account, $knownPrimary, true)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }

        $cold = $health->personalSelection($account, null, true);
        $this->assertFalse($cold['handoff']);
        $this->assertFalse($health->allows($cold['scope']));
        $selected = $health->personalSelection($account, $knownPrimary, true);
        $this->assertTrue($selected['handoff']);
        $this->assertSame($fallback->proxyConfig(), $selected['proxy']);
        $this->assertTrue($health->allows($selected['scope']));
        $this->assertNotSame($scope['route'], $selected['scope']['route']);
        $this->assertFalse($health->personalSelection($account, $knownPrimary, false)['handoff']);
        $this->assertSame($primary->proxyConfig(), $health->personalSelection($account, $knownPrimary, false)['proxy']);

        $generation = ResumableUpload::factory()->create([
            'telegram_connection_id' => $connection->id, 'telegram_file_id' => 123,
            'telegram_state' => 'waiting', 'state' => 'receiving',
        ]);
        $this->travel(30)->seconds();
        $this->assertSame($fallback->proxyConfig(), $health->personalSelection($account, $knownFallback, true)['proxy']);
        $this->assertFalse($health->personalSelection($account, $knownFallback, true)['handoff']);
        $this->assertSame($fallback->proxyConfig(), $health->personalSelection($account, $knownFallback, false)['proxy']);

        $generation->forceFill(['telegram_state' => 'published'])->save();
        $this->assertTrue($health->personalSelection($account, $knownFallback, true)['handoff']);
        $this->assertSame($primary->proxyConfig(), $health->personalSelection($account, $knownFallback, true)['proxy']);
        config(['resumable-upload.personal_proxy_handoff_enabled' => false]);
        $this->assertFalse($health->personalSelection($account, $knownFallback, true)['handoff']);
    }

    public function test_personal_failback_after_fallback_failure_does_not_override_uncertain_publication(): void
    {
        $this->freezeTime();
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test', 'fallback_proxy_id' => $fallback->id]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $account = $connection->account;
        $health = app(TransferRouteHealth::class);
        $known = ['proxy' => $fallback->proxyConfig()];
        $generation = ResumableUpload::factory()->create([
            'telegram_connection_id' => $connection->id, 'telegram_file_id' => 123,
            'telegram_state' => 'waiting', 'state' => 'receiving',
        ]);
        $fallbackScope = $health->personalSelection($account, $known, false)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($fallbackScope, $fault);
        }

        $selected = $health->personalSelection($account, $known, true);
        $this->assertTrue($selected['handoff']);
        $this->assertSame($primary->proxyConfig(), $selected['proxy']);

        $generation->forceFill(['publication_started_at' => now(), 'telegram_state' => 'needs_review'])->save();
        $selected = $health->personalSelection($account, $known, true);
        $this->assertFalse($selected['handoff']);
        $this->assertSame($fallback->proxyConfig(), $selected['proxy']);
    }

    public function test_music_producer_faults_are_attributed_to_captured_route_but_browser_disposal_is_not(): void
    {
        $this->freezeTime();
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $connection = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Personal]);
        $known = ['proxy' => ['type' => 'socks5', 'host' => 'actual.test', 'port' => 1080]];
        $manager = \Mockery::mock(PersonalTelegramRuntimeManager::class);
        $manager->shouldReceive('knownProxy')->once()->andReturn($known);
        app()->instance(PersonalTelegramRuntimeManager::class, $manager);
        $scope = $health->personalMusicScope($connection->account);
        $this->assertNotNull($scope);

        for ($i = 0; $i < 3; $i++) {
            $response = TrackedPersonalMusicStream::produce(206, [], new PersonalSessionActivity,
                static fn () => throw new TimeoutException('Fixture timeout.'), routeScope: $scope);
            $response->getBody()->close();
            \Amp\delay(0.001);
        }
        $this->assertTrue($health->allows($scope));
        for ($i = 0; $i < 3; $i++) {
            $response = TrackedPersonalMusicStream::produce(206, [], new PersonalSessionActivity,
                static fn () => throw new TimeoutException('Fixture timeout.'), routeScope: $scope);
            $this->assertNull($response->getBody()->read());
        }
        $this->assertFalse($health->allows($scope));
        $this->assertTrue($health->allows($health->scope($connection)), 'Do not charge the configured route instead of the captured route.');
    }

    public function test_personal_handoff_never_bypasses_account_cooldown_or_unconfirmed_publication(): void
    {
        $this->freezeTime();
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create();
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $account = $connection->account;
        $health = app(TransferRouteHealth::class);
        $known = ['proxy' => $primary->proxyConfig()];
        $scope = $health->personalSelection($account, $known, true)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $health->failure($scope, 'flood_wait', 5);
        $this->assertFalse($health->personalSelection($account, $known, true)['handoff']);
        $this->travel(5)->seconds();
        $uncertain = ResumableUpload::factory()->create([
            'telegram_connection_id' => $connection->id, 'publication_started_at' => now(),
            'telegram_state' => 'needs_review', 'publication_file_id' => null,
        ]);
        $this->assertFalse($health->personalSelection($account, $known, true)['handoff']);
        $this->assertSame($primary->proxyConfig(), $health->personalSelection($account, $known, true)['proxy']);
        $uncertain->delete();
        $this->assertTrue($health->personalSelection($account, $known, true)['handoff']);

        $connection->update(['proxy_bypass' => true, 'telegram_proxy_id' => null]);
        $direct = $health->personalSelection($account, $known, true);
        $this->assertNull($direct['proxy']);
        $this->assertFalse($direct['handoff']);
    }

    public function test_personal_transport_rejects_stale_ipc_settings_before_payload_when_handoff_enabled(): void
    {
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $connection = TelegramConnection::factory()->connected()->create(['method' => TelegramMethod::Personal]);
        $expected = ['type' => 'socks5', 'host' => 'fixture.test', 'port' => 1080];
        $manager = \Mockery::mock(PersonalTelegramRuntimeManager::class);
        $manager->shouldReceive('knownProxy')->twice()->with(\Mockery::on(fn ($actual) => $actual->is($connection->account)))->andReturn(['proxy' => $expected]);
        app()->instance(PersonalTelegramRuntimeManager::class, $manager);
        $health = app(TransferRouteHealth::class);
        $settings = (new Connection)->setRetry(false)->addProxy(
            SocksProxy::class, ['address' => 'fixture.test', 'port' => 1080],
        );
        $health->assertPersonalRoute($connection, $settings);
        $this->expectException(PersonalSessionBusy::class);
        $health->assertPersonalRoute($connection, new Connection);
    }
}
