<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SharingContactTest extends TestCase
{
    use RefreshDatabase;

    private function scope(User $user): string
    {
        return app(OfflineScope::class)->forUser($user)['account'];
    }

    private function authenticate(User $user): void
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->withHeader('X-Roxifile-Sharing-Scope', $this->scope($user))
            ->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        session()->save();
    }

    private function device(User $user, string $fingerprint): void
    {
        // Enrollment cryptography is exercised by SharingDeviceTest. Only the registry is used here.
        DB::table('sharing_devices')->insert([
            'fingerprint' => $fingerprint,
            'user_id' => $user->id,
            'scope' => $this->scope($user),
            'name' => 'Test device',
            'public_key' => 'not-returned',
            'created_at' => now(),
        ]);
    }

    private function payload(User $user, string $fingerprint, string $digest): array
    {
        return ['recipient_id' => $user->id, 'fingerprint' => $fingerprint, 'digest' => $digest];
    }

    public function test_contacts_require_verified_account_recent_confirmation_and_matching_scope(): void
    {
        $this->withoutVite();
        $url = route('settings.trusted-recipients.inventory');
        $this->getJson($url)->assertUnauthorized();
        $unverified = User::factory()->unverified()->create();
        $this->authenticate($unverified);
        $this->getJson($url)->assertForbidden();
        $user = User::factory()->create();
        $this->authenticate($user);
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(6)->timestamp]);
        session()->save();
        $this->getJson($url)->assertStatus(423);
        $this->authenticate($user);
        $this->withHeader('X-Roxifile-Sharing-Scope', str_repeat('a', 64))->getJson($url)->assertConflict();
        $this->authenticate($user);
        $this->get(route('settings.trusted-recipients.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('settings/TrustedRecipients')->where('scope', $this->scope($user))->where('userId', $user->id));
        $this->getJson($url)->assertOk()->assertExactJson(['devices' => []]);
        $this->putJson(route('settings.trusted-recipients.change'), [])->assertUnprocessable()->assertJsonValidationErrors(['fingerprint', 'expected', 'digest']);
        $this->postJson(route('settings.trusted-recipients.status'), [])->assertUnprocessable()->assertJsonValidationErrors(['recipient_id', 'fingerprint', 'digest']);
    }

    public function test_exact_card_opt_in_and_cross_account_status_exposes_no_key_material(): void
    {
        $owner = User::factory()->create();
        $contact = User::factory()->create();
        $fingerprint = str_repeat('a', 64);
        $digest = str_repeat('b', 64);
        $this->device($owner, $fingerprint);
        $this->authenticate($contact);
        $status = route('settings.trusted-recipients.status');
        $change = route('settings.trusted-recipients.change');
        $this->postJson($status, $this->payload($owner, $fingerprint, $digest))->assertExactJson(['active' => false]);
        $this->putJson($change, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $digest])->assertNotFound();
        $this->authenticate($owner);
        $this->putJson($change, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $digest, 'user_id' => $contact->id])->assertOk();
        $this->assertDatabaseHas('sharing_contact_cards', ['fingerprint' => $fingerprint, 'digest' => $digest, 'revoked_at' => null]);
        $this->getJson(route('settings.trusted-recipients.inventory'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('devices.0.contact_digest', $digest)->assertJsonMissingPath('devices.0.public_key');
        $this->authenticate($contact);
        $this->getJson(route('settings.trusted-recipients.inventory'))->assertExactJson(['devices' => []]);
        $this->postJson($status, $this->payload($owner, $fingerprint, $digest))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['active' => true]);
        foreach ([
            $this->payload($owner, $fingerprint, str_repeat('c', 64)),
            $this->payload($contact, $fingerprint, $digest),
            $this->payload($owner, str_repeat('d', 64), $digest),
        ] as $wrong) {
            $this->postJson($status, $wrong)->assertExactJson(['active' => false]);
        }
        $owner->forceFill(['email_verified_at' => null])->save();
        $this->postJson($status, $this->payload($owner, $fingerprint, $digest))->assertExactJson(['active' => false]);
        $owner->forceFill(['email_verified_at' => now()])->save();
        DB::table('sharing_devices')->where('fingerprint', $fingerprint)->update(['scope' => str_repeat('f', 64)]);
        $this->postJson($status, $this->payload($owner, $fingerprint, $digest))->assertExactJson(['active' => false]);
    }

    public function test_rotation_and_disable_are_atomic_and_retired_cards_cannot_be_reactivated(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $fingerprint = str_repeat('a', 64);
        $first = str_repeat('b', 64);
        $second = str_repeat('c', 64);
        $this->device($owner, $fingerprint);
        $this->device($other, str_repeat('d', 64));
        $this->authenticate($owner);
        $url = route('settings.trusted-recipients.change');
        $status = route('settings.trusted-recipients.status');
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $first])->assertOk();
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $second])->assertConflict();
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => $first, 'digest' => $second])->assertOk();
        $this->postJson($status, $this->payload($owner, $fingerprint, $first))->assertExactJson(['active' => false]);
        $this->postJson($status, $this->payload($owner, $fingerprint, $second))->assertExactJson(['active' => true]);
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => $second, 'digest' => $first])->assertConflict();
        $this->authenticate($other);
        $this->putJson($url, ['fingerprint' => str_repeat('d', 64), 'expected' => null, 'digest' => $second])->assertConflict();
        $this->authenticate($owner);
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => $second, 'digest' => null])->assertOk();
        $this->postJson($status, $this->payload($owner, $fingerprint, $second))->assertExactJson(['active' => false]);
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $second])->assertConflict();
        $third = str_repeat('e', 64);
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => null, 'digest' => $third])->assertOk();
        $this->deleteJson(route('settings.sharing-devices.destroy', ['fingerprint' => $fingerprint]))->assertOk();
        $this->postJson($status, $this->payload($owner, $fingerprint, $third))->assertExactJson(['active' => false]);
        $this->putJson($url, ['fingerprint' => $fingerprint, 'expected' => $third, 'digest' => null])->assertConflict();
    }
}
