<?php

namespace Tests\Feature;

use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DocumentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_the_internal_documentation(): void
    {
        $this->get(route('documentation'))->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_read_both_rendered_guides(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create())
            ->get(route('documentation'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Documentation')
                ->where('guides.en', fn (string $html) => str_contains($html, '<h1>RoxiFile user guide</h1>')
                    && str_contains($html, '<h2>4. Secure sharing</h2>')
                    && str_contains($html, '<table>'))
                ->where('guides.fa', fn (string $html) => str_contains($html, '<h1>راهنمای کاربری RoxiFile</h1>')
                    && str_contains($html, '<h2>۴. اشتراک‌گذاری امن</h2>')
                    && str_contains($html, '<table>'))
                ->etc());
    }
}
