<?php

namespace Tests\Feature\Telegram;

use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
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
}
