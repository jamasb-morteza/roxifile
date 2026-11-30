<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EncryptedSharingDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_requires_login_and_never_enables_live_grants(): void
    {
        $this->withoutVite();
        $this->get('/settings/encrypted-sharing-demo')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        $this->get('/settings/encrypted-sharing-demo')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('settings/EncryptedSharingDemo'));
        $this->getJson('/encrypted-grants')->assertNotFound();
        $this->assertDatabaseCount('encrypted_file_grants', 0);
        $this->assertDatabaseCount('sharing_devices', 0);
        $this->assertDatabaseCount('sharing_contact_cards', 0);
    }
}
