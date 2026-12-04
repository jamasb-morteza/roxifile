<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\ManageTelegramProxies;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Runtime\MadelineProtoFactory;
use App\Domains\Telegram\Services\TelegramProxyResolver;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TelegramProxyManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_proxy_profiles_without_exposing_credentials(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $data = ['name' => 'Primary proxy', 'type' => 'socks5', 'host' => 'proxy.example.test', 'port' => 1080,
            'username' => 'fixture-user', 'password' => 'fixture-password'];
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post(route('settings.proxies.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $proxy = TelegramProxy::query()->firstOrFail();
        $this->assertSame($data['username'], $proxy->username);
        $this->assertSame($data['password'], $proxy->password);
        $this->assertNotSame($data['username'], $proxy->getRawOriginal('username'));
        $this->assertNotSame($data['password'], $proxy->getRawOriginal('password'));

        $this->get(route('settings.proxies.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/Proxies')->where('proxies.0.name', $data['name'])
            ->where('proxies.0.credentials_configured', true)
            ->missing('proxies.0.username')->missing('proxies.0.password'));
        $this->patch(route('settings.proxies.update', $proxy), [
            'name' => 'Updated proxy', 'type' => 'http', 'host' => 'proxy2.example.test', 'port' => 8080,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Updated proxy', $proxy->fresh()->name);
        $this->assertSame($data['password'], $proxy->fresh()->password);
        $this->patch(route('settings.proxies.update', $proxy), [
            'name' => 'Updated proxy', 'type' => 'http', 'host' => 'proxy2.example.test', 'port' => 8080,
            'clear_credentials' => true,
        ])->assertSessionHasNoErrors();
        $this->assertNull($proxy->fresh()->password);
        $this->assertNull($proxy->fresh()->username);
        $this->delete(route('settings.proxies.destroy', $proxy))->assertSessionHasNoErrors();
        $this->assertNull($proxy->fresh());
    }

    public function test_worker_default_always_uses_fixed_singleton_id_even_when_sequence_has_advanced(): void
    {
        // Simulate older installations with a stray settings row. The
        // singleton must not depend on an auto-increment sequence.
        TelegramWorkerSettings::query()->forceCreate([
            'id' => 99, 'proxy_type' => 'socks5', 'proxy_host' => 'unrelated.test', 'proxy_port' => 1080,
        ]);
        $proxy = TelegramProxy::factory()->create();
        app(ManageTelegramProxies::class)->setDefault($proxy->id);
        $this->assertDatabaseHas('telegram_worker_settings', ['id' => 1, 'telegram_proxy_id' => $proxy->id]);
        $this->assertDatabaseHas('telegram_worker_settings', ['id' => 99, 'proxy_host' => 'unrelated.test']);
        $this->assertSame($proxy->proxyConfig(), app(TelegramProxyResolver::class)->workerDefault());
    }

    public function test_admin_assigns_explicit_fallback_preserves_it_on_legacy_edit_and_prevents_referenced_deletion(): void
    {
        $this->withoutVite()->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => time()]);
        $primary = TelegramProxy::factory()->create(['name' => 'Primary']);
        $fallback = TelegramProxy::factory()->create(['name' => 'Fallback']);
        $data = ['name' => 'Primary', 'type' => 'socks5', 'host' => 'primary.test', 'port' => 1080];
        $this->patchJson(route('settings.proxies.update', $primary), [...$data, 'fallback_proxy_id' => $primary->id])->assertUnprocessable();
        $this->patch(route('settings.proxies.update', $primary), [...$data, 'fallback_proxy_id' => $fallback->id])->assertSessionHasNoErrors();
        $this->assertSame($fallback->id, $primary->fresh()->fallback_proxy_id);
        $this->patch(route('settings.proxies.update', $primary), $data)->assertSessionHasNoErrors();
        $this->assertSame($fallback->id, $primary->fresh()->fallback_proxy_id);
        $this->get(route('settings.proxies.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proxies.0.fallback_for_count', 1)->where('proxies.1.fallback_proxy_id', $fallback->id));
        $this->delete(route('settings.proxies.destroy', $fallback))->assertSessionHasErrors('proxy');
        $this->patch(route('settings.proxies.update', $primary), [...$data, 'fallback_proxy_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($primary->fresh()->fallback_proxy_id);
        $this->delete(route('settings.proxies.destroy', $fallback))->assertSessionHasNoErrors();
        $this->assertNull($fallback->fresh());
    }

    public function test_proxy_management_is_admin_only_and_requires_password_confirmation(): void
    {
        $proxy = TelegramProxy::factory()->create();
        $member = User::factory()->create();
        $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('settings.proxies.index'))->assertForbidden();
        $this->postJson(route('settings.proxies.store'), [])->assertForbidden();
        $this->patchJson(route('settings.proxies.update', $proxy), [])->assertForbidden();
        $this->deleteJson(route('settings.proxies.destroy', $proxy))->assertForbidden();
        $this->putJson(route('settings.proxies.default'), ['telegram_proxy_id' => $proxy->id])->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0]);
        $this->get(route('settings.proxies.index'))->assertRedirect(route('password.confirm'));
    }

    public function test_admin_can_assign_proxy_and_worker_default_but_cannot_delete_referenced_profile(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $default = TelegramProxy::factory()->create(['host' => 'default.example.test']);
        $specific = TelegramProxy::factory()->create(['host' => 'specific.example.test']);
        $connection = TelegramConnection::factory()->create(['user_id' => $member->id, 'method' => 'bot']);
        $shared = TelegramConnection::factory()->create(['user_id' => $member->id, 'method' => 'invite']);
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->put(route('settings.proxies.default'), ['telegram_proxy_id' => $default->id])->assertSessionHasNoErrors();
        $this->patchJson(route('settings.connections.update', $connection), ['telegram_proxy_id' => $specific->id])->assertOk();
        $this->assertSame($specific->id, $connection->fresh()->telegram_proxy_id);
        $this->patchJson(route('settings.connections.update', $shared), ['telegram_proxy_id' => $specific->id])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->where('connections.data.0.proxy_name', $specific->name)
            ->where('connections.data.1.can_select_proxy', false));
        $resolver = app(TelegramProxyResolver::class);
        $this->assertSame('specific.example.test', $resolver->forConnection($connection->fresh())['host']);
        $this->assertSame('default.example.test', $resolver->forConnection($shared)['host']);
        $this->delete(route('settings.proxies.destroy', $specific))->assertSessionHasErrors('proxy');
        $this->delete(route('settings.proxies.destroy', $default))->assertSessionHasErrors('proxy');

        $this->actingAs($member)->patchJson('/telegram/connections/'.$connection->id, ['telegram_proxy_id' => $default->id])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->assertSame($specific->id, $connection->fresh()->telegram_proxy_id);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->patchJson(route('settings.connections.update', $connection), ['telegram_proxy_id' => null])->assertOk();
        $this->assertNull($connection->fresh()->telegram_proxy_id);
        $this->delete(route('settings.proxies.destroy', $specific))->assertSessionHasNoErrors();
        $this->put(route('settings.proxies.default'), ['telegram_proxy_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($resolver->workerDefault());
    }

    public function test_personal_and_bot_creation_can_choose_proxy_before_first_network_operation(): void
    {
        Queue::fake();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 123456, 'username' => 'fixture_bot']])]);
        $admin = User::factory()->superAdmin()->create();
        $proxy = TelegramProxy::factory()->create(['host' => 'personal.example.test']);
        $this->actingAs($admin)->postJson('/telegram/connections/personal', [
            'name' => 'Personal', 'login_method' => 'qr', 'telegram_proxy_id' => $proxy->id,
        ])->assertAccepted();
        $this->postJson('/telegram/connections/bot', [
            'name' => 'Bot', 'token' => '123456:fixture_token', 'telegram_proxy_id' => $proxy->id,
        ])->assertCreated();
        $this->assertSame(2, $admin->telegramConnections()->where('telegram_proxy_id', $proxy->id)->count());
        $personal = $admin->telegramConnections()->where('method', 'personal')->firstOrFail();
        $config = config('telegram');
        $config['app_id'] = 12345;
        $config['api_hash'] = str_repeat('a', 32);
        $config['database']['encryption_at_rest_confirmed'] = true;
        $config['proxy_config'] = app(TelegramProxyResolver::class)->forAccount($personal->account);
        $settings = app(MadelineProtoFactory::class)->buildPersonal($config, 'fixture-session');
        $this->assertSame('personal.example.test', $settings->getConnection()->getProxies()[SocksProxy::class][0]['address']);
        $this->assertFalse($settings->getConnection()->getRetry());

        $member = User::factory()->create();
        $this->actingAs($member)->postJson('/telegram/connections/personal', [
            'name' => 'Personal', 'login_method' => 'qr', 'telegram_proxy_id' => $proxy->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->assertSame(0, $member->telegramConnections()->count());
    }

    public function test_admin_can_switch_between_direct_inherited_and_explicit_proxy(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $default = TelegramProxy::factory()->create(['host' => 'default.example.test']);
        $specific = TelegramProxy::factory()->create(['host' => 'specific.example.test']);
        app(ManageTelegramProxies::class)->setDefault($default->id);
        $connection = TelegramConnection::factory()->create(['method' => 'bot', 'telegram_proxy_id' => $specific->id]);
        $resolver = app(TelegramProxyResolver::class);
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->patchJson(route('settings.connections.update', $connection), ['proxy_bypass' => true])->assertOk();
        $this->assertTrue($connection->fresh()->proxy_bypass);
        $this->assertNull($connection->fresh()->telegram_proxy_id);
        $this->assertNull($resolver->forConnection($connection->fresh()));
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->where('connections.data.0.proxy_bypass', true)
            ->where('connections.data.0.telegram_proxy_id', null));

        $this->patchJson(route('settings.connections.update', $connection), ['name' => 'Direct bot'])->assertOk();
        $this->assertTrue($connection->fresh()->proxy_bypass);

        $this->patchJson(route('settings.connections.update', $connection), ['telegram_proxy_id' => $specific->id])->assertOk();
        $this->assertFalse($connection->fresh()->proxy_bypass);
        $this->assertSame('specific.example.test', $resolver->forConnection($connection->fresh())['host']);

        $this->patchJson(route('settings.connections.update', $connection), ['telegram_proxy_id' => null, 'proxy_bypass' => false])->assertOk();
        $this->assertFalse($connection->fresh()->proxy_bypass);
        $this->assertSame('default.example.test', $resolver->forConnection($connection->fresh())['host']);
    }

    public function test_direct_mode_creation_bypasses_the_default_for_personal_and_bot_accounts(): void
    {
        Queue::fake();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => 123456, 'username' => 'fixture_bot']])]);
        $admin = User::factory()->superAdmin()->create();
        $default = TelegramProxy::factory()->create();
        app(ManageTelegramProxies::class)->setDefault($default->id);
        $this->actingAs($admin)->postJson('/telegram/connections/personal', [
            'name' => 'Direct personal', 'login_method' => 'qr', 'proxy_bypass' => true,
        ])->assertAccepted();
        $this->postJson('/telegram/connections/bot', [
            'name' => 'Direct bot', 'token' => '123456:fixture_token', 'proxy_bypass' => true,
        ])->assertCreated();

        $connections = $admin->telegramConnections()->get();
        $this->assertCount(2, $connections);
        $resolver = app(TelegramProxyResolver::class);
        foreach ($connections as $connection) {
            $this->assertTrue($connection->proxy_bypass);
            $this->assertNull($connection->telegram_proxy_id);
            $this->assertNull($resolver->forConnection($connection));
            $this->assertNull($resolver->forAccount($connection->account));
        }

        $config = config('telegram');
        $config['app_id'] = 12345;
        $config['api_hash'] = str_repeat('a', 32);
        $config['database']['encryption_at_rest_confirmed'] = true;
        $factory = app(MadelineProtoFactory::class);
        $previous = $factory->buildPersonal($config, 'fixture-session');
        $this->assertNotEmpty($previous->getConnection()->getProxies());
        $config['proxy_config'] = $resolver->forAccount($connections->firstWhere('method', TelegramMethod::Personal)->account);
        $direct = $factory->buildPersonal($config, 'fixture-session');
        $this->assertSame([], $direct->getConnection()->getProxies());
        $previous->merge($direct);
        $this->assertSame([], $previous->getConnection()->getProxies());
    }

    public function test_direct_mode_rejects_conflicting_proxy_shared_sessions_and_regular_user_overrides(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $proxy = TelegramProxy::factory()->create();
        $connection = TelegramConnection::factory()->create(['user_id' => $member->id, 'method' => 'bot']);
        $shared = TelegramConnection::factory()->create(['method' => 'invite']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->patchJson(route('settings.connections.update', $connection), ['telegram_proxy_id' => $proxy->id, 'proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->postJson('/telegram/connections/personal', ['name' => 'Conflicting', 'login_method' => 'qr', 'telegram_proxy_id' => $proxy->id, 'proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->postJson('/telegram/connections/bot', ['name' => 'Conflicting', 'token' => '123456:fixture_token', 'telegram_proxy_id' => $proxy->id, 'proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');
        $this->patchJson(route('settings.connections.update', $shared), ['proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram_proxy_id');

        $this->actingAs($member)->patchJson('/telegram/connections/'.$connection->id, ['proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('proxy_bypass');
        $this->postJson('/telegram/connections/personal', ['name' => 'Direct personal', 'login_method' => 'qr', 'proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('proxy_bypass');
        $this->postJson('/telegram/connections/bot', ['name' => 'Direct bot', 'token' => '123456:fixture_token', 'proxy_bypass' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('proxy_bypass');
        $this->assertFalse($connection->fresh()->proxy_bypass);
    }

    public function test_worker_no_proxy_default_preserves_explicit_connection_choices(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $default = TelegramProxy::factory()->create(['host' => 'default.example.test']);
        $specific = TelegramProxy::factory()->create(['host' => 'specific.example.test']);
        $inherited = TelegramConnection::factory()->create(['method' => 'bot']);
        $direct = TelegramConnection::factory()->create(['method' => 'bot', 'proxy_bypass' => true]);
        $assigned = TelegramConnection::factory()->create(['method' => 'bot', 'telegram_proxy_id' => $specific->id]);
        $shared = TelegramConnection::factory()->create(['method' => 'invite']);
        $resolver = app(TelegramProxyResolver::class);
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->put(route('settings.proxies.default'), ['telegram_proxy_id' => $default->id])->assertSessionHasNoErrors();
        $this->assertSame('default.example.test', $resolver->forConnection($inherited)['host']);
        $this->assertNull($resolver->forConnection($direct));

        $this->put(route('settings.proxies.default'), ['telegram_proxy_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($resolver->workerDefault());
        $this->assertNull($resolver->forConnection($inherited));
        $this->assertNull($resolver->forConnection($direct));
        $this->assertNull($resolver->forAccount($shared->account));
        $this->assertSame('specific.example.test', $resolver->forConnection($assigned)['host']);

        $this->get(route('settings.proxies.index'))->assertInertia(fn (Assert $page) => $page
            ->where('default_proxy_id', null)
            ->where('legacy_default_configured', false));
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->where('default_proxy_is_direct', true));

        $this->put(route('settings.proxies.default'), ['telegram_proxy_id' => $default->id])->assertSessionHasNoErrors();
        $this->assertSame('default.example.test', $resolver->forConnection($inherited)['host']);
        $this->assertNull($resolver->forConnection($direct));
        $this->assertSame('specific.example.test', $resolver->forConnection($assigned)['host']);
    }

    public function test_bot_account_polling_uses_assigned_proxy_if_unambiguous(): void
    {
        $proxy = TelegramProxy::factory()->create(['host' => 'bot.example.test']);
        $default = TelegramProxy::factory()->create(['host' => 'default.example.test']);
        app(ManageTelegramProxies::class)->setDefault($default->id);
        $account = TelegramAccount::factory()->create(['method' => 'bot', 'is_system' => false]);
        TelegramConnection::factory()->create(['telegram_account_id' => $account->id, 'method' => 'bot', 'telegram_proxy_id' => $proxy->id]);
        $resolver = app(TelegramProxyResolver::class);
        $this->assertSame('bot.example.test', $resolver->forAccount($account)['host']);
        TelegramConnection::factory()->create(['telegram_account_id' => $account->id, 'method' => 'bot']);
        $this->assertSame('default.example.test', $resolver->forAccount($account)['host']);
    }
}
