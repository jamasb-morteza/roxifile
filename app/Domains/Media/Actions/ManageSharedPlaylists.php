<?php

namespace App\Domains\Media\Actions;

use App\Domains\Files\Actions\ManageFileShares;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Data\SharedPlaylistData;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageSharedPlaylists
{
    public function __construct(private readonly SharedPlaylistTracks $tracks, private readonly ManageMediaLibrary $library, private readonly SyncChatMusic $music) {}

    private function verified(User $actor): void
    {
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);
    }

    public function resolve(?User $actor, string $token, bool $lock = false, bool $ownerManagement = false): object
    {
        $share = DB::table('shared_playlists')->where('token_hash', hash('sha256', $token))->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $this->authorizeShare($actor, $share, $ownerManagement);
    }

    public function resolveById(User $actor, int $id, bool $lock = false): object
    {
        return $this->authorizeShare($actor, DB::table('shared_playlists')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first(), false);
    }

    private function authorizeShare(?User $actor, ?object $share, bool $ownerManagement): object
    {
        if ($actor !== null) {
            $this->verified($actor);
        }
        abort_if($share === null || $share->revoked_at !== null, 404);
        $owner = $actor !== null && (int) $share->user_id === $actor->id;
        abort_unless(User::query()->whereKey($share->user_id)->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->exists(), 404);
        abort_if($actor === null && (! $share->allow_guests || $share->visibility === 'private'), 404);
        $member = $actor === null ? null : DB::table('shared_playlist_members')->where('shared_playlist_id', $share->id)->where('user_id', $actor->id)->value('role');
        abort_if(! $owner && $member === null && $share->visibility === 'private', 404);
        abort_if(! ($owner && $ownerManagement) && $share->expires_at !== null && now()->gte(Carbon::parse($share->expires_at)), 404);
        $share->role = $owner ? 'owner' : ($member ?? 'listener');
        $share->member = $owner || $member !== null;

        return $share;
    }

    private function editAllowed(object $share): void
    {
        abort_unless(in_array($share->role, ['owner', 'collaborator'], true), 403);
    }

    private function ownerAllowed(object $share): void
    {
        abort_unless($share->role === 'owner', 403);
    }

    private function bump(object $share): void
    {
        DB::table('shared_playlists')->where('id', $share->id)->increment('revision', 1, ['updated_at' => now()]);
    }

    public function save(User $actor, SharedPlaylistData $data, ?string $token = null): array
    {
        $this->verified($actor);

        return DB::transaction(function () use ($actor, $data, $token): array {
            $values = $data->attributes;
            $guests = $values['visibility'] !== 'private' && ($values['allow_guests'] ?? false);
            $attributes = ['allow_guests' => $guests, 'name' => $values['name'], 'description' => $values['description'] ?? null, 'visibility' => $values['visibility'], 'expires_at' => empty($values['expires_at']) ? null : Carbon::parse($values['expires_at'])->utc(), 'updated_at' => now()];
            if ($token === null) {
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if (DB::table('shared_playlists')->where('user_id', $actor->id)->whereNull('revoked_at')->count() >= 50) {
                    throw ValidationException::withMessages(['name' => __('Revoke an existing shared playlist before creating another.')]);
                }
                $source = DB::table('media_playlists')->where('user_id', $actor->id)->where('id', $values['source_playlist_id'])->first();
                abort_if($source === null, 404);
                if ($source->smart_rules !== null) {
                    $source = $this->snapshotSmart($actor, $source);
                }
                $token = bin2hex(random_bytes(32));
                $id = DB::table('shared_playlists')->insertGetId([...$attributes, 'user_id' => $actor->id, 'source_playlist_id' => $source->id, 'token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token), 'created_at' => now()]);
                $share = (object) ['id' => $id];
                $candidates = collect($this->tracks->candidates($actor, $source->id));
                $this->tracks->append($share, $actor, $source->id, $candidates->where('kind', 'file')->pluck('id')->all(), $candidates->where('kind', 'chat')->pluck('id')->all());
            } else {
                $share = $this->resolve($actor, $token, true, true);
                $this->ownerAllowed($share);
                $visibility = ['private' => 0, 'unlisted' => 1, 'public' => 2];
                if (! array_key_exists('allow_guests', $values)) {
                    $attributes['allow_guests'] = $values['visibility'] !== 'private' && (bool) $share->allow_guests;
                }
                if (($visibility[$values['visibility']] > $visibility[$share->visibility] || ($attributes['allow_guests'] && ! $share->allow_guests))
                    && DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('user_id', '!=', $actor->id)->exists()) {
                    throw ValidationException::withMessages(['visibility' => __('Remove contributed tracks before expanding playlist visibility.')]);
                }
                DB::table('shared_playlists')->where('id', $share->id)->update($attributes);
            }

            return $this->serialize(DB::table('shared_playlists')->find($share->id));
        });
    }

    public function revoke(User $actor, string $token): void
    {
        DB::transaction(function () use ($actor, $token): void {
            $share = $this->resolve($actor, $token, true, true);
            $this->ownerAllowed($share);
            DB::table('shared_playlists')->where('id', $share->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
        });
    }

    public function member(User $actor, string $token, SharedPlaylistData $data): void
    {
        DB::transaction(function () use ($actor, $token, $data): void {
            $share = $this->resolve($actor, $token, true, true);
            $this->ownerAllowed($share);
            $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($data->attributes['email'])])->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->first();
            if ($user === null || $user->id === $actor->id) {
                throw ValidationException::withMessages(['email' => __('Choose a verified account other than your own.')]);
            }
            $query = DB::table('shared_playlist_members')->where('shared_playlist_id', $share->id);
            if (! (clone $query)->where('user_id', $user->id)->exists() && $query->count() >= 100) {
                throw ValidationException::withMessages(['email' => __('This playlist has reached its member limit.')]);
            }
            DB::table('shared_playlist_members')->upsert([['shared_playlist_id' => $share->id, 'user_id' => $user->id, 'role' => $data->attributes['role']]], ['shared_playlist_id', 'user_id'], ['role']);
        });
    }

    public function removeMember(User $actor, string $token, int $member): void
    {
        DB::transaction(function () use ($actor, $token, $member): void {
            $share = $this->resolve($actor, $token, true, true);
            abort_unless($share->role === 'owner' || $actor->id === $member, 403);
            abort_if((int) $share->user_id === $member, 403);
            DB::table('shared_playlist_members')->where('shared_playlist_id', $share->id)->where('user_id', $member)->delete();
            DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('user_id', $member)->delete();
            DB::table('shared_playlist_reactions')->where('shared_playlist_id', $share->id)->where('user_id', $member)->delete();
            $this->bump($share);
        });
    }

    public function add(User $actor, string $token, SharedPlaylistData $data): void
    {
        DB::transaction(function () use ($actor, $token, $data): void {
            $share = $this->resolve($actor, $token, true);
            $this->editAllowed($share);
            $v = $data->attributes;
            if ($share->allow_guests && ! ($v['may_share_with_guests'] ?? false)) {
                throw ValidationException::withMessages(['may_share_with_guests' => __('Confirm anonymous listening access before contributing tracks.')]);
            }
            $this->tracks->append($share, $actor, $v['source_playlist_id'], $v['file_ids'], $v['chat_track_ids']);
            $this->bump($share);
        });
    }

    public function remove(User $actor, string $token, int $id): void
    {
        DB::transaction(function () use ($actor, $token, $id): void {
            $share = $this->resolve($actor, $token, true);
            $entry = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('id', $id)->first();
            abort_if($entry === null, 404);
            abort_unless((int) $entry->user_id === $actor->id || in_array($share->role, ['owner', 'collaborator'], true), 403);
            DB::table('shared_playlist_entries')->where('id', $id)->delete();
            $this->bump($share);
        });
    }

    public function copyPermission(User $actor, string $token, int $entry, bool $allowed): void
    {
        DB::transaction(function () use ($actor, $token, $entry, $allowed): void {
            $share = $this->resolve($actor, $token, true);
            $row = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('id', $entry)->first();
            abort_if($row === null, 404);
            abort_unless((int) $row->user_id === $actor->id, 403);
            if ($allowed) {
                $this->tracks->resolve($row);
            }
            DB::table('shared_playlist_entries')->where('id', $entry)->update(['allow_copy' => $allowed]);
            $this->bump($share);
        });
    }

    public function prune(User $actor, string $token): void
    {
        DB::transaction(function () use ($actor, $token): void {
            $share = $this->resolve($actor, $token, true);
            $this->ownerAllowed($share);
            $available = $this->tracks->available($share)->pluck('id');
            $deleted = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->whereNotIn('id', $available)->delete();
            if ($deleted > 0) {
                $this->bump($share);
            }
        });
    }

    public function order(User $actor, string $token, SharedPlaylistData $data): void
    {
        DB::transaction(function () use ($actor, $token, $data): void {
            $share = $this->resolve($actor, $token, true);
            $this->editAllowed($share);
            $v = $data->attributes;
            abort_unless((int) $share->revision === (int) $v['revision'], 409, 'Playlist changed. Refresh and try again.');
            $visible = $this->tracks->available($share)->pluck('id')->all();
            $ids = array_map(intval(...), $v['entry_ids']);
            abort_unless(count($visible) === count($ids) && array_diff($visible, $ids) === [], 409, 'Playlist changed. Refresh and try again.');
            // Unavailable entries remain hidden, and are sorted after the visible entries.
            $hidden = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->whereNotIn('id', $ids)->orderBy('position')->pluck('id')->all();
            foreach ([...$ids, ...$hidden] as $i => $id) {
                DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('id', $id)->update(['position' => $i + 1]);
            }
            $this->bump($share);
        });
    }

    public function reaction(User $actor, string $token, SharedPlaylistData $data): void
    {
        DB::transaction(function () use ($actor, $token, $data): void {
            $share = $this->resolve($actor, $token, true);
            $v = $data->attributes;
            if ($v !== []) {
                DB::table('shared_playlist_reactions')->upsert([['shared_playlist_id' => $share->id, 'user_id' => $actor->id, ...$v]], ['shared_playlist_id', 'user_id'], array_keys($v));
            }
        });
    }

    public function cloneOwn(User $actor, string $token): int
    {
        $share = $this->resolve($actor, $token);
        $ids = $this->tracks->available($share)->where('contributor_id', $actor->id)->pluck('id');
        $entries = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('user_id', $actor->id)->whereIn('id', $ids)->orderBy('position')->get();
        abort_if($entries->isEmpty(), 422, 'Only tracks you own can be cloned. Follow the playlist to retain access to shared tracks.');

        return DB::transaction(function () use ($actor, $share, $entries): int {
            $id = $this->library->createPlaylist(new UpdateMediaLibraryData($actor->id, ['name' => mb_substr($share->name.' (copy)', 0, 100), 'file_ids' => $entries->pluck('file_id')->filter()->map(intval(...))->values()->all()]));
            foreach ($entries->pluck('media_track_id')->filter() as $track) {
                $this->music->membership($actor, $id, (int) $track, false);
            }

            return $id;
        });
    }

    /** Publish a manual snapshot rather than exposing future rule matches. */
    private function snapshotSmart(User $actor, object $source): object
    {
        $library = $this->library->browse($actor->id);
        $resolved = collect($library['playlists'])->firstWhere('id', (int) $source->id);
        abort_if($resolved === null, 404);
        $ids = array_slice($resolved['file_ids'], 0, 1000);
        $allowed = app(ManageFileShares::class)->eligibleFiles($actor->id)
            ->whereIn('files.id', $ids)->whereIn('file_type', ['audio', 'video'])->where('size', '>', 0)
            ->where(fn ($q) => $q->where('mime_type', 'like', 'audio/%')->orWhere('mime_type', 'like', 'video/%'))->pluck('files.id')->all();
        $ids = array_values(array_intersect($ids, $allowed));
        $chatIds = array_slice($resolved['chat_track_ids'], 0, 1000 - count($ids));
        $id = $this->library->createPlaylist(new UpdateMediaLibraryData($actor->id, ['name' => mb_substr($source->name.' (shared snapshot)', 0, 100), 'file_ids' => $ids]));
        foreach ($chatIds as $track) {
            $this->music->membership($actor, $id, (int) $track, false);
        }

        return $this->tracks->source($actor, $id);
    }

    public function sourceOptions(User $actor, bool $includeSmart = false): array
    {
        return DB::table('media_playlists')->where('user_id', $actor->id)->when(! $includeSmart, fn ($q) => $q->whereNull('smart_rules'))->orderBy('name')->get(['id', 'name'])->all();
    }

    public function listing(User $actor): array
    {
        $this->verified($actor);
        $base = DB::table('shared_playlists as s')->whereNull('s.revoked_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('users as u')->whereColumn('u.id', 's.user_id')->whereNotNull('u.email_verified_at')->whereNull('u.deletion_requested_at'));
        $active = fn ($q) => $q->whereNull('s.expires_at')->orWhere('s.expires_at', '>', now());
        $member = fn ($q) => $q->selectRaw('1')->from('shared_playlist_members as m')->whereColumn('m.shared_playlist_id', 's.id')->where('m.user_id', $actor->id);
        $mine = (clone $base)->where(fn ($q) => $q->where('s.user_id', $actor->id)->orWhere(fn ($q) => $q->where($active)->whereExists($member))->orWhere(fn ($q) => $q->where($active)->where('s.visibility', '!=', 'private')->whereExists(fn ($r) => $r->selectRaw('1')->from('shared_playlist_reactions as r')->whereColumn('r.shared_playlist_id', 's.id')->where('r.user_id', $actor->id)->where('r.following', true))))
            ->orderByDesc('s.id')->paginate(30, ['s.id', 's.name', 's.description', 's.visibility', 's.allow_guests', 's.expires_at', 's.encrypted_token', DB::raw('CASE WHEN s.cover_jpeg IS NULL THEN 0 ELSE 1 END AS has_cover')], 'mine_page')->through(fn ($row) => $this->serialize($row));
        $public = (clone $base)->where('s.visibility', 'public')->where($active)->orderByDesc('s.id')->paginate(30, ['s.id', 's.name', 's.description', 's.visibility', 's.allow_guests', 's.expires_at', 's.encrypted_token', DB::raw('CASE WHEN s.cover_jpeg IS NULL THEN 0 ELSE 1 END AS has_cover')], 'public_page')->through(fn ($row) => $this->serialize($row));

        return ['mine' => $mine, 'publicPlaylists' => $public, 'sources' => $this->sourceOptions($actor, true)];
    }

    public function setCover(User $actor, string $token, ?string $jpeg): void
    {
        DB::transaction(function () use ($actor, $token, $jpeg): void {
            $share = $this->resolve($actor, $token, true, true);
            $this->ownerAllowed($share);
            DB::table('shared_playlists')->where('id', $share->id)->update(['cover_jpeg' => $jpeg, 'updated_at' => now()]);
        });
    }

    public function serialize(object $row): array
    {
        $token = Crypt::decryptString($row->encrypted_token);
        $guests = (bool) $row->allow_guests && $row->visibility !== 'private';

        return ['allow_guests' => $guests, 'guest_url' => $guests ? route('shared-playlist-extras.guest.show', $token) : null,
            'cover_url' => (($row->cover_jpeg ?? null) !== null || (bool) ($row->has_cover ?? false)) ? route('shared-playlist-extras.cover.show', $token) : null,
            'id' => (int) $row->id, 'name' => $row->name, 'description' => $row->description, 'visibility' => $row->visibility, 'expires_at' => $row->expires_at === null ? null : Carbon::parse($row->expires_at)->toIso8601String(), 'url' => route('shared-playlists.show', $token)];
    }

    public function show(User $actor, string $token): array
    {
        $share = $this->resolve($actor, $token, false, true);
        $expired = $share->expires_at !== null && now()->gte(Carbon::parse($share->expires_at));
        $reactions = DB::table('shared_playlist_reactions')->where('shared_playlist_id', $share->id);
        $reaction = (clone $reactions)->where('user_id', $actor->id)->first();
        $members = DB::table('shared_playlist_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.shared_playlist_id', $share->id)->orderBy('u.name');

        $entries = $expired ? collect() : $this->tracks->available($share);
        $unavailable = $share->role === 'owner' && ! $expired
            ? max(0, DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->count() - $entries->count())
            : 0;

        return [
            'unavailable_count' => $unavailable,
            'playlist' => [...$this->serialize($share), 'role' => $share->role, 'member' => $share->member, 'revision' => (int) $share->revision, 'expired' => $expired, 'following' => (bool) ($reaction?->following ?? false), 'liked' => (bool) ($reaction?->liked ?? false), 'likes' => (clone $reactions)->where('liked', true)->count(), 'followers' => (clone $reactions)->where('following', true)->count()],
            'entries' => $entries,
            'members' => $share->role === 'owner' ? $members->get(['u.id', 'u.name', 'u.email', 'm.role']) : [],
            'sources' => in_array($share->role, ['owner', 'collaborator'], true) ? $this->sourceOptions($actor) : [],
            'actor_id' => $actor->id, 'token' => $token,
        ];
    }
}
