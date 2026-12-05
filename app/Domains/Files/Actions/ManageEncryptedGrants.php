<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\EncryptedGrantData;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Services\EncryptedGrantEnvelope;
use App\Domains\Files\Services\EncryptedGrantTransactions;
use App\Domains\Identity\Actions\ManageSharingContacts;
use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Services\TelegramTempStorage;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManageEncryptedGrants
{
    // Bound checksum work while holding locks during this test-only review candidate.
    private const MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly EncryptedGrantTransactions $transactions,
        private readonly ManageEncryptedCollections $collections,
        private readonly ManageSharingDevices $devices,
        private readonly ManageSharingContacts $contacts,
        private readonly OfflineScope $scopes,
        private readonly EncryptedGrantEnvelope $envelopes,
        private readonly DownloadFile $downloads,
        private readonly TelegramTempStorage $storage,
    ) {}

    private function audit(string $id, int $actor, string $event): void
    {
        DB::table('encrypted_grant_events')->insert([
            'grant_id' => $id, 'actor_id' => $actor, 'event' => $event, 'created_at' => now(),
        ]);
    }

    /** @return array{User, User} */
    private function accounts(int $ownerId, int $recipientId): array
    {
        abort_if($ownerId === $recipientId, 404);
        $users = $this->transactions->lockAccounts($ownerId, $recipientId);
        foreach ([$ownerId, $recipientId] as $id) {
            $user = $users->get($id);
            abort_unless($user && $user->hasVerifiedEmail() && $user->deletion_requested_at === null, 404);
        }

        return [$users[$ownerId], $users[$recipientId]];
    }

    private function source(int $ownerId, int $fileId): File
    {
        // The owner account lock serializes ordinary connection/file operations.
        $file = File::query()->where('user_id', $ownerId)->lockForUpdate()->findOrFail($fileId);
        $connection = TelegramConnection::query()->where('user_id', $ownerId)->lockForUpdate()->findOrFail($file->telegram_connection_id);
        abort_unless($file->status === FileStatus::Uploaded
            && $connection->status === TelegramConnectionStatus::Connected
            && in_array($connection->encryption_mode, ['contents', 'contents_and_metadata'], true)
            && $file->telegram_account_id === $connection->telegram_account_id
            && $connection->chat_id !== null && $file->telegram_chat_id === $connection->chat_id && $file->telegram_message_id > 0
            && ! isset($file->metadata['reconciliation'])
            && $file->size >= 80 && $file->size <= self::MAX_BYTES
            && is_string($file->checksum) && preg_match('/^[a-f0-9]{64}$/D', $file->checksum)
            && is_string($file->encryption_header), 404);
        $ancestor = $file->directory_id;
        $seen = [];
        while ($ancestor !== null) {
            abort_if(isset($seen[$ancestor]) || count($seen) >= 256, 404);
            $seen[$ancestor] = true;
            $directory = Directory::query()->where('user_id', $ownerId)->where('purging', false)->findOrFail($ancestor);
            $ancestor = $directory->parent_id;
        }
        $header = base64_decode($file->encryption_header, true);
        abort_unless(is_string($header) && strlen($header) === 64 && base64_encode($header) === $file->encryption_header && substr($header, 0, 8) === 'ROXIF001', 404);
        $fields = unpack('Jsize/Jconnection/Nchunk/Nreserved', substr($header, 40));
        abort_unless($fields && $fields['size'] >= 0 && $fields['size'] <= self::MAX_BYTES
            && $fields['connection'] === $connection->id && $fields['chunk'] === 1048576 && $fields['reserved'] === 0
            && 64 + $fields['size'] + max(1, (int) ceil($fields['size'] / 1048576)) * 16 === $file->size, 404);
        $file->setRelation('connection', $connection);

        return $file;
    }

    private function snapshot(File $file): string
    {
        return hash('sha256', json_encode([
            $file->uuid, $file->id, $file->user_id, $file->telegram_connection_id, $file->telegram_account_id,
            $file->telegram_chat_id, $file->telegram_message_id, $file->telegram_media_id, $file->telegram_file_id,
            $file->connection->method->value, $file->connection->chat_id, $file->connection->encryption_mode,
            $file->size, $file->checksum, $file->encryption_header,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function create(User $actor, string $scope, EncryptedGrantData $data): array
    {
        RequireEncryptedGrantCandidate::enforce();
        $p = $data->attributes;

        return DB::transaction(function () use ($actor, $scope, $p): array {
            [$owner, $recipient] = $this->accounts($actor->id, (int) $p['recipient_id']);
            $this->devices->assertScope($owner, $scope);
            $recipientScope = $this->devices->scope($recipient);
            $instance = $this->scopes->forUser($owner)['instance'];
            $context = $p['collection_context'] ?? null;
            if ($context !== null) {
                $this->collections->lockActiveCollection($context[0]);
            }
            $file = $this->source($owner->id, (int) $p['file_id']);
            $senderCard = $this->envelopes->card($p['sender_card'], $p['sender_digest'], $instance, $owner->id);
            $recipientCard = $this->envelopes->card($p['recipient_card'], $p['recipient_digest'], $instance, $recipient->id);
            foreach ([[$owner, $senderCard], [$recipient, $recipientCard]] as [$user, $card]) {
                abort_unless(hash_equals($this->contacts->activeDeviceKey($user, $card['fingerprint'], $card['digest']), $card['public_key']), 404);
            }
            $distribution = [
                'roxifile:file-key-distribution:experimental:1', $instance, $p['id'],
                $owner->id, $file->telegram_connection_id, $file->id, $recipient->id,
                $recipientCard['fingerprint'], $file->encryption_header, $senderCard['digest'], $recipientCard['digest'],
                1, 'RSA-OAEP-256',
            ];
            $this->envelopes->assertDistribution($p['signed_envelope'], $distribution, $senderCard['signing_key']);
            $expires = Carbon::parse($p['expires_at'])->utc();
            abort_unless($expires->isFuture() && $expires->lte(now()->addDays(30)), 422);
            if ($context !== null) {
                $this->collections->authorizeGrant($context, $owner, $recipient, $file);
            }
            $this->envelopes->assertPresentation($p['presentation_manifest'], $distribution, $p['signed_envelope'], $file->size, $file->checksum, $expires->format('Y-m-d\TH:i:s\Z'), (int) $p['download_limit'], $p['metadata_sidecar'], $senderCard['signing_key'], $context);
            $existing = DB::table('encrypted_file_grants')->where('owner_id', $owner->id);
            abort_if((clone $existing)->count() >= 1000 || (clone $existing)->whereNull('revoked_at')->where('expires_at', '>', now())->count() >= 200, 409);
            // The browser chooses the immutable UUID before signing. Never overwrite/reuse a grant.
            abort_unless(DB::table('encrypted_file_grants')->insertOrIgnore([
                'id' => $p['id'], 'owner_id' => $owner->id, 'recipient_id' => $recipient->id, 'file_id' => $file->id,
                'owner_scope' => $scope, 'recipient_scope' => $recipientScope,
                'sender_fingerprint' => $senderCard['fingerprint'], 'sender_digest' => $senderCard['digest'],
                'recipient_fingerprint' => $recipientCard['fingerprint'], 'recipient_digest' => $recipientCard['digest'],
                'snapshot' => $this->snapshot($file), 'signed_envelope' => $p['signed_envelope'],
                'presentation_manifest' => $p['presentation_manifest'],
                'collection_id' => $context[0] ?? null, 'collection_entry_id' => $context[1] ?? null,
                'collection_sender_id' => $context[2] ?? null, 'collection_recipient_id' => $context[3] ?? null,
                'metadata_sidecar' => $p['metadata_sidecar'] === null ? null : json_encode($p['metadata_sidecar'], JSON_THROW_ON_ERROR),
                'expires_at' => $expires, 'download_limit' => (int) $p['download_limit'], 'created_at' => now(),
            ]) === 1, 409);
            $this->audit($p['id'], $owner->id, 'created');

            return ['id' => $p['id']];
        });
    }

    /** Replace a direct or explicitly scoped collection grant with a newly signed target grant. The
     * candidate gate, account/device proof and all original limits remain.
     */
    public function reissue(User $actor, string $scope, string $oldId, string $batch, EncryptedGrantData $data): array
    {
        RequireEncryptedGrantCandidate::enforce();
        $p = $data->attributes;
        abort_if($p['metadata_sidecar'] !== null || $p['id'] === $oldId, 422);
        $context = $p['collection_context'] ?? null;

        return DB::transaction(function () use ($actor, $scope, $oldId, $batch, $data, $p, $context): array {
            [$owner, $recipient] = $this->accounts($actor->id, (int) $p['recipient_id']);
            $this->devices->assertScope($owner, $scope);
            // Match the access/create lock order: accounts, collection, grant.
            $initial = DB::table('encrypted_file_grants')->where('owner_id', $owner->id)->where('id', $oldId)->first();
            abort_unless($initial !== null && (int) $initial->recipient_id === $recipient->id, 404);
            $oldContext = $this->collectionContext($initial);
            abort_unless(($oldContext === null) === ($context === null), 422, 'Grant scope cannot change.');
            if ($oldContext !== null) {
                abort_unless($context[0] === $oldContext[0] && $context[1] !== $oldContext[1]
                    && $context[2] === $oldContext[2] && $context[3] === $oldContext[3], 422, 'Collection and membership generations must be preserved.');
                $this->collections->lockActiveCollection($oldContext[0]);
            }
            $old = DB::table('encrypted_file_grants')->where('owner_id', $owner->id)->where('id', $oldId)->lockForUpdate()->first();
            abort_unless($old !== null && (int) $old->recipient_id === $recipient->id
                && $this->collectionContext($old) === $oldContext && hash_equals($old->owner_scope, $scope)
                && hash_equals($old->recipient_scope, $this->devices->scope($recipient))
                && hash_equals($old->recipient_digest, $p['recipient_digest']), 404);
            $previous = DB::table('encrypted_file_grants')->where('owner_id', $owner->id)->where('reissued_from', $oldId)->first();
            if ($previous !== null) {
                // A replay of the exact signed replacement returns its receipt,
                // never revives or modifies a revoked replacement.
                abort_unless($previous->id === $p['id'] && (int) $previous->file_id === (int) $p['file_id']
                    && $this->collectionContext($previous) === $context && (int) $previous->recipient_id === $recipient->id
                    && hash_equals((string) $previous->signed_envelope, $p['signed_envelope'])
                    && hash_equals((string) $previous->presentation_manifest, $p['presentation_manifest']), 409);

                return ['id' => $previous->id];
            }
            abort_unless($old->revoked_at === null && is_string($old->presentation_manifest)
                && now()->lt(Carbon::parse($old->expires_at))
                && Carbon::parse($p['expires_at'])->lte(Carbon::parse($old->expires_at))
                && (int) $p['download_limit'] <= (int) $old->download_limit - (int) $old->download_count, 409, 'Replacement exceeds remaining grant rights.');
            // Verify current old binding and both devices before retiring any
            // material; never reissue a stale, revoked or rotated device grant.
            $this->contacts->activeDeviceKey($owner, $old->sender_fingerprint, $old->sender_digest);
            $this->contacts->activeDeviceKey($recipient, $old->recipient_fingerprint, $old->recipient_digest);
            $source = $this->source($owner->id, (int) $old->file_id);
            abort_unless(hash_equals($old->snapshot, $this->snapshot($source)), 409);
            app(ManageEncryptedCopyPlans::class)->assertVerifiedReplacement($owner, $batch, $source->id, (int) $p['file_id']);
            if ($oldContext !== null) {
                $this->collections->authorizeGrant($oldContext, $owner, $recipient, $source);
                // New entry must already exist and satisfy the same collection's
                // folder/workspace ancestry or contributor's manual playlist.
                $target = $this->source($owner->id, (int) $p['file_id']);
                $this->collections->authorizeGrant($context, $owner, $recipient, $target);
            }

            // Retire first to free the active-grant slot. Any failure in the
            // full signed grant creation rolls this retirement back as well.
            $this->transactions->retire([$oldId], $owner->id, 'migration_reissued');
            $receipt = $this->create($owner, $scope, $data);
            DB::table('encrypted_file_grants')->where('owner_id', $owner->id)->where('id', $receipt['id'])->update(['reissued_from' => $oldId]);

            return $receipt;
        });
    }

    /** Owner-only source descriptor; never included in recipient grant delivery. */
    /** @return array<string, mixed> */
    public function sourceDetails(User $actor, string $scope, int $fileId): array
    {
        RequireEncryptedGrantCandidate::enforce();

        return DB::transaction(function () use ($actor, $scope, $fileId): array {
            $owner = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->devices->assertScope($owner, $scope);
            $file = $this->source($owner->id, $fileId);
            abort_unless(is_array($file->connection->vault_envelope), 404);

            return [
                'file_id' => $file->id, 'connection_id' => $file->telegram_connection_id,
                'header' => $file->encryption_header, 'size' => $file->size, 'checksum' => $file->checksum,
                'vault_envelope' => $file->connection->vault_envelope,
                'metadata_protected' => $file->connection->encryption_mode === 'contents_and_metadata',
                'storage_name' => $file->original_name,
                'protected_metadata' => $file->metadata['protected_metadata'] ?? null,
                'name' => $file->connection->encryption_mode === 'contents_and_metadata' ? null : $file->original_name,
                'mime' => $file->connection->encryption_mode === 'contents_and_metadata' ? null : ($file->metadata['plaintext_mime'] ?? 'application/octet-stream'),
                'description' => $file->connection->encryption_mode === 'contents_and_metadata' ? null : $file->description,
            ];
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function destinations(User $actor, string $scope): array
    {
        RequireEncryptedGrantCandidate::enforce();
        $this->devices->assertScope($actor, $scope);

        return TelegramConnection::query()->where('user_id', $actor->id)
            ->where('status', TelegramConnectionStatus::Connected)->where('encryption_mode', 'contents_and_metadata')
            ->whereNotNull('vault_envelope')->orderBy('id')->limit(100)->get(['id', 'name', 'vault_envelope'])
            ->map(fn ($connection) => ['id' => $connection->id, 'name' => $connection->name, 'vault_envelope' => $connection->vault_envelope])->all();
    }

    /** @return array<string, mixed> */
    public function listing(User $actor, string $scope): array
    {
        RequireEncryptedGrantCandidate::enforce();
        $this->devices->assertScope($actor, $scope);

        return DB::table('encrypted_file_grants')->where('owner_id', $actor->id)->where('owner_scope', $scope)
            ->orderByDesc('created_at')->orderBy('id')->paginate(30, [
                'id', 'file_id', 'recipient_id', 'recipient_fingerprint', 'recipient_digest',
                'expires_at', 'download_limit', 'download_count', 'revoked_at', 'created_at', 'collection_id', 'collection_entry_id', 'collection_sender_id', 'collection_recipient_id', 'reissued_from',
            ])->toArray();
    }

    /** Account-only discovery. No ciphertext, envelope, metadata or contact card is exposed. */
    /** @return array<string, mixed> */
    public function received(User $actor, string $scope, ?string $collectionId = null, ?string $entryId = null): array
    {
        RequireEncryptedGrantCandidate::enforce();
        $this->devices->assertScope($actor, $scope);

        return DB::table('encrypted_file_grants as grants')
            ->join('files', 'files.id', '=', 'grants.file_id')
            ->join('users as sender', 'sender.id', '=', 'grants.owner_id')
            ->whereNotNull('sender.email_verified_at')->whereNull('sender.deletion_requested_at')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('sharing_devices as device')
                    ->join('sharing_contact_cards as card', 'card.fingerprint', '=', 'device.fingerprint')
                    ->whereColumn('device.user_id', 'grants.owner_id')
                    ->whereColumn('device.fingerprint', 'grants.sender_fingerprint')
                    ->whereColumn('device.scope', 'grants.owner_scope')
                    ->whereColumn('card.digest', 'grants.sender_digest')
                    ->whereNull('device.revoked_at')->whereNull('card.revoked_at');
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('sharing_devices as device')
                    ->join('sharing_contact_cards as card', 'card.fingerprint', '=', 'device.fingerprint')
                    ->whereColumn('device.user_id', 'grants.recipient_id')
                    ->whereColumn('device.fingerprint', 'grants.recipient_fingerprint')
                    ->whereColumn('device.scope', 'grants.recipient_scope')
                    ->whereColumn('card.digest', 'grants.recipient_digest')
                    ->whereNull('device.revoked_at')->whereNull('card.revoked_at');
            })
            ->leftJoin('encrypted_collection_entries as entry', 'entry.id', '=', 'grants.collection_entry_id')
            ->when($collectionId !== null, fn ($q) => $q->where('grants.collection_id', $collectionId))
            ->when($entryId !== null, fn ($q) => $q->where('grants.collection_entry_id', $entryId))
            ->where('grants.recipient_id', $actor->id)->where('grants.recipient_scope', $scope)
            ->whereNull('grants.revoked_at')->whereNotNull('grants.presentation_manifest')->whereNull('files.deleted_at')
            ->where('grants.expires_at', '>', now())->whereColumn('grants.download_count', '<', 'grants.download_limit')
            ->where(function ($query): void {
                $query->whereNull('grants.collection_id')->orWhereExists(function ($q): void {
                    $q->selectRaw('1')->from('encrypted_collections as c')
                        ->join('encrypted_collection_entries as e', 'e.collection_id', '=', 'c.id')
                        ->join('encrypted_collection_members as s', 's.id', '=', 'e.contributor_member_id')
                        ->join('encrypted_collection_members as r', 'r.collection_id', '=', 'c.id')
                        ->whereColumn('c.id', 'grants.collection_id')->whereColumn('e.id', 'grants.collection_entry_id')
                        ->whereColumn('s.id', 'grants.collection_sender_id')->whereColumn('r.id', 'grants.collection_recipient_id')
                        ->whereNull('c.revoked_at')->whereNull('e.revoked_at')->whereNull('s.revoked_at')->whereNull('r.revoked_at');
                });
            })
            ->when($collectionId !== null, fn ($q) => $q->orderBy('entry.position'))->orderByDesc('grants.created_at')->orderBy('grants.id')->paginate(30, [
                'grants.id', 'grants.owner_id', 'grants.recipient_id', 'grants.file_id',
                'files.telegram_connection_id as connection_id', 'files.encryption_header as header',
                'grants.sender_fingerprint', 'grants.sender_digest', 'grants.recipient_fingerprint', 'grants.recipient_digest',
                'grants.expires_at', 'grants.download_limit', 'grants.download_count', 'grants.collection_id', 'grants.collection_entry_id', 'grants.collection_sender_id', 'grants.collection_recipient_id', 'entry.position as collection_position',
            ])->through(fn ($row) => [...(array) $row, 'expires_at' => Carbon::parse($row->expires_at)->utc()->format('Y-m-d\TH:i:s\Z'), 'collection_context' => $this->collectionContext($row)])->toArray();
    }

    /** @return list<string>|null */
    private function collectionContext(\stdClass $row): ?array
    {
        return $row->collection_id === null ? null : [$row->collection_id, $row->collection_entry_id, $row->collection_sender_id, $row->collection_recipient_id];
    }

    public function revoke(User $actor, string $scope, string $id): void
    {
        RequireEncryptedGrantCandidate::enforce();
        DB::transaction(function () use ($actor, $scope, $id): void {
            $owner = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->devices->assertScope($owner, $scope);
            $grant = DB::table('encrypted_file_grants')->where('owner_id', $owner->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($grant !== null, 404);
            if ($grant->revoked_at === null) {
                $this->transactions->retire([$id], $owner->id, 'revoked');
            }
        });
    }

    /** All recipient operations share the same locked authorization boundary. */
    private function withGrant(User $actor, string $scope, string $id, Closure $operation): mixed
    {
        RequireEncryptedGrantCandidate::enforce();

        return DB::transaction(function () use ($actor, $scope, $id, $operation): mixed {
            $initial = DB::table('encrypted_file_grants')->where('id', $id)->where('recipient_id', $actor->id)->first(['owner_id', 'recipient_id', 'collection_id']);
            abort_unless($initial !== null, 404);
            [$owner, $recipient] = $this->accounts((int) $initial->owner_id, (int) $initial->recipient_id);
            $this->devices->assertScope($recipient, $scope);
            if ($initial->collection_id !== null) {
                $this->collections->lockActiveCollection($initial->collection_id);
            }
            $grant = DB::table('encrypted_file_grants')->where('id', $id)->where('recipient_id', $recipient->id)->lockForUpdate()->first();
            abort_unless($grant && $grant->collection_id === $initial->collection_id && (int) $grant->owner_id === $owner->id && $grant->revoked_at === null && is_string($grant->presentation_manifest)
                && now()->lt(Carbon::parse($grant->expires_at))
                && hash_equals($grant->owner_scope, $this->devices->scope($owner))
                && hash_equals($grant->recipient_scope, $scope)
                && (int) $grant->download_count < (int) $grant->download_limit, 404);
            $this->contacts->activeDeviceKey($owner, $grant->sender_fingerprint, $grant->sender_digest);
            $key = $this->contacts->activeDeviceKey($recipient, $grant->recipient_fingerprint, $grant->recipient_digest);
            $file = $this->source($owner->id, (int) $grant->file_id);
            abort_unless(hash_equals($grant->snapshot, $this->snapshot($file)), 404);
            if (($context = $this->collectionContext($grant)) !== null) {
                $this->collections->authorizeGrant($context, $owner, $recipient, $file);
            }

            return $operation($grant, $file, $recipient, $key);
        });
    }

    private function binding(User $recipient, string $sessionId): string
    {
        return hash_hmac('sha256', 'roxifile:encrypted-grant-session:1:'.$sessionId.':'.$recipient->getAuthPassword(), (string) config('app.key'));
    }

    /** @return array<string, mixed> */
    public function challenge(User $actor, string $scope, string $sessionId, string $id, string $operation): array
    {
        abort_unless(in_array($operation, ['prepare', 'status', 'key', 'download'], true), 404);

        return $this->withGrant($actor, $scope, $id, function ($grant, File $file, User $recipient, string $publicKey) use ($scope, $sessionId, $id, $operation): array {
            abort_unless($this->devices->available(), 503);
            $der = base64_decode($publicKey, true);
            abort_unless(is_string($der) && hash_equals($grant->recipient_fingerprint, hash('sha256', $der)), 404);
            $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($publicKey, 64, "\n")."-----END PUBLIC KEY-----\n");
            abort_unless($key !== false, 404);
            $details = openssl_pkey_get_details($key);
            abort_unless($details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] === 3072 && ($details['rsa']['e'] ?? null) === "\x01\x00\x01", 404);
            $binding = $this->binding($recipient, $sessionId);
            $challenges = DB::table('encrypted_grant_challenges')->where('grant_id', $id);
            (clone $challenges)->where('expires_at', '<=', now())->delete();
            (clone $challenges)->where('session_binding', $binding)->where('operation', $operation)->delete();
            abort_if($challenges->count() >= 10, 409);
            $challengeId = (string) Str::uuid();
            $secret = random_bytes(32);
            abort_unless(openssl_public_encrypt($secret, $ciphertext, $key, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'), 503);
            $proof = hash_hmac('sha256', 'roxifile:encrypted-grant-proof:v1:'.$id.':'.$challengeId.':'.$operation.':'.$scope.':'.$grant->recipient_fingerprint, $secret);
            DB::table('encrypted_grant_challenges')->insert([
                'id' => $challengeId, 'grant_id' => $id, 'operation' => $operation, 'session_binding' => $binding,
                'proof_hash' => hash('sha256', $proof), 'expires_at' => now()->addMinutes(2),
            ]);

            return ['challenge_id' => $challengeId, 'ciphertext' => base64_encode($ciphertext)];
        });
    }

    /** @return array<string, mixed>|StreamedResponse */
    public function access(User $actor, string $scope, string $sessionId, string $id, string $operation, EncryptedGrantData $data): array|StreamedResponse
    {
        abort_unless(in_array($operation, ['prepare', 'status', 'key', 'download'], true), 404);
        // Consume in a separate transaction: failed proofs and failed operations cannot replay.
        $accepted = $this->withGrant($actor, $scope, $id, function ($grant, File $file, User $recipient) use ($id, $operation, $sessionId, $data): ?string {
            return $this->transactions->consumeProof($id, $data->attributes['challenge_id'], $operation, $this->binding($recipient, $sessionId), $data->attributes['proof']);
        });
        abort_unless($accepted !== null, 422, 'Invalid or expired device proof.');

        // Reauthorize after the proof transaction, including contact rotation, expiry and quotas.
        return $this->withGrant($actor, $scope, $id, function ($grant, File $file, User $recipient) use ($operation, $id, $sessionId, $accepted): array|StreamedResponse {
            abort_unless(hash_equals($accepted, $this->binding($recipient, $sessionId)), 404);
            if ($operation === 'key') {
                $this->audit($id, $recipient->id, 'key_delivered');

                return [
                    'signed_envelope' => $grant->signed_envelope, 'size' => $file->size, 'checksum' => $file->checksum,
                    'presentation_manifest' => $grant->presentation_manifest,
                    'metadata_sidecar' => $grant->metadata_sidecar === null ? null : json_decode($grant->metadata_sidecar, true, flags: JSON_THROW_ON_ERROR),
                ];
            }
            if ($operation === 'prepare') {
                $this->downloads->handle($file, deferDispatch: true);
                $this->audit($id, $recipient->id, 'prepared');

                return ['accepted' => true];
            }
            $prepared = $this->downloads->prepared($file, null);
            $ready = $prepared !== null && $this->downloads->isReady($prepared);
            if ($operation === 'status') {
                return ['ready' => $ready, 'status' => $prepared?->status->value];
            }
            abort_unless($ready, 409, 'Prepare this download first.');

            // Verify the exact prepared ciphertext through one open descriptor. No plaintext,
            // owner operation ID, storage path, filename, range or vault metadata is returned.
            $path = $prepared->metadata['downloaded_path'];
            abort_unless(is_string($path) && preg_match('~^telegram-download/[A-Za-z0-9_-]+$~D', $path), 409);
            try {
                $stream = $this->storage->readStream($path);
            } catch (\Throwable) {
                abort(409, 'Prepared ciphertext is unavailable.');
            }
            try {
                $stat = fstat($stream);
                abort_unless($stat && $stat['size'] === $file->size && fread($stream, 64) === base64_decode($file->encryption_header, true), 409);
                rewind($stream);
                $hash = hash_init('sha256');
                $read = hash_update_stream($hash, $stream, $file->size + 1);
                abort_unless($read === $file->size && hash_equals($file->checksum, hash_final($hash)), 409, 'Prepared ciphertext changed.');
                abort_unless(rewind($stream), 409);
                $this->transactions->chargeDownload($id, $recipient->id);

                return response()->stream(function () use ($stream): void {
                    try {
                        fpassthru($stream);
                    } finally {
                        fclose($stream);
                    }
                }, 200, [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Disposition' => 'attachment; filename="encrypted.roxi"',
                    'Content-Length' => (string) $file->size,
                    'Cache-Control' => 'private, no-store',
                    'Content-Security-Policy' => "sandbox; default-src 'none'",
                    'Accept-Ranges' => 'none',
                ]);
            } catch (\Throwable $exception) {
                fclose($stream);
                throw $exception;
            }
        });
    }
}
