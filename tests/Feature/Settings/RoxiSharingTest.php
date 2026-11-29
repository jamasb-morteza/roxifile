<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\EnsureRoxiAccount;
use App\Domains\Telegram\Jobs\ProvisionInviteConnection;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RoxiSharingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_control_new_shared_connections_without_removing_existing_ones(): void
    {
        Queue::fake();
        $admin = User::factory()->superAdmin()->create();
        $member = User::factory()->create();
        $account = app(EnsureRoxiAccount::class)();
        $existing = TelegramConnection::factory()->connected()->create([
            'user_id' => $member->id,
            'method' => 'invite',
            'telegram_account_id' => $account->id,
        ]);

        $this->withoutVite()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->putJson(route('settings.connections.roxi-sharing'), ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->where('roxi_sharing_enabled', false));
        $this->actingAs($member)->get(route('telegram.connections'))->assertInertia(fn (Assert $page) => $page
            ->where('roxi_sharing_available', false));
        $this->postJson('/telegram/connections/roxi', ['name' => 'Blocked'])->assertForbidden();
        $this->postJson('/telegram/connections/invite', ['name' => 'Blocked', 'target' => '@Target_User'])->assertForbidden();
        $this->assertSame('connected', $existing->fresh()->status->value);
        Queue::assertNotPushed(ProvisionInviteConnection::class);

        $this->actingAs($admin)->postJson('/telegram/connections/invite', ['name' => 'Admin storage', 'target' => '@Admin_Target'])->assertCreated();
        $this->putJson(route('settings.connections.roxi-sharing'), ['enabled' => true])->assertOk();
        $this->actingAs($member)->postJson('/telegram/connections/invite', ['name' => 'Member storage', 'target' => '@Member_Target'])->assertCreated();
    }

    public function test_sharing_requires_admin_and_password_confirmation(): void
    {
        $route = route('settings.connections.roxi-sharing');
        $this->putJson($route, ['enabled' => false])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->putJson($route, ['enabled' => false])->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->putJson($route, ['enabled' => false])->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->putJson($route, [])->assertUnprocessable();
    }

    public function test_admin_can_open_roxi_sign_in_from_connections(): void
    {
        $this->withoutVite()->actingAs(User::factory()->superAdmin()->create())
            ->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('telegram.roxi.confirm', ['from' => 'connections']))
            ->assertRedirect(route('settings.connections.index'));
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->component('settings/Connections')
            ->where('roxi_login_open', true)
            ->where('roxi_signed_in', false));
        $this->get(route('settings.connections.index'))->assertInertia(fn (Assert $page) => $page
            ->where('roxi_login_open', false));
    }
}
