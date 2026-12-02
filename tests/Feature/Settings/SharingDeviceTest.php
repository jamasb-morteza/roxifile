<?php

namespace Tests\Feature\Settings;

use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class SharingDeviceTest extends TestCase
{
    use RefreshDatabase;

    private function key(int $bits = 3072): array
    {
        $private = openssl_pkey_new(['config' => '/dev/null', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
        $pem = openssl_pkey_get_details($private)['key'];
        $public = preg_replace('/-----[^-]+-----|\s+/', '', $pem);

        return [$private, ['name' => 'Test browser', 'public_key' => $public, 'fingerprint' => hash('sha256', base64_decode($public))]];
    }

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

    private function begin(array $payload): array
    {
        return $this->postJson(route('settings.sharing-devices.begin'), $payload)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['challenge_id', 'ciphertext'])->json();
    }

    private function proof(User $user, OpenSSLAsymmetricKey $private, array $payload, array $challenge): array
    {
        $this->assertTrue(openssl_private_decrypt(base64_decode($challenge['ciphertext']), $secret, $private, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'));
        $this->assertSame(32, strlen($secret));
        $message = 'roxifile:device-enrollment:v1:'.$challenge['challenge_id'].':'.$this->scope($user).':'.$payload['fingerprint'];

        return ['challenge_id' => $challenge['challenge_id'], 'proof' => hash_hmac('sha256', $message, $secret)];
    }

    public function test_enrollment_requires_authentication_verified_email_recent_password_and_current_scope(): void
    {
        $this->withoutVite();
        $url = route('settings.sharing-devices.listing');
        $this->getJson($url)->assertUnauthorized()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Cache-Control', 'no-store, private');
        $unverified = User::factory()->unverified()->create();
        $this->authenticate($unverified);
        $this->getJson($url)->assertForbidden();
        $user = User::factory()->create();
        $this->authenticate($user);
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(6)->timestamp]);
        session()->save();
        $this->getJson($url)->assertStatus(423);
        $this->get(route('settings.sharing-devices.index'))->assertRedirect(route('password.confirm'));
        $this->authenticate($user);
        $this->withHeader('X-Roxifile-Sharing-Scope', str_repeat('a', 64))->getJson($url)->assertConflict();
        $this->authenticate($user);
        $this->get(route('settings.sharing-devices.index'))->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'")
            ->assertInertia(fn (Assert $page) => $page->component('settings/SharingDevices')->where('scope', $this->scope($user)));
        $this->getJson($url)->assertOk()->assertExactJson(['devices' => []]);
    }

    public function test_valid_proof_registers_once_and_owner_can_revoke_but_not_reactivate(): void
    {
        $user = User::factory()->create();
        $this->authenticate($user);
        [$private, $payload] = $this->key();
        $challenge = $this->begin([...$payload, 'user_id' => 999, 'private_key' => 'ignored']);
        $proof = $this->proof($user, $private, $payload, $challenge);
        $this->assertDatabaseCount('sharing_devices', 0);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertCreated()->assertExactJson(['registered' => true]);
        $this->assertDatabaseHas('sharing_devices', ['user_id' => $user->id, 'fingerprint' => $payload['fingerprint'], 'public_key' => $payload['public_key'], 'revoked_at' => null]);
        $this->assertDatabaseCount('sharing_device_challenges', 0);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertNotFound();
        $this->getJson(route('settings.sharing-devices.listing'))->assertOk()
            ->assertJsonPath('devices.0.fingerprint', $payload['fingerprint'])
            ->assertJsonMissingPath('devices.0.public_key')
            ->assertJsonMissingPath('devices.0.scope');
        $url = route('settings.sharing-devices.destroy', ['fingerprint' => $payload['fingerprint']]);
        $this->deleteJson($url)->assertOk();
        $revoked = DB::table('sharing_devices')->first()->revoked_at;
        $this->assertNotNull($revoked);
        $this->travel(1)->minutes();
        $this->deleteJson($url)->assertOk();
        $this->assertSame($revoked, DB::table('sharing_devices')->first()->revoked_at);
        $this->postJson(route('settings.sharing-devices.begin'), $payload)->assertConflict();
    }

    public function test_invalid_expired_and_replaced_challenges_do_not_register_devices(): void
    {
        $user = User::factory()->create();
        $this->authenticate($user);
        [$private, $payload] = $this->key();
        $first = $this->begin($payload);
        $second = $this->begin($payload);
        $this->postJson(route('settings.sharing-devices.finish'), $this->proof($user, $private, $payload, $first))->assertNotFound();
        $this->postJson(route('settings.sharing-devices.finish'), ['challenge_id' => $second['challenge_id'], 'proof' => str_repeat('a', 64)])->assertUnprocessable();
        $this->postJson(route('settings.sharing-devices.finish'), $this->proof($user, $private, $payload, $second))->assertNotFound();
        $third = $this->begin($payload);
        $this->travel(6)->minutes();
        $this->authenticate($user);
        $this->postJson(route('settings.sharing-devices.finish'), $this->proof($user, $private, $payload, $third))->assertUnprocessable();
        $this->assertDatabaseCount('sharing_devices', 0);
        $this->assertDatabaseCount('sharing_device_challenges', 0);
    }

    public function test_cross_account_session_binding_and_public_key_validation(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->authenticate($owner);
        [$private, $payload] = $this->key();
        $this->postJson(route('settings.sharing-devices.begin'), [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'public_key', 'fingerprint']);
        $this->postJson(route('settings.sharing-devices.begin'), [...$payload, 'fingerprint' => str_repeat('0', 64)])->assertUnprocessable()->assertJsonValidationErrors('public_key');
        $invalidDer = str_repeat('x', 300);
        $this->postJson(route('settings.sharing-devices.begin'), [...$payload, 'public_key' => base64_encode($invalidDer), 'fingerprint' => hash('sha256', $invalidDer)])->assertUnprocessable()->assertJsonValidationErrors('public_key');
        [, $weak] = $this->key(2048);
        $this->postJson(route('settings.sharing-devices.begin'), $weak)->assertUnprocessable()->assertJsonValidationErrors('public_key');
        $challenge = $this->begin($payload);
        $proof = $this->proof($owner, $private, $payload, $challenge);
        $this->authenticate($other);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertNotFound();
        $this->authenticate($owner);
        $binding = DB::table('sharing_device_challenges')->first()->session_binding;
        DB::table('sharing_device_challenges')->update(['session_binding' => str_repeat('a', 64)]);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertNotFound();
        DB::table('sharing_device_challenges')->update(['session_binding' => $binding]);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertCreated();
        $this->authenticate($other);
        $this->getJson(route('settings.sharing-devices.listing'))->assertExactJson(['devices' => []]);
        $this->deleteJson(route('settings.sharing-devices.destroy', ['fingerprint' => $payload['fingerprint']]))->assertNotFound();
        $this->postJson(route('settings.sharing-devices.begin'), $payload)->assertConflict();
        $this->assertDatabaseHas('sharing_devices', ['user_id' => $owner->id, 'revoked_at' => null]);
    }

    public function test_replacement_key_is_distinct_and_old_key_can_be_revoked(): void
    {
        $user = User::factory()->create();
        $this->authenticate($user);
        [$old, $oldPayload] = $this->key();
        $this->postJson(route('settings.sharing-devices.finish'), $this->proof($user, $old, $oldPayload, $this->begin($oldPayload)))->assertCreated();
        [$new, $newPayload] = $this->key();
        $this->postJson(route('settings.sharing-devices.finish'), $this->proof($user, $new, $newPayload, $this->begin($newPayload)))->assertCreated();
        $this->assertNotSame($oldPayload['fingerprint'], $newPayload['fingerprint']);
        $this->deleteJson(route('settings.sharing-devices.destroy', ['fingerprint' => $oldPayload['fingerprint']]))->assertOk();
        $this->assertDatabaseHas('sharing_devices', ['fingerprint' => $newPayload['fingerprint'], 'revoked_at' => null]);
        $this->assertNotNull(DB::table('sharing_devices')->where('fingerprint', $oldPayload['fingerprint'])->value('revoked_at'));
    }

    public function test_enrollment_proof_is_consumed_if_capacity_changes_after_challenge(): void
    {
        $user = User::factory()->create();
        $this->authenticate($user);
        [$private,$payload] = $this->key();
        $challenge = $this->begin($payload);
        $proof = $this->proof($user, $private, $payload, $challenge);
        for ($i = 0; $i < 10; $i++) {
            DB::table('sharing_devices')->insert(['fingerprint' => hash('sha256', 'fixture-'.$i), 'user_id' => $user->id, 'scope' => $this->scope($user), 'name' => 'Fixture', 'public_key' => $payload['public_key'], 'created_at' => now()]);
        }
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertUnprocessable();
        $this->assertDatabaseCount('sharing_device_challenges', 0);
        DB::table('sharing_devices')->where('fingerprint', hash('sha256', 'fixture-0'))->update(['revoked_at' => now()]);
        $this->postJson(route('settings.sharing-devices.finish'), $proof)->assertNotFound();
    }

    public function test_management_page_failure_is_redacted_even_in_debug_mode(): void
    {
        $this->withoutVite();
        config(['app.debug' => true]);
        $user = User::factory()->create();
        $this->authenticate($user);
        $secret = 'synthetic-sensitive-device-exception';
        Log::shouldReceive('error')->once()->with(
            'Sharing operation failed.', ['exception_type' => \RuntimeException::class],
        );
        $this->mock(ManageSharingDevices::class, function ($mock) use ($secret): void {
            $mock->shouldReceive('scope')->once()->andThrow(new \RuntimeException($secret));
        });
        $this->get('/settings/sharing-devices')->assertStatus(500)
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSeeText('Sharing operation failed.')->assertDontSee($secret);
    }
}
