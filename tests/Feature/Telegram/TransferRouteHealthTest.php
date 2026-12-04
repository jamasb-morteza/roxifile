<?php

namespace Tests\Feature\Telegram;

use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
