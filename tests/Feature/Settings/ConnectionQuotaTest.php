<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConnectionQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_limit_is_shared_across_methods_and_counts_disabled_and_pending_connections(): void
    {
        config(['telegram.default_connection_limit' => 2]);
        Queue::fake();
        $member = User::factory()->create();
        $existing = TelegramConnection::factory()->create(['user_id' => $member->id, 'status' => 'disabled']);
        TelegramConnection::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->actingAs($member)->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertAccepted();
        $this->postJson('/telegram/connections/invite', ['name' => 'Invite', 'target' => '@example_user'])->assertConflict();
        $this->postJson('/telegram/connections/roxi', ['name' => 'Roxi'])->assertConflict();
        $this->postJson('/telegram/connections/bot', ['name' => 'Bot', 'token' => '123456:fixture_token'])->assertConflict();
        $this->assertSame(2, $member->telegramConnections()->count());
        Http::assertNothingSent();

        $existing->delete();
        $this->postJson('/telegram/connections/invite', ['name' => 'Invite', 'target' => '@example_user'])->assertCreated();
        $this->assertSame(2, $member->telegramConnections()->count());
    }

    public function test_super_admin_is_exempt_and_regular_user_zero_limit_disables_new_connections(): void
    {
        config(['telegram.default_connection_limit' => 0]);
        Queue::fake();
        $member = User::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($member)->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertConflict();
        $this->assertSame(0, $member->telegramConnections()->count());
        $this->actingAs($admin)->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertAccepted();
        $this->postJson('/telegram/connections/roxi', ['name' => 'Roxi'])->assertCreated();
        $this->assertSame(2, $admin->telegramConnections()->count());
    }

    public function test_admin_can_override_and_reset_limit_without_removing_existing_connections(): void
    {
        config(['telegram.default_connection_limit' => 1]);
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $payload = ['name' => $member->name, 'email' => $member->email, 'role' => 'user'];
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->patch(route('settings.users.update', $member), [...$payload, 'connection_limit' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3, $member->fresh()->effectiveConnectionLimit());

        $this->actingAs($member->fresh())->postJson('/telegram/connections/roxi', ['name' => 'Roxi'])->assertCreated();
        $this->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertAccepted();
        $this->postJson('/telegram/connections/invite', ['name' => 'Invite', 'target' => '@example_user'])->assertCreated();
        $this->postJson('/telegram/connections/roxi', ['name' => 'Extra'])->assertConflict();

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->patch(route('settings.users.update', $member), $payload)->assertSessionHasNoErrors();
        $this->assertSame(3, $member->fresh()->connection_limit);
        $this->patch(route('settings.users.update', $member), [...$payload, 'connection_limit' => null])->assertSessionHasNoErrors();
        $this->assertNull($member->fresh()->connection_limit);
        $this->assertSame(1, $member->fresh()->effectiveConnectionLimit());
        $this->assertSame(3, $member->telegramConnections()->count());
        $this->actingAs($member->fresh())->postJson('/telegram/connections/invite', ['name' => 'Extra', 'target' => '@example_user'])->assertConflict();
        $this->assertSame(3, $member->telegramConnections()->count());
    }

    public function test_admin_can_set_zero_limit_and_invalid_values_are_rejected(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $data = ['name' => $member->name, 'email' => $member->email, 'role' => 'user'];
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([-1, 1.5, 'unlimited', 2147483648] as $invalid) {
            $this->patchJson(route('settings.users.update', $member), [...$data, 'connection_limit' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('connection_limit');
        }
        $this->patch(route('settings.users.update', $member), [...$data, 'connection_limit' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, $member->fresh()->connection_limit);

        $this->actingAs($member->fresh())->patchJson(route('settings.users.update', $member), [...$data, 'connection_limit' => 100])->assertForbidden();
        $this->assertSame(0, $member->fresh()->connection_limit);
    }

    public function test_admin_can_define_a_limit_at_creation_and_default_changes_apply_without_an_override(): void
    {
        config(['telegram.default_connection_limit' => 5]);
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post(route('settings.users.store'), [
            'name' => 'Quota fixture',
            'email' => 'quota@example.test',
            'role' => 'user',
            'connection_limit' => 8,
            'personal_telegram_account_limit' => 4,
            'password' => 'fixture-password',
            'password_confirmation' => 'fixture-password',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $custom = User::query()->where('email', 'quota@example.test')->firstOrFail();
        $default = User::factory()->create();

        $this->assertSame(8, $custom->effectiveConnectionLimit());
        $this->assertSame(4, $custom->effectivePersonalTelegramAccountLimit());
        $this->assertSame(5, $default->effectiveConnectionLimit());
        config(['telegram.default_connection_limit' => 2]);
        $this->assertSame(8, $custom->effectiveConnectionLimit());
        $this->assertSame(2, $default->effectiveConnectionLimit());
    }

    public function test_personal_account_quota_is_independent_of_storage_quota_and_counts_pending_and_disabled_accounts(): void
    {
        config(['telegram.default_connection_limit' => 5, 'telegram.default_personal_account_limit' => 2]);
        Queue::fake();
        $member = User::factory()->create();
        $other = User::factory()->create();
        $payload = ['name' => 'Personal archive', 'login_method' => 'qr'];
        $this->actingAs($other)->postJson('/telegram/connections/personal', $payload)->assertAccepted();
        $this->actingAs($member)->postJson('/telegram/connections/personal', $payload)->assertAccepted();
        $member->telegramConnections()->update(['status' => 'disabled']);
        $this->postJson('/telegram/connections/personal', $payload)->assertAccepted();
        $this->postJson('/telegram/connections/personal', $payload)->assertConflict();
        $this->postJson('/telegram/connections/invite', ['name' => 'Invite', 'target' => '@example_user'])->assertCreated();
        $this->assertSame(2, $member->personalTelegramAccounts()->count());
        $this->assertSame(3, $member->telegramConnections()->count());
        Http::assertNothingSent();
    }

    public function test_admin_can_persist_global_personal_account_quota_and_reset_user_override(): void
    {
        config(['telegram.default_personal_account_limit' => 1]);
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $custom = User::factory()->create();
        $payload = ['name' => $custom->name, 'email' => $custom->email, 'role' => 'user'];
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->put(route('settings.users.personal-quota'), ['default_personal_account_limit' => 2])->assertSessionHasNoErrors()->assertRedirect();
        $this->patch(route('settings.users.update', $custom), [...$payload, 'personal_telegram_account_limit' => 3])->assertSessionHasNoErrors();
        $this->patch(route('settings.users.update', $custom), $payload)->assertSessionHasNoErrors();
        $this->assertSame(3, $custom->fresh()->effectivePersonalTelegramAccountLimit());
        $this->assertSame(2, $member->fresh()->effectivePersonalTelegramAccountLimit());
        $this->assertNull($admin->effectivePersonalTelegramAccountLimit());

        $this->actingAs($custom)->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertAccepted();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->put(route('settings.users.personal-quota'), ['default_personal_account_limit' => 0])->assertSessionHasNoErrors();
        $this->assertSame(3, $custom->fresh()->effectivePersonalTelegramAccountLimit());
        $this->patch(route('settings.users.update', $custom), [...$payload, 'personal_telegram_account_limit' => null])->assertSessionHasNoErrors();
        $this->assertSame(0, $custom->fresh()->effectivePersonalTelegramAccountLimit());
        $this->actingAs($custom)->postJson('/telegram/connections/personal', ['name' => 'Extra', 'login_method' => 'qr'])->assertConflict();
        $this->assertSame(1, $custom->personalTelegramAccounts()->count());
    }

    public function test_personal_account_quota_requires_admin_and_rejects_invalid_values(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $payload = ['name' => $member->name, 'email' => $member->email, 'role' => 'user'];
        $url = route('settings.users.personal-quota');
        $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()]);
        $this->putJson($url, ['default_personal_account_limit' => 2])->assertForbidden();
        $this->patchJson(route('settings.users.update', $member), [...$payload, 'personal_telegram_account_limit' => 2])->assertForbidden();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([-1, 1.5, 'unlimited', 2147483648] as $invalid) {
            $this->putJson($url, ['default_personal_account_limit' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('default_personal_account_limit');
            $this->patchJson(route('settings.users.update', $member), [...$payload, 'personal_telegram_account_limit' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('personal_telegram_account_limit');
        }
        $this->assertNull($member->fresh()->personal_telegram_account_limit);
    }

    public function test_personal_quota_does_not_grant_proxy_administration_or_bypass_total_connection_quota(): void
    {
        Queue::fake();
        $member = User::factory()->create();
        $member->forceFill(['personal_telegram_account_limit' => 3, 'connection_limit' => 1])->save();
        $this->actingAs($member)->postJson('/telegram/connections/personal', ['name' => 'Direct', 'login_method' => 'qr', 'proxy_bypass' => true])->assertUnprocessable()->assertJsonValidationErrors('proxy_bypass');
        $this->postJson('/telegram/connections/personal', ['name' => 'Personal', 'login_method' => 'qr'])->assertAccepted();
        $this->postJson('/telegram/connections/personal', ['name' => 'Extra', 'login_method' => 'qr'])->assertConflict();
        $this->assertSame(1, $member->personalTelegramAccounts()->count());
    }

    public function test_quota_is_exposed_in_user_and_connection_pages(): void
    {
        config(['telegram.default_connection_limit' => 5, 'telegram.default_personal_account_limit' => 1]);
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $member->forceFill(['connection_limit' => 2, 'personal_telegram_account_limit' => 2])->save();
        TelegramConnection::factory()->create(['user_id' => $member->id]);
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('settings.users.index'))->assertInertia(fn (Assert $page) => $page
            ->where('default_connection_limit', 5)
            ->where('default_personal_account_limit', 1)
            ->where('users.data.0.effective_personal_account_limit', null)
            ->where('users.data.1.personal_telegram_account_limit', 2)
            ->where('users.data.1.effective_personal_account_limit', 2)
            ->where('users.data.1.personal_accounts_count', 0)
            ->where('users.data.0.effective_connection_limit', null)
            ->where('users.data.1.connection_limit', 2)
            ->where('users.data.1.effective_connection_limit', 2)
            ->where('users.data.1.connections_count', 1));
        $this->actingAs($member)->get('/telegram/connections')->assertInertia(fn (Assert $page) => $page
            ->where('connection_limit', 2)->where('personal_account_limit', 2)->where('personal_account_count', 0)->has('connections', 1));
        $this->get('/settings/telegram')->assertInertia(fn (Assert $page) => $page
            ->where('connection_limit', 2)->where('personal_account_limit', 2)->where('personal_account_count', 0)->has('connections', 1));
    }
}
