<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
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
            'telegram_account_id' => $connection->telegram_account_id, 'directory_id' => $directory->id,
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
            'roxifile:grant-presentation:experimental:1', app(OfflineScope::class)->forUser(User::findOrFail($file->user_id))['instance'],
            $payload['id'], $file->user_id, $file->telegram_connection_id, $file->id, $payload['recipient_id'],
            json_decode(base64_decode(strtr(explode('.', $payload['recipient_card'])[1], '-_', '+/')), true)[3],
            $file->encryption_header, $payload['sender_digest'], $payload['recipient_digest'],
            $file->size, $file->checksum, $payload['expires_at'], $payload['download_limit'], hash('sha256', $payload['signed_envelope']),
            $sidecar === null ? null : [$sidecar['header'], hash('sha256', base64_decode($sidecar['ciphertext'])), hash('sha256', $sidecar['signed_envelope'])],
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
        $this->get('/encrypted-grants/manage')->assertOk()->assertInertia(fn ($page) => $page->component('settings/EncryptedGrantCandidate'));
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
        $this->get('/encrypted-grants/manage')->assertNotFound();
        $this->getJson('/encrypted-grants/received')->assertNotFound();
        $this->getJson('/encrypted-grants/destinations')->assertNotFound();
        $upload($destination->id, $bytes)->assertNotFound();
    }
}
