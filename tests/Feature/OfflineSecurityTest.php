<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_instance_and_account_scope_are_distinct_and_stale_scope_requests_are_rejected(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $service = app(OfflineScope::class);
        $original = $service->forUser($user);
        $this->assertSame($original['instance'], $service->forUser($other)['instance']);
        $this->assertNotSame($original['account'], $service->forUser($other)['account']);
        $this->actingAs($user)->getJson('/offline/scope', ['X-Roxifile-Offline-Scope' => $original['account']])
            ->assertOk()->assertExactJson($original)->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($other)->getJson('/offline/pin-members/favorites/0', ['X-Roxifile-Offline-Scope' => $original['account']])->assertConflict();
        config(['app.offline_instance_id' => 'another-installation']);
        $this->actingAs($user)->getJson('/offline/scope', ['X-Roxifile-Offline-Scope' => $original['account']])->assertConflict();
        $this->assertNotSame($original['instance'], $service->forUser($user)['instance']);
    }

    public function test_recovery_anchor_compare_and_swap_rejects_replay_and_revocation_is_irreversible(): void
    {
        $user = User::factory()->create();
        $identity = app(OfflineScope::class)->forUser($user)['account'];
        $headers = ['X-Roxifile-Offline-Scope' => $identity];
        $path = '/offline/recovery-anchor/'.Str::uuid();
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $this->actingAs($user);
        $this->getJson($path)->assertConflict();
        $this->getJson($path, $headers)->assertOk()->assertExactJson(['digest' => null, 'revoked' => false]);
        $this->putJson($path, ['expected' => null, 'digest' => $a, 'revoke' => false], $headers)->assertOk()->assertExactJson(['digest' => $a, 'revoked' => false]);
        $this->putJson($path, ['expected' => $a, 'digest' => $b, 'revoke' => false], $headers)->assertOk();
        $this->putJson($path, ['expected' => $a, 'digest' => $b, 'revoke' => false], $headers)->assertOk();
        $this->putJson($path, ['expected' => null, 'digest' => $a, 'revoke' => false], $headers)->assertConflict();
        $this->getJson($path, $headers)->assertExactJson(['digest' => $b, 'revoked' => false]);
        $this->putJson($path, ['expected' => $b, 'digest' => $b, 'revoke' => true], $headers)->assertOk();
        $this->putJson($path, ['expected' => $b, 'digest' => $a, 'revoke' => false], $headers)->assertConflict();
        $this->getJson($path, $headers)->assertExactJson(['digest' => $b, 'revoked' => true]);
        $this->assertDatabaseCount('offline_recovery_anchors', 1);
    }

    public function test_anchors_are_owner_scoped_and_unregistered_manifest_can_be_revoked(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $scope = app(OfflineScope::class);
        $headers = ['X-Roxifile-Offline-Scope' => $scope->forUser($user)['account']];
        $path = '/offline/recovery-anchor/'.Str::uuid();
        $digest = str_repeat('c', 64);
        $this->actingAs($user)->putJson($path, ['expected' => null, 'digest' => $digest, 'revoke' => true], $headers)->assertOk();
        $this->actingAs($other)->getJson($path, $headers)->assertConflict();
        $this->getJson($path, ['X-Roxifile-Offline-Scope' => $scope->forUser($other)['account']])->assertOk()->assertExactJson(['digest' => null, 'revoked' => false]);
        $this->actingAs($user)->putJson($path, ['expected' => null, 'digest' => $digest, 'revoke' => false], $headers)->assertConflict();
        $this->putJson($path, ['expected' => [], 'digest' => 'invalid', 'revoke' => false], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('offline_recovery_anchors', 1);
    }

    public function test_guests_cannot_read_recovery_anchors(): void
    {
        $this->getJson('/offline/recovery-anchor/'.Str::uuid())->assertUnauthorized();
    }

    public function test_offline_snapshot_is_owner_scoped_uploaded_only_and_includes_the_stored_checksum(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $file = File::factory()->uploaded()->create(['user_id' => $user->id, 'checksum' => hash('sha256', 'hello')]);
        $pending = File::factory()->create(['user_id' => $user->id]);
        $private = File::factory()->uploaded()->create(['user_id' => $other->id]);
        $this->actingAs($user)->getJson('/files?offline_snapshot=1&file='.$file->id)
            ->assertOk()->assertJsonPath('selected_file.id', $file->id)->assertJsonPath('selected_file.checksum', $file->checksum)
            ->assertJsonMissingPath('files')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/files?offline_snapshot=1&file='.$pending->id)->assertNotFound();
        $this->getJson('/files?offline_snapshot=1&file='.$private->id)->assertNotFound();
    }
}
