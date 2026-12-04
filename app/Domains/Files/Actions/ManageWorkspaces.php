<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CreateDirectoryData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Services\WorkspaceNotifications;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageWorkspaces
{
    public const ROLES = ['viewer', 'downloader', 'uploader', 'editor', 'manager', 'owner'];

    public function __construct(private readonly CreateDirectory $directories, private readonly WorkspaceNotifications $notifications) {}

    public function permits(string $role, string $minimum): bool
    {
        $rank = array_search($role, self::ROLES, true);
        $required = array_search($minimum, self::ROLES, true);

        return $rank !== false && $required !== false && $rank >= $required;
    }

    public function resolve(User $actor, int $id, string $minimum = 'viewer', bool $lock = false): object
    {
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);
        $workspace = DB::table('workspaces')->where('id', $id)->whereNull('archived_at')
            ->whereNotNull('directory_id')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_if($workspace === null, 404);
        $member = DB::table('workspace_members')->where('workspace_id', $id)->where('user_id', $actor->id)->first();
        abort_if($member === null, 404);
        abort_unless($this->permits($member->role, $minimum), 403);
        abort_unless(User::query()->whereKey($workspace->user_id)->whereNull('deletion_requested_at')->exists(), 404);
        $this->root($workspace);
        $workspace->role = $member->role;
        $workspace->actor_id = $actor->id;
        $workspace->last_read_event_id = (int) $member->last_read_event_id;

        return $workspace;
    }

    public function root(object $workspace): Directory
    {
        return Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($workspace->directory_id);
    }

    /** Check actual ancestry, not a potentially ambiguous pathname prefix. */
    public function directory(object $workspace, ?int $id, string $minimum = 'viewer'): Directory
    {
        $root = $this->root($workspace);
        if ($id === null || $id === $root->id) {
            abort_unless($this->permits($workspace->role, $minimum), 403);

            return $root;
        }
        $directory = Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($id);
        $current = $directory;
        $seen = [];
        while ($current->id !== $root->id) {
            abort_if($current->parent_id === null || isset($seen[$current->id]), 404);
            $seen[$current->id] = true;
            $current = Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($current->parent_id);
        }

        $role = $this->folderRole($workspace, array_keys($seen));
        abort_if($role === 'none', 404);
        abort_unless($this->permits($role, $minimum), 403);

        return $directory;
    }

    /** @param list<int> $ancestors Actual directory IDs, never a path prefix. */
    public function folderRole(object $workspace, array $ancestors): string
    {
        if ($workspace->role === 'owner' || $ancestors === []) {
            return $workspace->role;
        }
        $role = $workspace->role;
        foreach (DB::table('workspace_folder_access_rules')->where('workspace_id', $workspace->id)
            ->where('user_id', $workspace->actor_id)->whereIn('directory_id', $ancestors)->pluck('maximum_role') as $maximum) {
            if ($maximum === 'none' || ! $this->permits($role, 'viewer') || ! $this->permits($maximum, 'viewer')) {
                return 'none';
            }
            if (! $this->permits($maximum, $role)) {
                $role = $maximum;
            }
        }

        return $role;
    }

    /** The caller already validated ancestry under the owner lock. */
    public function ancestorIds(object $workspace, Directory $directory): array
    {
        $ids = [];
        while ($directory->id !== (int) $workspace->directory_id) {
            abort_if($directory->parent_id === null || in_array($directory->id, $ids, true), 404);
            $ids[] = $directory->id;
            $directory = Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($directory->parent_id);
        }

        return $ids;
    }

    public function effectiveFolderRole(object $workspace, Directory $directory): string
    {
        return $this->folderRole($workspace, $this->ancestorIds($workspace, $directory));
    }

    /** Apply direct child restrictions before pagination to avoid leaking hidden names or counts. */
    public function visibleChildren(object $workspace, Directory $directory): HasMany
    {
        $children = $directory->children()->where('user_id', $workspace->user_id)->where('purging', false);
        if ($workspace->role !== 'owner') {
            $children->whereNotIn('id', DB::table('workspace_folder_access_rules')->where('workspace_id', $workspace->id)
                ->where('user_id', $workspace->actor_id)->where('maximum_role', 'none')->select('directory_id'));
        }

        return $children;
    }

    /** Serialize delegated operations with membership changes and directory moves. */
    public function locked(User $actor, int $id, string $minimum, Closure $callback): mixed
    {
        $initial = $this->resolve($actor, $id, $minimum);

        return DB::transaction(function () use ($actor, $id, $minimum, $callback, $initial): mixed {
            User::query()->whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
            $workspace = $this->resolve($actor, $id, $minimum, true);

            return $callback($workspace);
        });
    }

    public function connection(object $workspace): TelegramConnection
    {
        return TelegramConnection::query()->where('user_id', $workspace->user_id)
            ->where('encryption_mode', 'none')->where('status', 'connected')->findOrFail($workspace->telegram_connection_id);
    }

    public function create(User $actor, array $data): int
    {
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);

        return DB::transaction(function () use ($actor, $data): int {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (DB::table('workspaces')->where('user_id', $actor->id)->whereNull('archived_at')->count() >= 50) {
                throw ValidationException::withMessages(['name' => __('Archive an existing workspace before creating another.')]);
            }
            $connection = TelegramConnection::query()->where('user_id', $actor->id)->where('encryption_mode', 'none')->where('status', 'connected')->findOrFail($data['connection_id']);
            $root = isset($data['directory_id'])
                ? Directory::query()->where('user_id', $actor->id)->where('purging', false)->findOrFail($data['directory_id'])
                : $this->directories->handle($actor, new CreateDirectoryData($data['name'], null));
            if (DB::table('workspaces')->where('directory_id', $root->id)->whereNull('archived_at')->exists()) {
                throw ValidationException::withMessages(['directory_id' => __('This folder already has an active workspace.')]);
            }
            $id = DB::table('workspaces')->insertGetId([
                'user_id' => $actor->id, 'directory_id' => $root->id, 'telegram_connection_id' => $connection->id,
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('workspace_members')->insert(['workspace_id' => $id, 'user_id' => $actor->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
            $this->event($id, $actor->id, 'workspace_created');

            return $id;
        });
    }

    public function update(User $actor, int $id, array $data): void
    {
        $this->locked($actor, $id, 'owner', function (object $workspace) use ($actor, $id, $data): void {
            $connection = TelegramConnection::query()->where('user_id', $actor->id)->where('encryption_mode', 'none')->where('status', 'connected')->findOrFail($data['connection_id']);
            DB::table('workspaces')->where('id', $id)->update(['name' => $data['name'], 'description' => $data['description'] ?? null, 'telegram_connection_id' => $connection->id, 'updated_at' => now()]);
            $this->event($id, $actor->id, 'workspace_updated');
        });
    }

    public function archive(User $actor, int $id): void
    {
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);
        // A deleted root must not prevent the owner archiving a stale workspace.
        DB::transaction(function () use ($actor, $id): void {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $workspace = DB::table('workspaces')->where('id', $id)->where('user_id', $actor->id)->lockForUpdate()->first();
            abort_if($workspace === null, 404);
            if ($workspace->archived_at === null) {
                DB::table('workspaces')->where('id', $id)->update(['archived_at' => now(), 'updated_at' => now()]);
                DB::table('workspace_invitations')->where('workspace_id', $id)->where('state', 'pending')->update(['state' => 'revoked', 'responded_at' => now(), 'updated_at' => now()]);
                $this->event($id, $actor->id, 'workspace_archived');
            }
        });
    }

    public function setMember(User $actor, int $id, array $data): ?int
    {
        return $this->locked($actor, $id, 'manager', function (object $workspace) use ($actor, $id, $data): ?int {
            abort_unless(in_array($data['role'], array_slice(self::ROLES, 0, -1), true), 403);
            $recipient = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])
                ->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->first();
            if ($recipient === null || $recipient->id === (int) $workspace->user_id) {
                throw ValidationException::withMessages(['email' => __('Choose a verified account other than the workspace owner.')]);
            }
            $query = DB::table('workspace_members')->where('workspace_id', $id)->where('user_id', $recipient->id);
            $previous = $query->first();
            $pending = DB::table('workspace_invitations')->where('workspace_id', $id)->where('recipient_id', $recipient->id)->where('state', 'pending');
            abort_if($workspace->role !== 'owner' && ($data['role'] === 'manager' || $previous?->role === 'manager'
                || (clone $pending)->where('role', 'manager')->where('expires_at', '>', now())->exists()), 403);
            if ($previous !== null) {
                $query->update(['role' => $data['role'], 'updated_at' => now()]);
                if (! $this->permits($data['role'], 'manager')) {
                    $this->revokeIssuedInvitations($id, $recipient->id);
                }
                $this->event($id, $actor->id, 'member_updated');

                return null;
            }
            $existing = (clone $pending)->where('expires_at', '>', now())->first();
            if ($existing !== null && $existing->role === $data['role'] && (int) $existing->inviter_id === $actor->id) {
                return (int) $existing->id;
            }
            // Reissuing an invitation invalidates the old identifier. A stale
            // acceptance can never silently accept a changed role.
            $pending->update(['state' => 'revoked', 'responded_at' => now(), 'updated_at' => now()]);
            $reserved = DB::table('workspace_members')->where('workspace_id', $id)->count()
                + DB::table('workspace_invitations')->where('workspace_id', $id)->where('state', 'pending')->where('expires_at', '>', now())->count();
            if ($reserved >= 100) {
                throw ValidationException::withMessages(['email' => __('This workspace has reached its member limit.')]);
            }
            $invitation = DB::table('workspace_invitations')->insertGetId([
                'workspace_id' => $id, 'recipient_id' => $recipient->id, 'inviter_id' => $actor->id,
                'role' => $data['role'], 'state' => 'pending', 'expires_at' => now()->addDays(7),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, $actor->id, 'invitation_created', invitation: $invitation);

            return $invitation;
        });
    }

    private function revokeIssuedInvitations(int $workspace, int $inviter): void
    {
        DB::table('workspace_invitations')->where('workspace_id', $workspace)->where('inviter_id', $inviter)
            ->where('state', 'pending')->update(['state' => 'revoked', 'responded_at' => now(), 'updated_at' => now()]);
    }

    public function respondToInvitation(User $actor, int $invitation, string $decision): void
    {
        abort_unless(in_array($decision, ['accept', 'decline'], true), 422);
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);
        $initial = DB::table('workspace_invitations as i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
            ->where('i.id', $invitation)->where('i.recipient_id', $actor->id)->first(['w.user_id', 'i.workspace_id']);
        abort_if($initial === null, 404);

        DB::transaction(function () use ($actor, $invitation, $decision, $initial): void {
            // Same lock order as membership mutations and delegated file operations.
            User::query()->whereKey($initial->user_id)->whereNull('deletion_requested_at')->lockForUpdate()->firstOrFail();
            $workspace = DB::table('workspaces')->where('id', $initial->workspace_id)->whereNull('archived_at')->lockForUpdate()->first();
            abort_if($workspace === null, 404);
            $this->root($workspace);
            $row = DB::table('workspace_invitations')->where('id', $invitation)->where('recipient_id', $actor->id)
                ->where('workspace_id', $workspace->id)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless(User::query()->whereKey($actor->id)->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->exists(), 403);
            $members = DB::table('workspace_members')->where('workspace_id', $workspace->id);
            if ($row->state === 'accepted' && $decision === 'accept' && (clone $members)->where('user_id', $actor->id)->exists()) {
                return;
            }
            if ($row->state === 'declined' && $decision === 'decline') {
                return;
            }
            abort_unless($row->state === 'pending' && Carbon::parse($row->expires_at)->isFuture(), 409);
            if ($decision === 'accept') {
                $inviter = (clone $members)->where('user_id', $row->inviter_id)->value('role');
                abort_unless(is_string($inviter) && $this->permits($inviter, 'manager')
                    && ($row->role !== 'manager' || $inviter === 'owner')
                    && in_array($row->role, array_slice(self::ROLES, 0, -1), true)
                    && User::query()->whereKey($row->inviter_id)->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->exists(), 409);
                abort_if((clone $members)->where('user_id', $actor->id)->exists() || (clone $members)->count() >= 100, 409);
                DB::table('workspace_members')->insert([
                    'workspace_id' => $workspace->id, 'user_id' => $actor->id, 'role' => $row->role,
                    'last_read_event_id' => (int) DB::table('workspace_events')->where('workspace_id', $workspace->id)->max('id'),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('workspace_invitations')->where('id', $invitation)->update([
                'state' => $decision === 'accept' ? 'accepted' : 'declined', 'responded_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($workspace->id, $actor->id, $decision === 'accept' ? 'invitation_accepted' : 'invitation_declined', invitation: $invitation);
        }, 3);
    }

    public function revokeInvitation(User $actor, int $id, int $invitation): void
    {
        $this->locked($actor, $id, 'manager', function (object $workspace) use ($actor, $id, $invitation): void {
            $query = DB::table('workspace_invitations')->where('workspace_id', $id)->where('id', $invitation);
            $row = $query->first();
            abort_if($row === null, 404);
            abort_if($row->role === 'manager' && $workspace->role !== 'owner', 403);
            if ($row->state === 'revoked') {
                return;
            }
            abort_unless($row->state === 'pending', 409);
            $query->update(['state' => 'revoked', 'responded_at' => now(), 'updated_at' => now()]);
            $this->event($id, $actor->id, 'invitation_revoked');
        });
    }

    public function receivedInvitations(User $actor): array
    {
        return DB::table('workspace_invitations as i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
            ->join('directories as d', 'd.id', '=', 'w.directory_id')->join('users as u', 'u.id', '=', 'w.user_id')
            ->where('i.recipient_id', $actor->id)->where('i.state', 'pending')->where('i.expires_at', '>', now())
            ->whereNull('w.archived_at')->whereNull('d.deleted_at')->where('d.purging', false)->whereNull('u.deletion_requested_at')
            ->orderByDesc('i.id')->limit(100)->get(['i.id', 'w.name as workspace_name', 'u.name as owner_name', 'i.role', 'i.expires_at'])->all();
    }

    public function pendingInvitations(object $workspace): array
    {
        if (! $this->permits($workspace->role, 'manager')) {
            return [];
        }

        return DB::table('workspace_invitations as i')->join('users as u', 'u.id', '=', 'i.recipient_id')
            ->where('i.workspace_id', $workspace->id)->where('i.state', 'pending')->where('i.expires_at', '>', now())
            ->whereNull('u.deletion_requested_at')->whereNotNull('u.email_verified_at')
            ->orderByDesc('i.id')->limit(100)->get(['i.id', 'u.name', 'u.email', 'i.role', 'i.expires_at'])->all();
    }

    public function removeMember(User $actor, int $id, int $member): void
    {
        $this->locked($actor, $id, $member === $actor->id ? 'viewer' : 'manager', function (object $workspace) use ($actor, $id, $member): void {
            $query = DB::table('workspace_members')->where('workspace_id', $id)->where('user_id', $member);
            $target = $query->first();
            abort_if($target === null, 404);
            abort_if($target->role === 'owner' || ($target->role === 'manager' && $workspace->role !== 'owner' && $member !== $actor->id), 403);
            $query->delete();
            $this->revokeIssuedInvitations($id, $member);
            $this->event($id, $actor->id, 'member_removed');
        });
    }

    public function event(int $id, int $actor, string $event, ?int $file = null, ?string $body = null, ?int $invitation = null, ?int $directory = null, ?int $subject = null, ?string $maximumRole = null): void
    {
        DB::table('workspace_events')->insert(['workspace_id' => $id, 'actor_id' => $actor, 'event' => $event, 'file_id' => $file, 'directory_id' => $directory, 'subject_user_id' => $subject, 'maximum_role' => $maximumRole, 'body' => $body, 'created_at' => now()]);
        $this->notifications->record($id, $actor, $event, $invitation);
    }

    public function comment(User $actor, int $id, string $body): void
    {
        $this->locked($actor, $id, 'viewer', fn () => $this->event($id, $actor->id, 'comment', null, $body));
    }

    public function markRead(User $actor, int $id, int $through): void
    {
        $this->locked($actor, $id, 'viewer', function () use ($actor, $id, $through): void {
            $latest = (int) DB::table('workspace_events')->where('workspace_id', $id)->max('id');
            DB::table('workspace_members')->where('workspace_id', $id)->where('user_id', $actor->id)
                ->where('last_read_event_id', '<', min($through, $latest))->update(['last_read_event_id' => min($through, $latest)]);
        });
    }

    public function index(User $actor): array
    {
        $workspaces = DB::table('workspace_members as m')->join('workspaces as w', 'w.id', '=', 'm.workspace_id')
            ->leftJoin('directories as d', 'd.id', '=', 'w.directory_id')
            ->join('users as u', 'u.id', '=', 'w.user_id')
            ->where('m.user_id', $actor->id)->whereNull('w.archived_at')
            ->where(fn ($q) => $q->where('w.user_id', $actor->id)->orWhere(fn ($active) => $active->whereNotNull('d.id')->whereNull('d.deleted_at')->where('d.purging', false)->whereNull('u.deletion_requested_at')))
            ->select('w.id', 'w.name', 'w.description', 'm.role', 'w.directory_id', 'w.telegram_connection_id', 'd.deleted_at', 'd.purging')
            ->selectSub(DB::table('workspace_events as e')->whereColumn('e.workspace_id', 'w.id')->whereColumn('e.id', '>', 'm.last_read_event_id')->where(fn ($q) => $q->whereNull('e.actor_id')->orWhere('e.actor_id', '!=', $actor->id))->selectRaw('COUNT(*)'), 'unread')
            ->orderBy('w.name')->orderBy('w.id')->paginate(30)->through(fn ($row) => [
                'id' => $row->id, 'name' => $row->name, 'description' => $row->description, 'role' => $row->role,
                'unread' => (int) $row->unread, 'available' => $row->directory_id !== null && $row->deleted_at === null && ! $row->purging,
                'connection_id' => $row->role === 'owner' ? $row->telegram_connection_id : null,
            ]);

        return ['workspaces' => $workspaces, 'connections' => $this->connections($actor), 'invitations' => $this->receivedInvitations($actor)];
    }

    public function connections(User $actor): array
    {
        return TelegramConnection::query()->where('user_id', $actor->id)->where('status', 'connected')->where('encryption_mode', 'none')
            ->orderBy('name')->get(['id', 'name'])->toArray();
    }

    public function members(object $workspace): array
    {
        $query = DB::table('workspace_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $workspace->id)->orderBy('u.name')->select('u.id', 'u.name', 'm.role');
        if ($this->permits($workspace->role, 'manager')) {
            $query->addSelect('u.email');
        }

        return $query->get()->all();
    }

    public function events(object $workspace): array
    {
        return DB::table('workspace_events as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.workspace_id', $workspace->id)->orderByDesc('e.id')->limit(100)
            ->get(['e.id', 'e.event', 'e.body', 'e.created_at', 'u.name as actor'])->all();
    }
}
