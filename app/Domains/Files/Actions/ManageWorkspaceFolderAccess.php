<?php

namespace App\Domains\Files\Actions;

use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageWorkspaceFolderAccess
{
    public const MAXIMUM_ROLES = ['none', 'viewer', 'downloader', 'uploader', 'editor'];

    public function __construct(private readonly ManageWorkspaces $workspaces) {}

    public function list(User $actor, int $workspaceId, int $folderId): array
    {
        return $this->workspaces->locked($actor, $workspaceId, 'owner', function (object $workspace) use ($folderId): array {
            $folder = $this->workspaces->directory($workspace, $folderId);
            abort_if($folder->id === (int) $workspace->directory_id, 403);

            return DB::table('workspace_folder_access_rules as r')->join('users as u', 'u.id', '=', 'r.user_id')
                ->where('r.workspace_id', $workspace->id)->where('r.directory_id', $folder->id)
                ->orderBy('u.name')->orderBy('u.id')->get(['r.user_id', 'u.name', 'r.maximum_role'])->all();
        });
    }

    public function set(User $actor, int $workspaceId, int $folderId, int $memberId, ?string $maximum): void
    {
        $this->workspaces->locked($actor, $workspaceId, 'owner', function (object $workspace) use ($actor, $folderId, $memberId, $maximum): void {
            $folder = $this->workspaces->directory($workspace, $folderId);
            abort_if($folder->id === (int) $workspace->directory_id || $memberId === (int) $workspace->user_id, 403);
            $keys = ['workspace_id' => $workspace->id, 'directory_id' => $folder->id, 'user_id' => $memberId];
            $query = DB::table('workspace_folder_access_rules')->where($keys);
            $previous = $query->value('maximum_role');
            if ($maximum === null) {
                if ($query->delete() === 0) {
                    return;
                }
            } else {
                abort_unless(in_array($maximum, self::MAXIMUM_ROLES, true), 422);
                abort_unless(DB::table('workspace_members')->where('workspace_id', $workspace->id)->where('user_id', $memberId)->exists(), 404);
                if ($previous === $maximum) {
                    return;
                }
                if ($previous === null && DB::table('workspace_folder_access_rules')->where('workspace_id', $workspace->id)->count() >= 1000) {
                    throw ValidationException::withMessages(['maximum_role' => __('This workspace has reached its folder access rule limit.')]);
                }
                DB::table('workspace_folder_access_rules')->upsert([[...$keys, 'maximum_role' => $maximum, 'created_at' => now(), 'updated_at' => now()]], array_keys($keys), ['maximum_role', 'updated_at']);
            }
            $this->workspaces->event($workspace->id, $actor->id, 'folder_access_changed', directory: $folder->id, subject: $memberId, maximumRole: $maximum);
        });
    }
}
