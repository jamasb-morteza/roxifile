<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\MailSetting;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\AuthenticationMail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_accounts_can_use_private_features_but_sharing_requires_verification(): void
    {
        $this->withoutVite()->actingAs(User::factory()->unverified()->create());
        $this->get('/dashboard')->assertOk();
        $this->get('/settings/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->where('mustVerifyEmail', true));
        foreach (['/workspaces', '/file-requests'] as $path) {
            $this->get($path)->assertRedirect(route('verification.notice'));
            $this->getJson($path)->assertForbidden();
            $this->postJson($path, [])->assertForbidden();
        }
        $this->deleteJson('/file-requests/1')->assertForbidden();
        $this->getJson('/file-requests/1/submissions')->assertForbidden();
        $this->getJson('/workspaces/1')->assertForbidden();
    }

    public function test_administrator_can_verify_email_without_smtp_and_regular_users_cannot(): void
    {
        $member = User::factory()->unverified()->create();
        $admin = User::factory()->superAdmin()->unverified()->create();
        $route = route('settings.users.verify-email', $member);
        $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])->postJson($route)->assertForbidden();
        $this->assertFalse($member->fresh()->hasVerifiedEmail());

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post($route)->assertRedirect();
        $this->assertTrue($member->fresh()->hasVerifiedEmail());
        $this->withoutVite()->actingAs($member->fresh())->get('/workspaces')->assertOk();
        $this->get('/file-requests')->assertOk();
    }

    public function test_smtp_configuration_is_admin_only_and_password_is_encrypted_and_never_returned(): void
    {
        $data = ['host' => 'smtp.example.test', 'port' => 587, 'scheme' => 'smtp', 'username' => 'smtp-user',
            'password' => 'smtp-secret', 'from_address' => 'sender@example.test', 'from_name' => 'RoxiFile'];
        $this->actingAs(User::factory()->create())->putJson('/settings/mail', $data)->assertForbidden();
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get('/settings/mail')->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => time()])->put('/settings/mail', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame('smtp-secret', DB::table('mail_settings')->value('password'));
        $this->assertSame('smtp-secret', MailSetting::query()->findOrFail(1)->password);
        $this->withoutVite()->get('/settings/mail')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('hasPassword', true)->where('settings.host', 'smtp.example.test')->missing('settings.password'));
        $this->put('/settings/mail', [...$data, 'password' => ''])->assertSessionHasNoErrors();
        $this->assertSame('smtp-secret', MailSetting::query()->findOrFail(1)->password);

        $original = config('mail.default');
        app(AuthenticationMail::class)->send(function () {
            $this->assertSame('roxi_smtp', config('mail.default'));
            $this->assertSame('smtp-secret', config('mail.mailers.roxi_smtp.password'));
            $this->assertTrue(config('mail.mailers.roxi_smtp.require_tls'));
        });
        $this->assertSame($original, config('mail.default'));
        $this->assertNull(config('mail.mailers.roxi_smtp'));

        $this->put('/settings/mail', [...$data, 'clear_password' => true])->assertSessionHasNoErrors();
        $this->assertNull(MailSetting::query()->findOrFail(1)->password);
        $this->delete('/settings/mail')->assertRedirect();
        $this->assertDatabaseCount('mail_settings', 0);
    }

    public function test_unconfigured_mail_does_not_claim_verification_was_sent(): void
    {
        config(['mail.default' => 'log']);
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->withoutVite()->actingAs($user)->get(route('verification.notice'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('mailAvailable', false));
        $this->postJson(route('verification.send'))->assertUnprocessable()->assertJsonValidationErrors('email');
        Notification::assertNothingSent();
    }

    public function test_verification_notifications_are_dispatched_when_mail_is_available(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
        Notification::assertSentTo($user, VerifyEmail::class);
    }
}
