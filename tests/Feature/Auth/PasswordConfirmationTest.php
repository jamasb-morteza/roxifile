<?php

namespace Tests\Feature\Auth;

use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('password.confirm'));

        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('auth/ConfirmPassword'),
        );
    }

    public function test_password_confirmation_requires_authentication()
    {
        $response = $this->get(route('password.confirm'));

        $response->assertRedirect(route('login'));
    }

    public function test_password_confirmation_is_rate_limited_per_account(): void
    {
        $this->actingAs(User::factory()->create());
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('password.confirm.store'), ['password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertTooManyRequests();
        $this->actingAs(User::factory()->create())->postJson(route('password.confirm.store'), ['password' => 'password'])->assertCreated();
    }
}
