<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OfflineStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_open_offline_storage_settings(): void
    {
        $this->get(route('settings.offline-storage.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_regular_user_can_open_device_local_offline_storage_settings(): void
    {
        $user = User::factory()->create();

        $this->withoutVite()
            ->actingAs($user)
            ->get(route('settings.offline-storage.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/OfflineStorage')
                ->where('auth.user.id', $user->id));
    }
}
