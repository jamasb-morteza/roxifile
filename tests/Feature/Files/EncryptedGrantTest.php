<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\ManageEncryptedGrants;
use App\Domains\Files\Actions\MoveDirectory;
use App\Domains\Files\Actions\MoveFile;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Media\Actions\ManageMediaLibrary;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class EncryptedGrantTest extends TestCase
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

    private function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function spki(OpenSSLAsymmetricKey $key): string
    {
        return base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']));
    }

    private function sign(string $type, array $payload, OpenSSLAsymmetricKey $key): string
    {
        $input = $this->b64(json_encode(['alg' => 'ES256', 'typ' => $type], JSON_UNESCAPED_SLASHES)).'.'.$this->b64(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $this->assertTrue(openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256));
        // OpenSSL produces a DER sequence of two positive INTEGERs; JWS uses fixed R||S.
        $offset = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(2, ord($der[$offset++]));
            $length = ord($der[$offset++]);
            $raw .= str_pad(ltrim(substr($der, $offset, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += $length;
        }
        $this->assertSame(64, strlen($raw));

        return $input.'.'.$this->b64($raw);
    }

    private function card(User $user): array
    {
        $rsa = openssl_pkey_new(['config' => '/dev/null', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        $ec = openssl_pkey_new(['config' => '/dev/null', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $rsaDer = $this->spki($rsa);
        $fingerprint = hash('sha256', $rsaDer);
        $payload = ['roxifile:contact-card:experimental:1', app(OfflineScope::class)->forUser($user)['instance'], $user->id, $fingerprint, $this->b64($rsaDer), $this->b64($this->spki($ec)), $this->b64(random_bytes(32))];
        $digest = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES));
        $jws = $this->sign('roxifile-contact-card+jws', $payload, $ec);
        DB::table('sharing_devices')->insert([
            'fingerprint' => $fingerprint, 'user_id' => $user->id, 'scope' => $this->scope($user),
            'name' => 'Fixture', 'public_key' => base64_encode($rsaDer), 'created_at' => now(),
        ]);
        DB::table('sharing_contact_cards')->insert(['digest' => $digest, 'fingerprint' => $fingerprint, 'created_at' => now()]);

        return compact('rsa', 'ec', 'digest', 'jws', 'fingerprint');
    }

    private function fixture(): array
    {
        config(['encrypted-sharing.test_candidate' => true]);
        Queue::fake([TelegramOperationJob::class]);
        $owner = User::factory()->create();
        $recipient = User::factory()->create();
        $other = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents_and_metadata']);
        $directory = Directory::factory()->create(['user_id' => $owner->id]);
        // Synthetic public ROXIF001 header and ciphertext bytes. Authentication of
        // actual AES-GCM ciphertext is covered by the existing Web Crypto tests.
        $header = 'ROXIF001'.random_bytes(32).pack('JJNN', 7, $connection->id, 1048576, 0);
        $bytes = $header.random_bytes(23);
        $file = File::factory()->uploaded()->create([
            'user_id' => $owner->id, 'telegram_connection_id' => $connection->id,
            'telegram_account_id' => $connection->telegram_account_id, 'telegram_chat_id' => $connection->chat_id, 'directory_id' => $directory->id,
            'encryption_header' => base64_encode($header), 'size' => strlen($bytes),
            'checksum' => hash('sha256', $bytes), 'name' => 'private-secret-name',
        ]);
        $sender = $this->card($owner);
        $receiver = $this->card($recipient);
        $id = (string) Str::uuid();
        $envelope = $this->sign('roxifile-file-key+jws', [
            'roxifile:file-key-distribution:experimental:1', app(OfflineScope::class)->forUser($owner)['instance'], $id,
            $owner->id, $connection->id, $file->id, $recipient->id, $receiver['fingerprint'], $file->encryption_header,
            $sender['digest'], $receiver['digest'], 1, 'RSA-OAEP-256', base64_encode(random_bytes(384)),
        ], $sender['ec']);
        $payload = [
            'id' => $id, 'file_id' => $file->id, 'recipient_id' => $recipient->id,
            'sender_card' => $sender['jws'], 'recipient_card' => $receiver['jws'],
            'sender_digest' => $sender['digest'], 'recipient_digest' => $receiver['digest'],
            'signed_envelope' => $envelope, 'expires_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'download_limit' => 1,
        ];

        $payload['metadata_sidecar'] = null;
        $payload['presentation_manifest'] = $this->manifest($payload, $file, $sender['ec']);

        return compact('owner', 'recipient', 'other', 'file', 'directory', 'connection', 'sender', 'receiver', 'id', 'bytes', 'payload', 'envelope');
    }

    private function manifest(array $payload, File $file, OpenSSLAsymmetricKey $key): string
    {
        $sidecar = $payload['metadata_sidecar'];

        return $this->sign('roxifile-grant-presentation+jws', [
            isset($payload['collection_context']) ? 'roxifile:grant-presentation:experimental:2' : 'roxifile:grant-presentation:experimental:1', app(OfflineScope::class)->forUser(User::findOrFail($file->user_id))['instance'],
            $payload['id'], $file->user_id, $file->telegram_connection_id, $file->id, $payload['recipient_id'],
            json_decode(base64_decode(strtr(explode('.', $payload['recipient_card'])[1], '-_', '+/')), true)[3],
            $file->encryption_header, $payload['sender_digest'], $payload['recipient_digest'],
            $file->size, $file->checksum, $payload['expires_at'], $payload['download_limit'], hash('sha256', $payload['signed_envelope']),
            $sidecar === null ? null : [$sidecar['header'], hash('sha256', base64_decode($sidecar['ciphertext'])), hash('sha256', $sidecar['signed_envelope'])],
            ...(isset($payload['collection_context']) ? [$payload['collection_context']] : []),
        ], $key);
    }

    private function createGrant(array $fixture): void
    {
        $this->authenticate($fixture['owner']);
        $this->postJson('/encrypted-grants', $fixture['payload'])->assertCreated()->assertExactJson(['id' => $fixture['id']]);
    }

    private function path(array $fixture, string $kind, string $operation): string
    {
        return '/encrypted-grants/'.$fixture['id'].'/'.$kind.'/'.$operation;
    }

    private function proof(array $fixture, string $operation): array
    {
        $challenge = $this->postJson($this->path($fixture, 'challenge', $operation))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertTrue(openssl_private_decrypt(base64_decode($challenge['ciphertext']), $secret, $fixture['receiver']['rsa'], OPENSSL_PKCS1_OAEP_PADDING, 'sha256'));
        $message = 'roxifile:encrypted-grant-proof:v1:'.$fixture['id'].':'.$challenge['challenge_id'].':'.$operation.':'.$this->scope($fixture['recipient']).':'.$fixture['receiver']['fingerprint'];

        return ['challenge_id' => $challenge['challenge_id'], 'proof' => hash_hmac('sha256', $message, $secret)];
    }

    private function prepared(array $fixture, ?string $bytes = null): void
    {
        $path = 'telegram-download/grant-fixture-'.$fixture['file']->id;
        Storage::disk('local')->put($path, $bytes ?? $fixture['bytes']);
        FileOperation::factory()->create([
            'user_id' => $fixture['owner']->id, 'file_id' => $fixture['file']->id,
            'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => $path, 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);
    }

    public function test_review_candidate_is_disabled_by_default_and_requires_verified_recent_account(): void
    {
        $owner = User::factory()->create();
        $this->authenticate($owner);
        $this->getJson('/encrypted-grants')->assertNotFound();
        $this->postJson('/encrypted-grants', [])->assertNotFound();
        config(['encrypted-sharing.test_candidate' => true]);
        $this->getJson('/encrypted-grants')->assertOk()->assertJsonPath('data', []);
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(6)->timestamp]);
        session()->save();
        $this->getJson('/encrypted-grants')->assertStatus(423);
        $this->authenticate(User::factory()->unverified()->create());
        $this->getJson('/encrypted-grants')->assertForbidden();
        $this->authenticate($owner);
        $this->withHeader('X-Roxifile-Sharing-Scope', str_repeat('0', 64))->getJson('/encrypted-grants')->assertConflict();
        $this->assertDatabaseCount('encrypted_file_grants', 0);
    }

    public function test_signed_immutable_grants_reject_tampering_foreign_sources_and_duplicate_ids(): void
    {
        $f = $this->fixture();
        $this->authenticate($f['other']);
        $this->postJson('/encrypted-grants', $f['payload'])->assertNotFound();
        $this->authenticate($f['owner']);
        $this->postJson('/encrypted-grants', [])->assertUnprocessable();
        $bad = $f['payload'];
        $parts = explode('.', $bad['signed_envelope']);
        $raw = base64_decode(strtr($parts[2], '-_', '+/'));
        $raw[0] = chr(ord($raw[0]) ^ 1);
        $parts[2] = $this->b64($raw);
        $bad['signed_envelope'] = implode('.', $parts);
        $this->postJson('/encrypted-grants', $bad)->assertUnprocessable()->assertJsonValidationErrors('signed_envelope');
        $this->postJson('/encrypted-grants', [...$f['payload'], 'id' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson('/encrypted-grants', [...$f['payload'], 'recipient_digest' => str_repeat('f', 64)])->assertUnprocessable();
        $this->assertDatabaseCount('encrypted_file_grants', 0);
        $this->createGrant($f);
        $this->postJson('/encrypted-grants', $f['payload'])->assertConflict();
        $this->getJson('/encrypted-grants')->assertOk()->assertJsonPath('data.0.id', $f['id'])
            ->assertJsonMissingPath('data.0.signed_envelope')->assertJsonMissingPath('data.0.snapshot');
        $this->assertDatabaseCount('encrypted_file_grants', 1);
    }

    public function test_every_transfer_requires_the_correct_recipient_device_and_one_time_operation_proof(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        foreach ([$f['other'], $f['owner']] as $user) {
            $this->authenticate($user);
            $this->postJson($this->path($f, 'challenge', 'key'))->assertNotFound();
            $this->postJson($this->path($f, 'access', 'download'), ['challenge_id' => (string) Str::uuid(), 'proof' => str_repeat('a', 64)])->assertNotFound();
        }
        $this->authenticate($f['recipient']);
        $this->deleteJson('/encrypted-grants/'.$f['id'])->assertNotFound();
        $this->getJson('/encrypted-grants')->assertJsonPath('data', []);
        $proof = $this->proof($f, 'key');
        $this->postJson($this->path($f, 'access', 'download'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'access', 'key'), [...$proof, 'proof' => str_repeat('0', 64)])->assertUnprocessable();
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $proof = $this->proof($f, 'key');
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertOk()->assertExactJson([
            'signed_envelope' => $f['envelope'], 'size' => $f['file']->size, 'checksum' => $f['file']->checksum, 'presentation_manifest' => $f['payload']['presentation_manifest'], 'metadata_sidecar' => null,
        ]);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'access', 'prepare'), $this->proof($f, 'prepare'))->assertAccepted()->assertExactJson(['accepted' => true]);
        $this->assertDatabaseHas('file_operations', ['file_id' => $f['file']->id, 'user_id' => $f['owner']->id, 'operation' => 'download']);
        $this->postJson($this->path($f, 'access', 'status'), $this->proof($f, 'status'))->assertOk()->assertJsonPath('ready', false);
        $this->prepared($f);
        $this->postJson($this->path($f, 'access', 'status'), $this->proof($f, 'status'))->assertOk()->assertExactJson(['ready' => true, 'status' => 'completed']);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'download_count' => 0]);
        $response = $this->postJson($this->path($f, 'access', 'download'), $this->proof($f, 'download'))
            ->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="encrypted.roxi"')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Accept-Ranges', 'none');
        $this->assertSame($f['bytes'], $response->streamedContent());
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'download_count' => 1]);
        $this->postJson($this->path($f, 'challenge', 'download'))->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'key'))->assertNotFound();
        $this->assertDatabaseHas('encrypted_grant_events', ['grant_id' => $f['id'], 'actor_id' => $f['recipient']->id, 'event' => 'download_started']);
        $this->assertStringNotContainsString($f['envelope'], json_encode(DB::table('encrypted_grant_events')->get()));
    }

    public function test_expired_challenges_session_changes_corrupt_bytes_and_revoked_contacts_fail_closed(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $binding = DB::table('encrypted_grant_challenges')->where('id', $proof['challenge_id'])->value('session_binding');
        DB::table('encrypted_grant_challenges')->where('id', $proof['challenge_id'])->update(['session_binding' => str_repeat('a', 64)]);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        DB::table('encrypted_grant_challenges')->where('id', $proof['challenge_id'])->update(['session_binding' => $binding]);
        $this->travel(3)->minutes();
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertUnprocessable();
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $damaged = $f['bytes'];
        $damaged[70] = chr(ord($damaged[70]) ^ 1);
        $this->prepared($f, $damaged);
        $this->postJson($this->path($f, 'access', 'download'), $this->proof($f, 'download'))->assertConflict();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'download_count' => 0]);
        $proof = $this->proof($f, 'key');
        DB::table('sharing_contact_cards')->where('digest', $f['sender']['digest'])->update(['revoked_at' => now()]);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'prepare'))->assertNotFound();
    }

    public function test_snapshot_expiry_revoke_and_trash_restore_do_not_allow_later_access(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $oldMessage = $f['file']->telegram_message_id;
        $f['file']->update(['telegram_message_id' => $oldMessage + 1]);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $f['file']->update(['telegram_message_id' => $oldMessage]);
        $this->authenticate($f['owner']);
        $this->deleteJson('/files/'.$f['file']->id)->assertSuccessful();
        $this->postJson('/files/'.$f['file']->id.'/restore')->assertSuccessful();
        $this->assertNotNull(DB::table('encrypted_file_grants')->where('id', $f['id'])->value('revoked_at'));
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '']);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'challenge', 'key'))->assertNotFound();
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-grants/'.$f['id'])->assertNoContent();
        $this->assertDatabaseHas('encrypted_grant_events', ['grant_id' => $f['id'], 'event' => 'source_deleted']);
    }

    public function test_owner_revocation_and_grant_expiry_are_checked_after_challenge_issuance(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        DB::table('encrypted_file_grants')->where('id', $f['id'])->update(['expires_at' => now()->subSecond()]);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        DB::table('encrypted_file_grants')->where('id', $f['id'])->update(['expires_at' => now()->addHour()]);
        $proof = $this->proof($f, 'key');
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-grants/'.$f['id'])->assertNoContent();
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '']);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
    }

    public function test_folder_trash_retires_grant_and_restore_does_not_revive_it(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $this->authenticate($f['owner']);
        $this->deleteJson('/directories/'.$f['directory']->id)->assertSuccessful();
        $this->postJson('/directories/'.$f['directory']->id.'/restore')->assertSuccessful();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '']);
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'prepare'))->assertNotFound();
    }

    public function test_recipient_device_revocation_and_connection_change_block_delivery(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $f['connection']->update(['status' => 'disconnected']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $f['connection']->update(['status' => 'connected']);
        $this->deleteJson('/settings/sharing-devices/'.$f['receiver']['fingerprint'])->assertOk();
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'download'))->assertNotFound();
        $this->authenticate($f['owner']);
        $this->postJson('/encrypted-grants', $f['payload'])->assertNotFound();
    }

    public function test_device_revocation_erases_delivery_material_and_proofs_even_when_candidate_is_disabled(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $unrelated = $this->fixture();
        $this->createGrant($unrelated);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data.0.id', $f['id']);
        $url = '/settings/sharing-devices/'.$f['receiver']['fingerprint'];
        $this->authenticate($f['other']);
        $this->deleteJson($url)->assertNotFound();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null]);
        config(['encrypted-sharing.test_candidate' => false]);
        $this->authenticate($f['recipient']);
        $this->deleteJson($url)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null]);
        $this->assertNotNull(DB::table('encrypted_file_grants')->where('id', $f['id'])->value('revoked_at'));
        $this->assertDatabaseMissing('encrypted_grant_challenges', ['id' => $proof['challenge_id']]);
        $this->assertNotNull(DB::table('sharing_contact_cards')->where('digest', $f['receiver']['digest'])->value('revoked_at'));
        $this->assertSame(1, DB::table('encrypted_grant_events')->where('grant_id', $f['id'])->where('event', 'device_revoked')->count());
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $unrelated['id'], 'revoked_at' => null, 'signed_envelope' => $unrelated['envelope']]);
        config(['encrypted-sharing.test_candidate' => true]);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
    }

    public function test_contact_rotation_retires_old_grant_atomically_and_failed_rotation_preserves_delivery(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $this->authenticate($f['owner']);
        $url = '/settings/trusted-recipients/card';
        $replacement = str_repeat('e', 64);
        $payload = ['fingerprint' => $f['sender']['fingerprint'], 'expected' => $f['sender']['digest'], 'digest' => $replacement];
        // An existing digest belongs to the recipient, so rotation must fail
        // without retiring the sender's active card or grant.
        $this->putJson($url, [...$payload, 'digest' => $f['receiver']['digest']])->assertConflict();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null, 'signed_envelope' => $f['envelope']]);
        $this->assertDatabaseHas('encrypted_grant_challenges', ['id' => $proof['challenge_id']]);
        $this->putJson($url, $payload)->assertOk();
        $this->putJson($url, $payload)->assertOk();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null]);
        $this->assertNotNull(DB::table('encrypted_file_grants')->where('id', $f['id'])->value('revoked_at'));
        $this->assertDatabaseMissing('encrypted_grant_challenges', ['id' => $proof['challenge_id']]);
        $this->assertSame(1, DB::table('encrypted_grant_events')->where('grant_id', $f['id'])->where('event', 'contact_retired')->count());
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
    }

    public function test_received_inventory_hides_legacy_inactive_cards_devices_and_unverified_owners(): void
    {
        $f = $this->fixture();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data.0.id', $f['id']);
        foreach ([['sharing_contact_cards', 'digest', $f['sender']['digest']],
            ['sharing_contact_cards', 'digest', $f['receiver']['digest']],
            ['sharing_devices', 'fingerprint', $f['sender']['fingerprint']],
            ['sharing_devices', 'fingerprint', $f['receiver']['fingerprint']]] as [$table, $column, $value]) {
            $row = DB::table($table)->where($column, $value);
            $row->update(['revoked_at' => now()]);
            $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
            $row->update(['revoked_at' => null]);
        }
        $f['owner']->forceFill(['email_verified_at' => null])->save();
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
    }

    public function test_signed_manifest_binds_policy_and_metadata_and_received_inventory_is_scoped(): void
    {
        $f = $this->fixture();
        $p = $f['payload'];
        $this->authenticate($f['owner']);
        $this->postJson('/encrypted-grants', [...$p, 'download_limit' => 2])->assertUnprocessable();
        $this->postJson('/encrypted-grants', [...$p, 'expires_at' => now()->addHours(2)->utc()->format('Y-m-d\TH:i:s\Z')])->assertUnprocessable();
        $this->postJson('/encrypted-grants', [...$p, 'metadata_sidecar' => []])->assertUnprocessable();
        $header = 'ROXIF001'.random_bytes(32).pack('JJNN', 5, $f['connection']->id, 1048576, 0);
        $ciphertext = $header.random_bytes(21);
        $sidecarHeader = base64_encode($header);
        $sidecarEnvelope = $this->sign('roxifile-file-key+jws', [
            'roxifile:file-key-distribution:experimental:1', app(OfflineScope::class)->forUser($f['owner'])['instance'], $f['id'],
            $f['owner']->id, $f['connection']->id, $f['file']->id, $f['recipient']->id,
            $f['receiver']['fingerprint'], $sidecarHeader, $f['sender']['digest'], $f['receiver']['digest'], 1, 'RSA-OAEP-256', base64_encode(random_bytes(384)),
        ], $f['sender']['ec']);
        $p['metadata_sidecar'] = ['header' => $sidecarHeader, 'ciphertext' => base64_encode($ciphertext), 'signed_envelope' => $sidecarEnvelope];
        $this->postJson('/encrypted-grants', $p)->assertUnprocessable();
        $p['presentation_manifest'] = $this->manifest($p, $f['file'], $f['sender']['ec']);
        $this->postJson('/encrypted-grants', [...$p, 'metadata_sidecar' => null])->assertUnprocessable();
        $changed = $p;
        $changed['metadata_sidecar']['ciphertext'] = base64_encode($header.random_bytes(21));
        $this->postJson('/encrypted-grants', $changed)->assertUnprocessable();
        $this->postJson('/encrypted-grants', $p)->assertCreated();
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->authenticate($f['other']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertOk()->assertJsonPath('data.0.id', $f['id'])
            ->assertJsonMissingPath('data.0.signed_envelope')->assertJsonMissingPath('data.0.metadata_sidecar')->assertJsonMissingPath('data.0.presentation_manifest');
        $this->postJson($this->path($f, 'access', 'key'), $this->proof($f, 'key'))->assertOk()
            ->assertJsonPath('presentation_manifest', $p['presentation_manifest'])->assertJsonPath('metadata_sidecar.ciphertext', $p['metadata_sidecar']['ciphertext']);
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-grants/'.$f['id'])->assertNoContent();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'presentation_manifest' => null, 'metadata_sidecar' => null]);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
    }

    public function test_candidate_page_source_and_protected_copy_are_isolated_and_owner_scoped(): void
    {
        $f = $this->fixture();
        $this->withoutVite();
        $f['connection']->update(['vault_envelope' => ['fixture' => 'owner-only']]);
        $destination = TelegramConnection::factory()->connected()->create([
            'user_id' => $f['recipient']->id, 'encryption_mode' => 'contents_and_metadata',
            'vault_envelope' => ['fixture' => 'recipient-only'],
        ]);
        $this->authenticate($f['owner']);
        $this->get('/encrypted-grants/manage')->assertOk()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'")->assertInertia(fn ($page) => $page->component('settings/EncryptedGrantCandidate'));
        $this->getJson('/encrypted-grants/source/'.$f['file']->id)->assertOk()->assertJsonPath('vault_envelope.fixture', 'owner-only')->assertJsonPath('name', null);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/source/'.$f['file']->id)->assertNotFound();
        $this->getJson('/encrypted-grants/destinations')->assertOk()->assertJsonCount(1, 'connections')->assertJsonPath('connections.0.id', $destination->id);
        $this->getJson('/encrypted-grants/destinations')->assertJsonMissing(['fixture' => 'owner-only']);
        $name = (string) Str::uuid();
        $bytes = 'ROXIF001'.random_bytes(32).pack('JJNN', 5, $destination->id, 1048576, 0).random_bytes(21);
        $meta = ['version' => 1, 'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(32))];
        $upload = fn (int $connectionId, string $content) => $this->post('/encrypted-grants/library-copy', [
            'file' => UploadedFile::fake()->createWithContent($name, $content),
            'connection_id' => $connectionId, 'encrypted' => '1', 'protected_metadata' => $meta,
        ], ['Accept' => 'application/json']);
        $upload($f['connection']->id, $bytes)->assertForbidden();
        $upload($destination->id, 'plaintext')->assertUnprocessable();
        $response = $upload($destination->id, $bytes)->assertAccepted();
        $copy = File::query()->findOrFail($response->json('file_id'));
        $this->assertSame($f['recipient']->id, $copy->user_id);
        $this->assertSame($name, $copy->original_name);
        $this->assertSame($meta, $copy->metadata['protected_metadata']);
        $this->assertSame(hash('sha256', $bytes), $copy->checksum);
        config(['encrypted-sharing.test_candidate' => false]);
        $this->get('/encrypted-grants/manage')->assertNotFound()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/encrypted-grants/received')->assertNotFound();
        $this->getJson('/encrypted-grants/destinations')->assertNotFound();
        $upload($destination->id, $bytes)->assertNotFound();
    }

    private function collection(array $f, string $kind): array
    {
        $this->authenticate($f['owner']);
        $id = $this->postJson('/encrypted-collections', ['kind' => $kind, 'label' => 'Shared test', 'root_id' => $kind === 'playlist' ? null : $f['directory']->id])->assertCreated()->json('id');
        $member = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['recipient']->id, 'role' => 'reader'])->assertCreated()->json('id');
        $details = $this->getJson('/encrypted-collections/'.$id)->assertOk()->json();

        return [$id, $member, $details['member_id']];
    }

    public function test_folder_grant_requires_explicit_entry_and_exact_membership_generation(): void
    {
        $f = $this->fixture();
        [$id, $member, $sender] = $this->collection($f, 'folder');
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertNotFound();
        $this->authenticate($f['other']);
        $this->getJson('/encrypted-collections/'.$id)->assertNotFound();
        $this->authenticate($f['owner']);
        $outside = Directory::factory()->forUser($f['owner'])->create();
        $otherFile = File::factory()->uploaded()->create(['user_id' => $f['owner']->id, 'directory_id' => $outside->id, 'telegram_connection_id' => $f['connection']->id, 'encryption_header' => $f['file']->encryption_header]);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $otherFile->id])->assertNotFound();
        $child = Directory::factory()->forParent($f['directory'])->create();
        $f['file']->update(['directory_id' => $child->id]);
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $this->postJson('/encrypted-grants', $f['payload'])->assertUnprocessable(); // v1 cannot be attached to a collection
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $f['file'], $f['sender']['ec']);
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-collections/'.$id)->assertJsonPath('entries.0.file_id', null)->assertJsonPath('root_id', null);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data.0.collection_context', [$id, $entry, $sender, $member]);
        $this->getJson('/encrypted-grants/received?collection='.$id.'&entry='.$entry)->assertJsonCount(1, 'data')->assertJsonPath('data.0.collection_position', 1);
        $this->getJson('/encrypted-grants/received?collection='.(string) Str::uuid())->assertJsonPath('data', []);
        $this->getJson('/encrypted-grants/received?entry='.$entry)->assertUnprocessable();

        $proof = $this->proof($f, 'key');
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-collections/'.$id.'/member/'.$member)->assertNoContent();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null]);
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $this->assertDatabaseHas('encrypted_grant_events', ['grant_id' => $f['id'], 'event' => 'collection_retired']);

        $replacement = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['recipient']->id, 'role' => 'reader'])->assertCreated()->json('id');
        $this->assertNotSame($member, $replacement);
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'download'))->assertNotFound();
    }

    public function test_workspace_source_ancestry_and_entry_removal_are_checked_for_every_operation(): void
    {
        $f = $this->fixture();
        [$id,$member,$sender] = $this->collection($f, 'workspace');
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $f['file'], $f['sender']['ec']);
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'prepare');
        $outside = Directory::factory()->forUser($f['owner'])->create();
        $f['file']->update(['directory_id' => $outside->id]);
        $this->postJson($this->path($f, 'access', 'prepare'), $proof)->assertNotFound();
        $f['file']->update(['directory_id' => $f['directory']->id]);
        $proof = $this->proof($f, 'key');
        $this->authenticate($f['owner']);
        app(MoveFile::class)->handle($f['file'], $outside->id);
        app(MoveFile::class)->handle($f['file'], $f['directory']->id);
        $this->assertDatabaseHas('encrypted_collection_entries', ['id' => $entry]);
        $this->assertNotNull(DB::table('encrypted_collection_entries')->where('id', $entry)->value('revoked_at'));
        $new = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertCreated()->json('id');
        $this->assertNotSame($entry, $new);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->postJson($this->path($f, 'challenge', 'status'))->assertNotFound();
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-collections/'.$id.'/entry/'.$new)->assertNoContent();
        $this->deleteJson('/encrypted-collections/'.$id)->assertNoContent();
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-collections/'.$id)->assertNotFound();
    }

    public function test_playlist_contributors_can_only_publish_their_own_manual_playlist_files(): void
    {
        $f = $this->fixture();
        // The collection administrator is not the contributing file owner.
        $this->authenticate($f['other']);
        $id = $this->postJson('/encrypted-collections', ['kind' => 'playlist', 'label' => 'Encrypted music'])->assertCreated()->json('id');
        $sender = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['owner']->id, 'role' => 'contributor'])->assertCreated()->json('id');
        $member = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['recipient']->id, 'role' => 'reader'])->assertCreated()->json('id');
        $playlist = DB::table('media_playlists')->insertGetId(['user_id' => $f['owner']->id, 'name' => 'Manual', 'file_ids' => json_encode([$f['file']->id]), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => $playlist])->assertNotFound();
        $this->authenticate($f['recipient']);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => $playlist])->assertNotFound();
        $this->authenticate($f['owner']);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => 999999])->assertNotFound();
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => $playlist])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $f['file'], $f['sender']['ec']);
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $this->authenticate($f['other']);
        $this->deleteJson('/encrypted-grants/'.$f['id'])->assertNotFound();
        $this->deleteJson('/encrypted-collections/'.$id.'/member/'.$sender)->assertNoContent();
        $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['owner']->id, 'role' => 'contributor'])->assertCreated();
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->authenticate($f['owner']);
        $replacement = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => $playlist])->assertCreated()->json('id');
        app(ManageMediaLibrary::class)->updatePlaylist(new UpdateMediaLibraryData($f['owner']->id, ['remove_file_id' => $f['file']->id]), $playlist);
        $this->assertNotNull(DB::table('encrypted_collection_entries')->where('id', $replacement)->value('revoked_at'));
        app(ManageMediaLibrary::class)->updatePlaylist(new UpdateMediaLibraryData($f['owner']->id, ['add_file_id' => $f['file']->id]), $playlist);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id, 'source_playlist_id' => $playlist])->assertCreated();
    }

    public function test_collection_routes_remain_disabled_by_default(): void
    {
        $this->authenticate(User::factory()->create());
        $this->get('/encrypted-collections/manage')->assertNotFound();
        $this->getJson('/encrypted-collections')->assertNotFound();
        $this->postJson('/encrypted-collections', ['kind' => 'playlist', 'label' => 'Denied'])->assertNotFound();
        config(['encrypted-sharing.test_candidate' => true]);
        $this->withoutVite();
        $this->get('/encrypted-collections/manage')->assertOk()->assertInertia(fn ($page) => $page->component('settings/EncryptedCollectionsCandidate'));
    }

    public function test_collection_grant_can_download_and_direct_grant_is_not_implicitly_created(): void
    {
        $f = $this->fixture();
        [$id,$member,$sender] = $this->collection($f, 'workspace');
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertCreated()->json('id');
        $this->authenticate($f['recipient']);
        $this->getJson('/encrypted-grants/received')->assertJsonPath('data', []);
        $this->authenticate($f['owner']);
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $f['file'], $f['sender']['ec']);
        $wrong = $f['payload'];
        unset($wrong['collection_context']);
        $this->postJson('/encrypted-grants', $wrong)->assertUnprocessable();
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $this->proof($f, 'key'))->assertOk();
        $this->postJson($this->path($f, 'access', 'prepare'), $this->proof($f, 'prepare'))->assertAccepted();
        $this->prepared($f);
        $this->postJson($this->path($f, 'access', 'status'), $this->proof($f, 'status'))->assertJsonPath('ready', true);
        $response = $this->postJson($this->path($f, 'access', 'download'), $this->proof($f, 'download'))->assertOk();
        $this->assertSame($f['bytes'], $response->streamedContent());
        $this->postJson($this->path($f, 'challenge', 'download'))->assertNotFound();
        $this->assertDatabaseCount('encrypted_file_grants', 1);
    }

    public function test_moving_a_source_subdirectory_retires_entries_even_when_moved_back(): void
    {
        $f = $this->fixture();
        $child = Directory::factory()->forParent($f['directory'])->create();
        $f['file']->update(['directory_id' => $child->id]);
        [$id,$member,$sender] = $this->collection($f, 'folder');
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $f['file']->id])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $f['file'], $f['sender']['ec']);
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $outside = Directory::factory()->forUser($f['owner'])->create();
        app(MoveDirectory::class)->handle($child, $outside->id);
        app(MoveDirectory::class)->handle($child, $f['directory']->id);
        $this->assertNotNull(DB::table('encrypted_collection_entries')->where('id', $entry)->value('revoked_at'));
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
    }

    public function test_gate_rejects_a_database_url_and_an_attached_database_even_with_test_configuration(): void
    {
        $this->authenticate(User::factory()->create());
        config(['encrypted-sharing.test_candidate' => true]);
        $this->getJson('/encrypted-grants')->assertOk();
        config(['database.connections.sqlite.url' => 'sqlite:///not-an-isolated-database']);
        $this->getJson('/encrypted-grants')->assertNotFound();
        config(['database.connections.sqlite.url' => null]);
        DB::statement("ATTACH DATABASE ':memory:' AS extra");
        try {
            $this->getJson('/encrypted-grants')->assertNotFound();
        } finally {
            DB::statement('DETACH DATABASE extra');
        }
        $this->getJson('/encrypted-grants')->assertOk();
    }

    public function test_sensitive_validation_errors_do_not_flash_payload_and_unexpected_errors_are_redacted(): void
    {
        $this->authenticate(User::factory()->create());
        config(['encrypted-sharing.test_candidate' => true, 'app.debug' => true]);
        $secret = 'test-only-sensitive-envelope';
        $this->post('/encrypted-grants', ['signed_envelope' => $secret], ['Accept' => 'text/html'])
            ->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private')->assertDontSee($secret);
        $this->assertNull(session()->getOldInput('signed_envelope'));
        $this->mock(ManageEncryptedGrants::class, function ($mock) use ($secret): void {
            $mock->shouldReceive('listing')->once()->andThrow(new \RuntimeException($secret));
        });
        $this->getJson('/encrypted-grants')->assertStatus(500)->assertExactJson(['message' => 'Sharing operation failed.'])
            ->assertHeader('Cache-Control', 'no-store, private')->assertDontSee($secret);
    }

    public function test_direct_grant_rejects_a_trashed_ancestor_and_directory_cycles(): void
    {
        $f = $this->fixture();
        $child = Directory::factory()->forParent($f['directory'])->create();
        $f['file']->update(['directory_id' => $child->id]);
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $f['directory']->delete();
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $f['directory']->restore();
        $f['directory']->update(['parent_id' => $child->id]);
        $this->postJson($this->path($f, 'challenge', 'key'))->assertNotFound();
    }

    public function test_grant_download_uses_worker_preparation_and_can_recover_from_corrupt_remote_bytes(): void
    {
        $f = $this->fixture();
        $f['file']->update(['telegram_chat_id' => $f['connection']->chat_id]);
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('getMessages')->with($f['connection']->chat_id, [$f['file']->telegram_message_id])->twice()
            ->andReturn(['messages' => [['_' => 'message', 'id' => $f['file']->telegram_message_id, 'media' => ['_' => 'messageMediaDocument']]]]);
        $attempt = 0;
        $runtime->shouldReceive('downloadToFile')->twice()->andReturnUsing(function (array $media, string $path) use ($f, &$attempt): void {
            $bytes = $f['bytes'];
            if ($attempt++ === 0) {
                $bytes[64] = chr(ord($bytes[64]) ^ 1);
            }
            file_put_contents($path, $bytes);
        });
        $this->createGrant($f);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'prepare'), $this->proof($f, 'prepare'))->assertAccepted();
        $op = FileOperation::query()->where('file_id', $f['file']->id)->where('operation', 'download')->latest('id')->firstOrFail();
        (new TelegramOperationJob($op->id))->handle(app(TelegramOperationProcessor::class));
        $this->assertSame('failed', $op->fresh()->status->value);
        $this->postJson($this->path($f, 'access', 'status'), $this->proof($f, 'status'))->assertJsonPath('ready', false);
        $this->postJson($this->path($f, 'access', 'download'), $this->proof($f, 'download'))->assertConflict();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'download_count' => 0]);
        $this->postJson($this->path($f, 'access', 'prepare'), $this->proof($f, 'prepare'))->assertAccepted();
        $retry = FileOperation::query()->where('file_id', $f['file']->id)->where('operation', 'download')->latest('id')->firstOrFail();
        $this->assertNotSame($op->id, $retry->id);
        (new TelegramOperationJob($retry->id))->handle(app(TelegramOperationProcessor::class));
        $this->postJson($this->path($f, 'access', 'status'), $this->proof($f, 'status'))->assertJsonPath('ready', true);
        $this->assertSame($f['bytes'], $this->postJson($this->path($f, 'access', 'download'), $this->proof($f, 'download'))->assertOk()->streamedContent());
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'download_count' => 1]);
    }

    /** Reserve and prepare a migration target; leave plan verification to the caller. */
    private function replacementFixture(array $f): array
    {
        $source = $f['file'];
        $owner = $f['owner'];
        $destination = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents_and_metadata']);
        $headers = ['X-Roxifile-Offline-Scope' => $this->scope($owner)];
        $batch = (string) Str::uuid();
        $plan = '/encrypted-copy-plans/'.$batch;
        $this->postJson('/encrypted-copy-plans', ['batch' => $batch, 'entries' => [['source_id' => $source->id, 'connection_id' => $destination->id]]], $headers)->assertCreated();
        $header = 'ROXIF001'.random_bytes(32).pack('JJNN', 7, $destination->id, 1048576, 0);
        $bytes = $header.random_bytes(23);
        $meta = ['version' => 1, 'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(32))];
        $receipt = $this->postJson($plan.'/0/upload', ['connection_id' => $destination->id, 'directory_id' => $source->directory_id, 'encrypted' => true,
            'file' => UploadedFile::fake()->createWithContent((string) Str::uuid(), $bytes), 'protected_metadata' => $meta,
            'ciphertext_digest' => hash('sha256', $bytes)], $headers)->assertAccepted()->json();
        $target = File::findOrFail($receipt['file_id']);
        $target->update(['telegram_message_id' => 102, 'status' => 'uploaded']);
        FileOperation::findOrFail($receipt['operation_id'])->update(['status' => 'completed', 'completed_at' => now()]);
        $this->prepared(['owner' => $owner, 'file' => $target, 'bytes' => $bytes]);
        $readback = FileOperation::query()->where('file_id', $target->id)->where('operation', 'download')->sole();
        $readback->update(['completed_at' => now()]);
        $newId = (string) Str::uuid();
        $payload = [...$f['payload'], 'id' => $newId, 'file_id' => $target->id];
        $payload['signed_envelope'] = $this->sign('roxifile-file-key+jws', [
            'roxifile:file-key-distribution:experimental:1', app(OfflineScope::class)->forUser($owner)['instance'], $newId,
            $owner->id, $destination->id, $target->id, $f['recipient']->id, $f['receiver']['fingerprint'], $target->encryption_header,
            $f['sender']['digest'], $f['receiver']['digest'], 1, 'RSA-OAEP-256', base64_encode(random_bytes(384)),
        ], $f['sender']['ec']);
        $payload['presentation_manifest'] = $this->manifest($payload, $target, $f['sender']['ec']);

        return [$batch, $plan, $headers, $target, $readback, $payload];
    }

    public function test_direct_grant_reissue_requires_verified_migration_and_preserves_rights_atomically(): void
    {
        $f = $this->fixture();
        $source = $f['file'];
        $source->update(['telegram_chat_id' => $f['connection']->chat_id, 'telegram_message_id' => 101]);
        $this->createGrant($f);
        [$batch, $plan, $headers, $target, $readback, $payload] = $this->replacementFixture($f);
        $owner = $f['owner'];
        $newId = $payload['id'];
        $url = '/encrypted-grants/'.$f['id'].'/reissue/'.$batch;
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null]);
        $this->postJson($plan.'/0/verify', ['verification_id' => $readback->id], $headers)->assertOk()->assertJsonPath('finished', true);
        $this->postJson($url, [...$payload, 'download_limit' => 2])->assertConflict();
        $this->postJson($url, [...$payload, 'signed_envelope' => $f['payload']['signed_envelope']])->assertUnprocessable();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null]);
        $this->assertDatabaseCount('encrypted_file_grants', 1);
        $this->authenticate($f['recipient']);
        $this->postJson($url, $payload)->assertNotFound();
        $this->authenticate($owner);
        $this->postJson($url, $payload)->assertCreated()->assertExactJson(['id' => $newId]);
        $this->postJson($url, $payload)->assertCreated()->assertExactJson(['id' => $newId]);
        $this->assertDatabaseCount('encrypted_file_grants', 2);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'signed_envelope' => '', 'presentation_manifest' => null]);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $newId, 'reissued_from' => $f['id'], 'file_id' => $target->id, 'download_limit' => 1]);
        $this->assertDatabaseHas('encrypted_grant_events', ['grant_id' => $f['id'], 'event' => 'migration_reissued']);
        $this->assertNotSoftDeleted($source);
        $this->assertNotSoftDeleted($target);
        config(['encrypted-sharing.test_candidate' => false]);
        $this->postJson($url, $payload)->assertNotFound();
    }

    public function test_collection_reissue_preserves_membership_generations_and_other_grants(): void
    {
        $f = $this->fixture();
        $source = $f['file'];
        $source->update(['telegram_chat_id' => $f['connection']->chat_id, 'telegram_message_id' => 101]);
        [$id, $member, $sender] = $this->collection($f, 'workspace');
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $source->id])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['download_limit'] = 2;
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $source, $f['sender']['ec']);
        $this->createGrant($f);
        // Keep a separately issued grant on the original entry; migration is per grant.
        $otherId = (string) Str::uuid();
        $other = [...$f['payload'], 'id' => $otherId];
        $other['signed_envelope'] = $this->sign('roxifile-file-key+jws', [
            'roxifile:file-key-distribution:experimental:1', app(OfflineScope::class)->forUser($f['owner'])['instance'], $otherId,
            $f['owner']->id, $f['connection']->id, $source->id, $f['recipient']->id, $f['receiver']['fingerprint'], $source->encryption_header,
            $f['sender']['digest'], $f['receiver']['digest'], 1, 'RSA-OAEP-256', base64_encode(random_bytes(384)),
        ], $f['sender']['ec']);
        $other['presentation_manifest'] = $this->manifest($other, $source, $f['sender']['ec']);
        $this->postJson('/encrypted-grants', $other)->assertCreated();
        DB::table('encrypted_file_grants')->where('id', $f['id'])->update(['download_count' => 1]);
        [$batch, $plan, $headers, $target, $readback, $payload] = $this->replacementFixture($f);
        $newEntry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $target->id])->assertCreated()->json('id');
        $payload['collection_context'] = [$id, $newEntry, $sender, $member];
        $payload['download_limit'] = 1;
        $payload['presentation_manifest'] = $this->manifest($payload, $target, $f['sender']['ec']);
        $url = '/encrypted-grants/'.$f['id'].'/reissue/'.$batch;
        $this->postJson($url, $payload)->assertConflict();
        $this->postJson($plan.'/0/verify', ['verification_id' => $readback->id], $headers)->assertOk()->assertJsonPath('finished', true);
        $this->getJson('/encrypted-grants')->assertJsonFragment(['collection_entry_id' => $entry, 'collection_sender_id' => $sender, 'collection_recipient_id' => $member]);
        $this->travel(61)->seconds();
        $this->postJson($url, [...$payload, 'collection_context' => null])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'collection_context' => [$id, $entry, $sender, $member]])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'collection_context' => [$id, $newEntry, $sender, (string) Str::uuid()]])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'collection_context' => [(string) Str::uuid(), $newEntry, $sender, $member]])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'collection_context' => [$id, (string) Str::uuid(), $sender, $member]])->assertNotFound();
        $this->postJson($url, [...$payload, 'download_limit' => 2])->assertConflict();
        $this->postJson($url, [...$payload, 'expires_at' => now()->addHours(2)->utc()->format('Y-m-d\TH:i:s\Z')])->assertConflict();
        $this->postJson($url, [...$payload, 'presentation_manifest' => $f['payload']['presentation_manifest']])->assertUnprocessable();
        $this->assertDatabaseCount('encrypted_file_grants', 2);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null, 'download_count' => 1]);
        $this->authenticate($f['recipient']);
        $proof = $this->proof($f, 'key');
        $this->postJson($url, $payload)->assertNotFound();
        $this->travel(61)->seconds();
        $this->authenticate($f['owner']);
        $this->postJson($url, $payload)->assertCreated()->assertExactJson(['id' => $payload['id']]);
        $this->postJson($url, $payload)->assertCreated()->assertExactJson(['id' => $payload['id']]);
        $this->assertDatabaseCount('encrypted_file_grants', 3);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $payload['id'], 'reissued_from' => $f['id'], 'collection_entry_id' => $newEntry, 'download_limit' => 1]);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $otherId, 'revoked_at' => null]);
        $this->assertDatabaseHas('encrypted_collection_entries', ['id' => $entry, 'revoked_at' => null]);
        $this->assertDatabaseMissing('encrypted_grant_challenges', ['grant_id' => $f['id']]);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'access', 'key'), $proof)->assertNotFound();
        $this->getJson('/encrypted-grants/received?collection='.$id.'&entry='.$newEntry)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $payload['id']);
        $this->authenticate($f['owner']);
        $this->deleteJson('/encrypted-collections/'.$id.'/entry/'.$newEntry)->assertNoContent();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $payload['id'], 'signed_envelope' => '', 'presentation_manifest' => null]);
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $otherId, 'revoked_at' => null]);
        $this->assertNotSoftDeleted($source);
        $this->assertNotSoftDeleted($target);
    }

    public function test_grant_rejects_mismatched_remote_chat_and_flagged_file_before_creation_or_delivery(): void
    {
        $f = $this->fixture();
        $source = $f['file'];
        $chat = $f['connection']->chat_id;
        $source->update(['telegram_chat_id' => $chat + 1]);
        $this->authenticate($f['owner']);
        $this->postJson('/encrypted-grants', $f['payload'])->assertNotFound();
        $source->update(['telegram_chat_id' => $chat, 'metadata' => ['reconciliation' => true]]);
        $this->postJson('/encrypted-grants', $f['payload'])->assertNotFound();
        $source->update(['metadata' => null]);
        $this->createGrant($f);
        $source->update(['metadata' => ['reconciliation' => true]]);
        $this->authenticate($f['recipient']);
        $this->postJson($this->path($f, 'challenge', 'key'))->assertNotFound();
    }

    public function test_playlist_contributor_can_reissue_only_to_a_verified_entry_in_the_same_playlist_collection(): void
    {
        $f = $this->fixture();
        $source = $f['file'];
        $this->authenticate($f['other']);
        $id = $this->postJson('/encrypted-collections', ['kind' => 'playlist', 'label' => 'Migration playlist'])->assertCreated()->json('id');
        $sender = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['owner']->id, 'role' => 'contributor'])->assertCreated()->json('id');
        $member = $this->postJson('/encrypted-collections/'.$id.'/members', ['user_id' => $f['recipient']->id, 'role' => 'reader'])->assertCreated()->json('id');
        $playlist = DB::table('media_playlists')->insertGetId(['user_id' => $f['owner']->id, 'name' => 'Manual', 'file_ids' => json_encode([$source->id]), 'created_at' => now(), 'updated_at' => now()]);
        $this->authenticate($f['owner']);
        $entry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $source->id, 'source_playlist_id' => $playlist])->assertCreated()->json('id');
        $f['payload']['collection_context'] = [$id, $entry, $sender, $member];
        $f['payload']['presentation_manifest'] = $this->manifest($f['payload'], $source, $f['sender']['ec']);
        $this->createGrant($f);
        [$batch, $plan, $headers, $target, $readback, $payload] = $this->replacementFixture($f);
        $this->postJson($plan.'/0/verify', ['verification_id' => $readback->id], $headers)->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $target->id, 'source_playlist_id' => $playlist])->assertNotFound();
        DB::table('media_playlists')->where('id', $playlist)->update(['file_ids' => json_encode([$source->id, $target->id])]);
        $targetEntry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $target->id, 'source_playlist_id' => $playlist])->assertCreated()->json('id');
        $payload['collection_context'] = [$id, $targetEntry, $sender, $member];
        $payload['presentation_manifest'] = $this->manifest($payload, $target, $f['sender']['ec']);
        $url = '/encrypted-grants/'.$f['id'].'/reissue/'.$batch;
        // A removed entry is never reactivated by reissue, even if its file returns to the playlist.
        $this->deleteJson('/encrypted-collections/'.$id.'/entry/'.$targetEntry)->assertNoContent();
        $this->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $f['id'], 'revoked_at' => null]);
        $targetEntry = $this->postJson('/encrypted-collections/'.$id.'/entries', ['file_id' => $target->id, 'source_playlist_id' => $playlist])->assertCreated()->json('id');
        $payload['collection_context'][1] = $targetEntry;
        $payload['presentation_manifest'] = $this->manifest($payload, $target, $f['sender']['ec']);
        $this->postJson($url, $payload)->assertCreated();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $payload['id'], 'collection_entry_id' => $targetEntry, 'reissued_from' => $f['id']]);
        $this->authenticate($f['other']);
        $this->deleteJson('/encrypted-collections/'.$id.'/member/'.$sender)->assertNoContent();
        $this->assertDatabaseHas('encrypted_file_grants', ['id' => $payload['id'], 'signed_envelope' => '', 'presentation_manifest' => null]);
    }
}
