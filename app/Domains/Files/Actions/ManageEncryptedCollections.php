<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Models\User;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ManageEncryptedCollections
{
    public function __construct(private readonly ManageSharingDevices $devices) {}

    private function verify(User $user, string $scope): void
    {
        RequireEncryptedGrantCandidate::enforce();
        abort_unless($user->hasVerifiedEmail() && $user->deletion_requested_at === null, 403);
        $this->devices->assertScope($user, $scope);
    }

    public function lockActiveCollection(string $id): object
    {
        RequireEncryptedGrantCandidate::enforce();
        $row = DB::table('encrypted_collections')->where('id', $id)->whereNull('revoked_at')->lockForUpdate()->first();
        abort_unless($row, 404);
        $owner = User::query()->whereKey($row->owner_id)->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->first();
        abort_unless($owner, 404);
        $this->member($row, $owner);

        return $row;
    }

    private function member(object $collection, User $user, ?string $id = null): object
    {
        $row = DB::table('encrypted_collection_members')->where('collection_id', $collection->id)
            ->where('user_id', $user->id)->whereNull('revoked_at')->where('account_scope', $this->devices->scope($user))
            ->when($id !== null, fn ($query) => $query->where('id', $id))->first();
        abort_unless($row && $user->hasVerifiedEmail() && $user->deletion_requested_at === null, 404);

        return $row;
    }

    private function insertMember(object $collection, User $user, string $role): string
    {
        $id = (string) Str::uuid();
        DB::table('encrypted_collection_members')->insert([
            'id' => $id, 'collection_id' => $collection->id, 'user_id' => $user->id,
            'role' => $role, 'account_scope' => $this->devices->scope($user), 'created_at' => now(),
        ]);

        return $id;
    }

    public function create(User $actor, string $scope, array $data): array
    {
        $this->verify($actor, $scope);

        return DB::transaction(function () use ($actor, $scope, $data): array {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->verify($actor, $scope);
            $kind = $data['kind'];
            $root = $data['root_id'] ?? null;
            abort_unless(in_array($kind, ['folder', 'workspace', 'playlist'], true), 422);
            abort_unless(($kind === 'playlist') === ($root === null), 422);
            if ($root !== null) {
                Directory::query()->where('user_id', $actor->id)->where('purging', false)->findOrFail($root);
            }
            abort_if(DB::table('encrypted_collections')->where('owner_id', $actor->id)->count() >= 100, 409);
            $id = (string) Str::uuid();
            DB::table('encrypted_collections')->insert(['id' => $id, 'owner_id' => $actor->id, 'kind' => $kind, 'root_id' => $root, 'label' => $data['label'], 'created_at' => now()]);
            $this->insertMember((object) ['id' => $id], $actor, 'owner');

            return ['id' => $id];
        });
    }

    public function listing(User $actor, string $scope): array
    {
        $this->verify($actor, $scope);

        return DB::table('encrypted_collections as c')->join('encrypted_collection_members as m', 'm.collection_id', '=', 'c.id')
            ->join('users as owner', 'owner.id', '=', 'c.owner_id')->whereNotNull('owner.email_verified_at')->whereNull('owner.deletion_requested_at')
            ->where('m.user_id', $actor->id)->where('m.account_scope', $scope)->whereNull('m.revoked_at')->whereNull('c.revoked_at')
            ->orderBy('c.id')->paginate(30, ['c.id', 'c.kind', 'c.label', 'c.owner_id', 'm.role', 'm.id as member_id'])->toArray();
    }

    public function show(User $actor, string $scope, string $id): array
    {
        $this->verify($actor, $scope);

        return DB::transaction(function () use ($actor, $id): array {
            $collection = $this->lockActiveCollection($id);
            $member = $this->member($collection, $actor);
            // Members can see explicit entry IDs/order and contributor IDs, never source
            // names, locators, vault material or file IDs owned by another member.
            $entries = DB::table('encrypted_collection_entries as e')
                ->join('encrypted_collection_members as m', 'm.id', '=', 'e.contributor_member_id')
                ->where('e.collection_id', $id)->whereNull('e.revoked_at')->whereNull('m.revoked_at')
                ->orderBy('e.position')->orderBy('e.id')->limit(200)
                ->get(['e.id', 'e.position', 'm.user_id as contributor_id', 'e.file_id', 'e.source_playlist_id'])
                ->map(fn ($entry) => [
                    'id' => $entry->id, 'position' => $entry->position, 'contributor_id' => $entry->contributor_id,
                    'file_id' => (int) $entry->contributor_id === $actor->id ? $entry->file_id : null,
                    'source_playlist_id' => (int) $entry->contributor_id === $actor->id ? $entry->source_playlist_id : null,
                ]);
            $members = DB::table('encrypted_collection_members')->where('collection_id', $id)->whereNull('revoked_at')
                ->orderBy('user_id')->limit(100)->get(['id', 'user_id', 'role']);

            return ['id' => $id, 'kind' => $collection->kind, 'label' => $collection->label, 'role' => $member->role,
                'root_id' => $member->role === 'owner' ? $collection->root_id : null, 'member_id' => $member->id,
                'members' => $members, 'entries' => $entries];
        });
    }

    public function invite(User $actor, string $scope, string $id, int $userId, string $role): array
    {
        $this->verify($actor, $scope);

        return DB::transaction(function () use ($actor, $scope, $id, $userId, $role): array {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->verify($actor, $scope);
            $collection = $this->lockActiveCollection($id);
            abort_unless($this->member($collection, $actor)->role === 'owner' && $actor->id !== $userId, 403);
            abort_unless(in_array($role, ['reader', 'contributor'], true) && ($role !== 'contributor' || $collection->kind === 'playlist'), 422);
            $user = User::query()->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->findOrFail($userId);
            $members = DB::table('encrypted_collection_members')->where('collection_id', $id);
            abort_if((clone $members)->where('user_id', $userId)->whereNull('revoked_at')->exists()
                || (clone $members)->whereNull('revoked_at')->count() >= 100 || $members->count() >= 1000, 409);

            return ['id' => $this->insertMember($collection, $user, $role)];
        });
    }

    private function eligible(object $collection, object $member, File $file, ?int $playlist): void
    {
        abort_unless((int) $member->user_id === $file->user_id && in_array($member->role, ['owner', 'contributor'], true)
            && $file->status->value === 'uploaded' && is_string($file->encryption_header)
            && $file->connection?->user_id === $file->user_id
            && in_array($file->connection?->encryption_mode, ['contents', 'contents_and_metadata'], true), 404);
        if ($collection->kind === 'playlist') {
            $source = DB::table('media_playlists')->where('user_id', $file->user_id)->whereNull('smart_rules')->whereNull('media_source_id')->where('id', $playlist)->lockForUpdate()->first();
            abort_unless($source && in_array($file->id, array_map(intval(...), json_decode($source->file_ids, true, flags: JSON_THROW_ON_ERROR)), true), 404);

            // Protected MIME is not visible to the server. Browser checks media type locally.
            return;
        }
        abort_unless($playlist === null && $member->role === 'owner' && (int) $collection->owner_id === $file->user_id, 404);
        $current = $file->directory_id;
        $seen = [];
        // Validate the entire chain, including ancestors above the collection root.
        $found = false;
        while ($current !== null) {
            abort_if(isset($seen[$current]) || count($seen) >= 256, 404);
            $seen[$current] = true;
            $directory = Directory::query()->where('user_id', $file->user_id)->where('purging', false)->findOrFail($current);
            $found = $found || $directory->id === (int) $collection->root_id;
            $current = $directory->parent_id;
        }
        abort_unless($found, 404);
    }

    public function add(User $actor, string $scope, string $id, int $fileId, ?int $playlist): array
    {
        $this->verify($actor, $scope);

        return DB::transaction(function () use ($actor, $scope, $id, $fileId, $playlist): array {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->verify($actor, $scope);
            $collection = $this->lockActiveCollection($id);
            $member = $this->member($collection, $actor);
            $file = File::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($fileId);
            $this->eligible($collection, $member, $file, $playlist);
            $entries = DB::table('encrypted_collection_entries')->where('collection_id', $id);
            abort_if((clone $entries)->where('file_id', $fileId)->whereNull('revoked_at')->exists()
                || (clone $entries)->whereNull('revoked_at')->count() >= 200 || $entries->count() >= 2000, 409);
            $entry = (string) Str::uuid();
            DB::table('encrypted_collection_entries')->insert(['id' => $entry, 'collection_id' => $id,
                'contributor_member_id' => $member->id, 'file_id' => $fileId, 'source_playlist_id' => $playlist,
                'position' => ((int) $entries->max('position')) + 1, 'created_at' => now()]);

            return ['id' => $entry];
        });
    }

    /** Caller is inside the grant transaction with owner/recipient account locks. */
    public function authorizeGrant(array $context, User $owner, User $recipient, File $file): void
    {
        RequireEncryptedGrantCandidate::enforce();
        abort_unless(array_is_list($context) && count($context) === 4, 404);
        [$collectionId, $entryId, $contributorId, $recipientId] = $context;
        $collection = $this->lockActiveCollection($collectionId);
        abort_unless(User::query()->whereKey($collection->owner_id)->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->exists(), 404);
        $sender = $this->member($collection, $owner, $contributorId);
        $this->member($collection, $recipient, $recipientId);
        $entry = DB::table('encrypted_collection_entries')->where('id', $entryId)->where('collection_id', $collectionId)
            ->where('contributor_member_id', $sender->id)->where('file_id', $file->id)->whereNull('revoked_at')->first();
        abort_unless($entry, 404);
        $this->eligible($collection, $sender, $file, $entry->source_playlist_id === null ? null : (int) $entry->source_playlist_id);
    }

    /** Tombstones are never reused. Removal invalidates all grants for that generation. */
    public function retire(User $actor, string $scope, string $id, string $kind, ?string $target): void
    {
        $this->verify($actor, $scope);
        DB::transaction(function () use ($actor, $scope, $id, $kind, $target): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->verify($actor, $scope);
            $collection = $this->lockActiveCollection($id);
            $member = $this->member($collection, $actor);
            if ($kind === 'collection') {
                abort_unless($member->role === 'owner', 403);
                DB::table('encrypted_collections')->where('id', $id)->update(['revoked_at' => now()]);
                $this->eraseGrants($actor->id, $id, 'collection', null);

                return;
            }
            if ($kind === 'member') {
                $row = DB::table('encrypted_collection_members')->where('collection_id', $id)->where('id', $target)->whereNull('revoked_at')->first();
                abort_unless($row && $row->role !== 'owner' && ($member->role === 'owner' || $row->id === $member->id), 404);
                DB::table('encrypted_collection_members')->where('id', $row->id)->update(['revoked_at' => now()]);
                DB::table('encrypted_collection_entries')->where('contributor_member_id', $row->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $this->eraseGrants($actor->id, $id, 'member', $row->id);

                return;
            }
            abort_unless($kind === 'entry', 404);
            $entry = DB::table('encrypted_collection_entries')->where('collection_id', $id)->where('id', $target)->whereNull('revoked_at')->first();
            abort_unless($entry && ($member->role === 'owner' || $entry->contributor_member_id === $member->id), 404);
            DB::table('encrypted_collection_entries')->where('id', $entry->id)->update(['revoked_at' => now()]);
            $this->eraseGrants($actor->id, $id, 'entry', $entry->id);
        });
    }

    private function eraseGrants(int $actor, string $collectionId, string $kind, ?string $target): void
    {
        $grants = DB::table('encrypted_file_grants')->where('collection_id', $collectionId)->whereNull('revoked_at');
        if ($kind === 'member') {
            $grants->where(fn ($q) => $q->where('collection_sender_id', $target)->orWhere('collection_recipient_id', $target));
        } elseif ($kind === 'entry') {
            $grants->where('collection_entry_id', $target);
        }
        // Stable order and bounded chunks limit memory and parameter count.
        $grants->select('id')->orderBy('id')->lockForUpdate()->chunkById(100, function ($rows) use ($actor): void {
            $ids = $rows->pluck('id');
            DB::table('encrypted_file_grants')->whereIn('id', $ids)->update(['revoked_at' => now(), 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null]);
            DB::table('encrypted_grant_challenges')->whereIn('grant_id', $ids)->delete();
            DB::table('encrypted_grant_events')->insert($ids->map(fn ($id) => ['grant_id' => $id, 'actor_id' => $actor, 'event' => 'collection_retired', 'created_at' => now()])->all());
        });
    }
}
