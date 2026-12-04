<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Jobs\DeliverWorkspaceNotification;
use App\Domains\Files\Notifications\WorkspaceActivityNotification;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class WorkspaceNotifications
{
    public const KINDS = ['invitation_created', 'invitation_accepted', 'invitation_declined', 'comment',
        'file_comment_added', 'folder_created', 'folder_renamed', 'folder_moved', 'folder_trashed', 'file_updated', 'file_trashed', 'upload_requested'];

    /** Run inside the originating transaction. A rollback removes the notification too. */
    public function record(int $workspace, int $actor, string $kind, ?int $invitation = null): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            return;
        }
        if ($invitation !== null) {
            $row = DB::table('workspace_invitations')->where('id', $invitation)->where('workspace_id', $workspace)->first();
            if ($row === null) {
                return;
            }
            $ids = $kind === 'invitation_created' ? [$row->recipient_id] : [
                $row->inviter_id, DB::table('workspaces')->where('id', $workspace)->value('user_id'),
            ];
        } else {
            // No notification fan-out for preview/download or audit-only events.
            $ids = DB::table('workspace_members')->where('workspace_id', $workspace)->limit(100)->pluck('user_id')->all();
        }
        $recipients = User::query()->whereIn('id', array_filter($ids))->whereKeyNot($actor)
            ->whereNotNull('email_verified_at')->whereNull('deletion_requested_at')->get();
        foreach ($recipients as $recipient) {
            $notice = new WorkspaceActivityNotification($kind, $workspace, $invitation);
            $notice->id = (string) Str::uuid();
            $recipient->notifyNow($notice, ['database']);
            $id = $notice->id;
            $recipientId = $recipient->id;
            DB::afterCommit(function () use ($id, $recipientId): void {
                try {
                    DeliverWorkspaceNotification::dispatch($recipientId, $id);
                } catch (Throwable) {
                    // In-app history is durable; failed live/email hints must
                    // not turn a committed collaboration action into an error.
                    Log::warning('Workspace notification enqueue failed.');
                }
            });
        }
    }

    public function query(User $user): Builder
    {
        return $user->notifications()->getQuery()->where('type', WorkspaceActivityNotification::TYPE);
    }

    public function snapshot(User $user): array
    {
        $query = $this->query($user);

        return [
            'notifications' => (clone $query)->reorder()->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get()
                ->map(fn ($row) => ['id' => $row->id, 'kind' => $row->data['kind'], 'read' => $row->read_at !== null,
                    'created_at' => $row->created_at->toIso8601String()])->all(),
            'unread' => (clone $query)->whereNull('read_at')->count(),
            'email_enabled' => (bool) $user->workspace_email_notifications,
        ];
    }

    /** Delayed delivery rechecks live authority. History exposed by snapshot is generic. */
    public function eligible(User $user, array $data): bool
    {
        if (! $user->hasVerifiedEmail() || $user->deletion_requested_at !== null
            || ! in_array($data['kind'] ?? null, self::KINDS, true)) {
            return false;
        }
        $workspace = DB::table('workspaces as w')->join('directories as d', 'd.id', '=', 'w.directory_id')
            ->join('users as u', 'u.id', '=', 'w.user_id')->where('w.id', $data['workspace'] ?? 0)
            ->whereNull('w.archived_at')->whereNull('d.deleted_at')->where('d.purging', false)
            ->whereNull('u.deletion_requested_at')->first(['w.id']);
        if ($workspace === null) {
            return false;
        }
        if ($data['kind'] === 'invitation_created') {
            return DB::table('workspace_invitations')->where('id', $data['invitation'] ?? 0)
                ->where('workspace_id', $workspace->id)->where('recipient_id', $user->id)
                ->where('state', 'pending')->where('expires_at', '>', now())->exists();
        }

        return DB::table('workspace_members')->where('workspace_id', $workspace->id)->where('user_id', $user->id)->exists();
    }
}
