<?php

namespace Tests\Feature\Settings;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('inertia.ssr.enabled', false);
    }

    public function test_regular_users_are_denied_administration_endpoints(): void
    {
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('settings.users.index'))->assertForbidden();
        $this->get(route('settings.connections.index'))->assertForbidden();
        $this->postJson(route('settings.users.store'), [])->assertForbidden();
        $this->patchJson(route('settings.users.update', $user), [])->assertForbidden();
        $this->deleteJson(route('settings.users.destroy', $user))->assertForbidden();
        $this->patchJson(route('settings.connections.update', $connection), [])->assertForbidden();
        $this->postJson(route('settings.connections.verify', $connection))->assertForbidden();
        $this->deleteJson(route('settings.connections.destroy', $connection))->assertForbidden();
    }

    public function test_administrator_can_list_users_without_private_attributes(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('settings.users.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/Users')
            ->where('users.data.0.id', $admin->id)
            ->where('users.data.0.role', 'super_admin')
            ->missing('users.data.0.password')
            ->missing('users.data.0.remember_token')
            ->where('users.data.1.id', $member->id)
            ->where('users.data.1.role', 'user'));
    }

    public function test_administrator_must_confirm_password_to_access_management(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('settings.users.index'))->assertRedirect(route('password.confirm'));
        $this->get(route('settings.connections.index'))->assertRedirect(route('password.confirm'));
    }

    public function test_administrator_can_update_member_profile_and_role(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->patch(route('settings.users.update', $member), [
            'name' => 'Updated member',
            'email' => 'updated@example.test',
            'role' => 'super_admin',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $member->refresh();
        $this->assertSame('Updated member', $member->name);
        $this->assertTrue($member->isSuperAdmin());
        $this->assertNull($member->email_verified_at);

        $this->patch(route('settings.users.update', $member), [
            'name' => $member->name,
            'email' => $member->email,
            'role' => 'user',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($member->fresh()->isSuperAdmin());
    }

    public function test_administrator_cannot_demote_self_or_set_unknown_role(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->patchJson(route('settings.users.update', $admin), [
            'name' => $admin->name, 'email' => $admin->email, 'role' => 'user',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertTrue($admin->fresh()->isSuperAdmin());

        $this->patchJson(route('settings.users.update', $member), [
            'name' => $member->name, 'email' => $member->email, 'role' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertFalse($member->fresh()->isSuperAdmin());
    }

    public function test_administrator_can_create_member_with_validated_profile(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $data = [
            'name' => 'Example member',
            'email' => 'member@example.test',
            'role' => 'user',
            'password' => 'fixture-password',
            'password_confirmation' => 'fixture-password',
        ];
        $this->post(route('settings.users.store'), $data)->assertSessionHasNoErrors()->assertRedirect(route('settings.users.index'));
        $member = User::query()->where('email', $data['email'])->firstOrFail();
        $this->assertFalse($member->isSuperAdmin());
        $this->assertTrue(Hash::check($data['password'], $member->password));
        $this->postJson(route('settings.users.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_account_removal_preserves_the_admin_session_and_disables_member_access(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $member->id]);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->deleteJson(route('settings.users.destroy', $admin))->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->delete(route('settings.users.destroy', $member))->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        $this->assertNotNull($member->fresh()->deletion_requested_at);
        $this->assertSame('disabled', $connection->fresh()->status->value);
        $this->actingAs($member->fresh())->get(route('profile.edit'))->assertForbidden();
    }

    public function test_admin_connection_management_does_not_grant_access_to_private_files(): void
    {
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $connection = TelegramConnection::factory()->connected()->create();
        $file = File::factory()->uploaded()->create([
            'user_id' => $connection->user_id,
            'telegram_connection_id' => $connection->id,
            'telegram_account_id' => $connection->telegram_account_id,
        ]);
        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('settings.connections.index', ['user' => $connection->user_id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/Connections')
            ->where('connections.data.0.id', $connection->id)
            ->missing('connections.data.0.vault_envelope')
            ->missing('connections.data.0.metadata'));
        $this->patchJson(route('settings.connections.update', $connection), ['name' => 'Updated connection', 'enabled' => false])
            ->assertOk()->assertJsonPath('status', 'disabled');
        $this->assertSame('Updated connection', $connection->fresh()->name);
        $this->patchJson(route('settings.connections.update', $connection), ['enabled' => true])->assertOk();
        $this->postJson(route('settings.connections.verify', $connection))->assertAccepted();
        $this->deleteJson(route('settings.connections.destroy', $connection))->assertUnprocessable();
        $this->assertNotNull($file->fresh());
        $this->assertFalse($admin->can('view', $file));
    }

    public function test_super_admin_has_multiple_personal_connections_but_regular_user_has_one(): void
    {
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $payload = ['name' => 'Personal archive', 'login_method' => 'qr'];
        $this->actingAs($admin)->postJson('/telegram/connections/personal', $payload)->assertAccepted();
        $this->postJson('/telegram/connections/personal', array_replace($payload, ['name' => 'Second archive']))->assertAccepted();
        $this->assertSame(2, $admin->telegramAccounts()->where('method', 'personal')->count());

        $this->actingAs($member)->postJson('/telegram/connections/personal', $payload)->assertAccepted();
        $this->postJson('/telegram/connections/personal', $payload)->assertConflict();
        $this->assertSame(1, $member->telegramAccounts()->where('method', 'personal')->count());
        $otherAdmin = User::factory()->superAdmin()->create();
        $this->actingAs($otherAdmin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->patchJson(route('settings.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'user',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertTrue($admin->fresh()->isSuperAdmin());
        $this->patchJson(route('settings.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'user',
            'personal_telegram_account_limit' => 2,
        ])->assertRedirect();
        $this->assertFalse($admin->fresh()->isSuperAdmin());
        $this->assertSame(2, $admin->fresh()->effectivePersonalTelegramAccountLimit());
        $this->assertSame(2, $admin->personalTelegramAccounts()->count());
    }

    public function test_administrator_cannot_remove_own_account_from_profile(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertAuthenticatedAs($admin);
        $this->assertNull($admin->fresh()->deletion_requested_at);
    }

    public function test_admin_can_remove_empty_connection(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $connection = TelegramConnection::factory()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->deleteJson(route('settings.connections.destroy', $connection))->assertOk();
        $this->assertNull($connection->fresh());
    }
}
