<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CreateDirectoryData;
use App\Domains\Files\Data\UpdateFileDescriptionData;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Services\TelegramTempStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AccessWorkspace
{
    public function __construct(
        private readonly ManageWorkspaces $workspaces,
        private readonly ManageFileShares $shares,
        private readonly AccessFileShare $preview,
        private readonly DownloadFile $downloads,
        private readonly TelegramTempStorage $storage,
        private readonly UploadFile $uploads,
        private readonly CreateDirectory $directories,
        private readonly RenameFile $rename,
        private readonly MoveFile $move,
        private readonly UpdateFileDescription $description,
        private readonly DeleteFile $delete,
        private readonly RenameDirectory $renameDirectory,
        private readonly MoveDirectory $moveDirectory,
        private readonly DeleteDirectory $deleteDirectory,
    ) {}

    private function file(object $workspace, int $id, bool $lock = false, string $minimum = 'viewer'): File
    {
        $file = $this->shares->eligibleFiles((int) $workspace->user_id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        abort_if($file->directory_id === null, 404);
        $this->workspaces->directory($workspace, $file->directory_id, $minimum);

        return $file;
    }

    public function copySource(object $workspace, int $id, bool $lock = false): File
    {
        abort_unless($this->workspaces->permits($workspace->role, 'downloader'), 403);

        return $this->file($workspace, $id, $lock, 'downloader');
    }

    public function browse(User $actor, int $id, ?int $directoryId): array
    {
        return $this->workspaces->locked($actor, $id, 'viewer', function (object $workspace) use ($actor, $directoryId): array {
            $directory = $this->workspaces->directory($workspace, $directoryId);
            $files = $this->shares->eligibleFiles((int) $workspace->user_id)->where('directory_id', $directory->id)
                ->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name', 'mime_type', 'size', 'description', 'updated_at'])
                ->through(fn (File $file) => [...$file->only('id', 'name', 'mime_type', 'size', 'description', 'updated_at'), 'can_preview' => $this->preview->canPreview($file)]);
            $effectiveRole = $this->workspaces->effectiveFolderRole($workspace, $directory);
            $folders = $this->workspaces->visibleChildren($workspace, $directory)
                ->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name'], 'folders_page');
            $directRules = $workspace->role === 'owner' ? collect() : DB::table('workspace_folder_access_rules')
                ->where('workspace_id', $workspace->id)->where('user_id', $workspace->actor_id)
                ->whereIn('directory_id', $folders->getCollection()->pluck('id'))->pluck('maximum_role', 'directory_id');
            $folders->through(function (Directory $child) use ($effectiveRole, $directRules): array {
                $cap = $directRules->get($child->id);

                return ['id' => $child->id, 'name' => $child->name, 'effective_role' => $cap !== null && ! $this->workspaces->permits($cap, $effectiveRole) ? $cap : $effectiveRole];
            });
            $events = $this->workspaces->events($workspace);
            $uploadIds = DB::table('workspace_events')->where('workspace_id', $workspace->id)
                ->where('event', 'upload_requested')->whereNotNull('file_id')
                ->when(! $this->workspaces->permits($workspace->role, 'manager'), fn ($q) => $q->where('actor_id', $actor->id))->select('file_id');
            $uploads = FileOperation::query()->where('user_id', $workspace->user_id)->where('operation', 'upload')
                ->whereNotIn('status', ['completed', 'cancelled'])->whereIn('file_id', $uploadIds)
                ->whereHas('file', fn ($q) => $q->where('user_id', $workspace->user_id)->where('directory_id', $directory->id)
                    ->whereNull('encryption_header')->whereHas('connection', fn ($source) => $source->where('user_id', $workspace->user_id)->where('encryption_mode', 'none')))
                ->with('file:id,name')->orderByDesc('id')->limit(20)->get(['id', 'file_id', 'status', 'progress'])
                ->map(fn (FileOperation $operation) => ['id' => $operation->id, 'name' => $operation->file?->name, 'status' => $operation->status->value, 'progress' => (int) $operation->progress]);
            $unread = DB::table('workspace_events')->where('workspace_id', $workspace->id)
                ->where('id', '>', $workspace->last_read_event_id)->where(fn ($q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $actor->id))->count();

            return [
                'workspace' => ['id' => $workspace->id, 'name' => $workspace->name, 'description' => $workspace->description, 'role' => $workspace->role,
                    'root_id' => $workspace->directory_id, 'connection_id' => $workspace->role === 'owner' ? $workspace->telegram_connection_id : null,
                    'last_read_event_id' => $workspace->last_read_event_id],
                'directory' => ['id' => $directory->id, 'name' => $directory->name, 'effective_role' => $effectiveRole, 'parent_id' => $directory->id === (int) $workspace->directory_id ? null : $directory->parent_id],
                'files' => $files, 'folders' => $folders, 'uploads' => $uploads, 'unread_count' => $unread,
                'members' => $this->workspaces->members($workspace), 'invitations' => $this->workspaces->pendingInvitations($workspace), 'events' => $events,
                'actor_id' => $actor->id, 'connections' => $workspace->role === 'owner' ? $this->workspaces->connections($actor) : [],
            ];
        });
    }

    public function folder(User $actor, int $id, ?int $directoryId, string $name): void
    {
        $this->workspaces->locked($actor, $id, 'uploader', function (object $workspace) use ($actor, $id, $directoryId, $name): void {
            $parent = $this->workspaces->directory($workspace, $directoryId, 'uploader');
            $this->directories->handle(User::query()->findOrFail($workspace->user_id), new CreateDirectoryData($name, $parent->id));
            $this->workspaces->event($id, $actor->id, 'folder_created');
        });
    }

    /** Reject paths crossing another active workspace, even if the actor owns it. */
    private function folderBoundary(object $workspace, Directory $directory): void
    {
        $current = $directory;
        $ids = [];
        while ($current->id !== (int) $workspace->directory_id) {
            $ids[] = $current->id;
            $parent = Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($current->parent_id);
            abort_unless($current->path === $parent->path.'/'.$current->name, 409);
            $current = $parent;
        }
        abort_if(DB::table('workspaces')->whereNull('archived_at')->whereIn('directory_id', $ids)->exists(), 403);
    }

    /** Validate the entire affected subtree while holding the owner's mutation lock. */
    private function mutableFolder(object $workspace, int $folderId): Directory
    {
        $folder = $this->workspaces->directory($workspace, $folderId, 'editor');
        abort_if($folder->id === (int) $workspace->directory_id, 403);
        $this->folderBoundary($workspace, $folder);
        $ids = $this->deleteDirectory->subtreeIds($folder, includeTrashed: true);
        abort_if(count($ids) > 2000, 409);
        // Only the owner may mutate a subtree carrying explicit ACLs, including
        // rules issued via another workspace rooted in the same owner's tree.
        if ($workspace->role !== 'owner') {
            abort_if(DB::table('workspace_folder_access_rules')->whereIn('directory_id', $ids)->exists(), 403);
        }
        $subtree = Directory::withTrashed()->where('user_id', $workspace->user_id)->whereIn('id', $ids);
        abort_if((clone $subtree)->where('purging', true)->exists(), 409);
        abort_if(DB::table('workspaces')->whereNull('archived_at')->whereIn('directory_id', $ids)->exists(), 403);

        // The existing path rewrite uses a materialized prefix; fail closed if it
        // disagrees with actual parent links, including previously trashed rows.
        $prefix = Directory::withTrashed()->where('user_id', $workspace->user_id)
            ->where(fn ($q) => $q->whereKey($folder->id)->orWhereRaw('SUBSTR(path, 1, ?) = ?', [mb_strlen($folder->path) + 1, $folder->path.'/']));
        abort_unless((clone $prefix)->count() === count($ids) && ! $prefix->whereNotIn('id', $ids)->exists(), 409);

        // Hidden files must never be indirectly mutated by a delegated folder action.
        abort_if(File::withTrashed()->whereIn('directory_id', $ids)
            ->whereNotIn('id', $this->shares->eligibleFiles((int) $workspace->user_id)->select('files.id'))->exists(), 403);
        abort_if(FileOperation::query()->where('user_id', $workspace->user_id)->whereIn('operation', ['upload', 'copy'])
            ->whereNotIn('status', ['completed', 'cancelled', 'failed'])
            ->whereHas('file', fn ($query) => $query->whereIn('directory_id', $ids))->exists(), 409);

        return $folder;
    }

    public function folderDestinations(User $actor, int $id, int $folderId, ?int $parentId): array
    {
        return $this->workspaces->locked($actor, $id, 'editor', function (object $workspace) use ($folderId, $parentId): array {
            $source = $this->workspaces->directory($workspace, $folderId, 'editor');
            abort_if($source->id === (int) $workspace->directory_id, 403);
            $this->folderBoundary($workspace, $source);
            $parent = $this->workspaces->directory($workspace, $parentId);
            $this->folderBoundary($workspace, $parent);
            $current = $parent;
            while ($current->id !== (int) $workspace->directory_id) {
                abort_if($current->id === $source->id, 403);
                $current = $this->workspaces->directory($workspace, $current->parent_id);
            }
            $folders = $this->workspaces->visibleChildren($workspace, $parent)
                ->whereKeyNot($source->id)
                ->whereNotIn('id', DB::table('workspaces')->whereNull('archived_at')->whereNotNull('directory_id')->select('directory_id'))
                ->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name']);

            return [
                'directory' => ['id' => $parent->id, 'name' => $parent->name, 'effective_role' => $this->workspaces->effectiveFolderRole($workspace, $parent), 'parent_id' => $parent->id === (int) $workspace->directory_id ? null : $parent->parent_id],
                'folders' => $folders,
            ];
        });
    }

    /**
     * Delegates may not move content across a rule boundary, even if they can
     * edit both sides. Compare actual ancestors across the owner's tree so
     * another overlapping workspace cannot be used to relocate protected data.
     */
    private function assertSameAccessBoundary(object $workspace, Directory $source, Directory $destination): void
    {
        if ($workspace->role === 'owner' || $source->id === $destination->id) {
            return;
        }
        $ancestors = function (Directory $directory) use ($workspace): array {
            $ids = [];
            while (true) {
                abort_if(in_array($directory->id, $ids, true), 409);
                $ids[] = $directory->id;
                if ($directory->parent_id === null) {
                    return $ids;
                }
                $directory = Directory::query()->where('user_id', $workspace->user_id)->where('purging', false)->findOrFail($directory->parent_id);
            }
        };
        $from = $ancestors($source);
        $to = $ancestors($destination);
        $different = [...array_diff($from, $to), ...array_diff($to, $from)];
        abort_if(DB::table('workspace_folder_access_rules')->whereIn('directory_id', $different)->exists(), 403);
        // Moving through the root of a distinct active workspace can likewise
        // expose content under a different membership policy.
        abort_if(DB::table('workspaces')->whereNull('archived_at')->whereIn('directory_id', $different)->exists(), 403);
    }

    public function editFolder(User $actor, int $id, int $folderId, array $data): void
    {
        $this->workspaces->locked($actor, $id, 'editor', function (object $workspace) use ($actor, $id, $folderId, $data): void {
            $folder = $this->mutableFolder($workspace, $folderId);
            if (array_key_exists('directory_id', $data)) {
                $destination = $this->workspaces->directory($workspace, (int) $data['directory_id'], 'editor');
                $this->folderBoundary($workspace, $destination);
                $sourceParent = $this->workspaces->directory($workspace, $folder->parent_id, 'editor');
                $this->assertSameAccessBoundary($workspace, $sourceParent, $destination);
                $folder = $this->moveDirectory->handle($folder, $destination->id);
                $this->workspaces->event($id, $actor->id, 'folder_moved', directory: $folderId);
            }
            if (array_key_exists('name', $data)) {
                $this->renameDirectory->handle($folder, $data['name']);
                $this->workspaces->event($id, $actor->id, 'folder_renamed', directory: $folderId);
            }
        });
    }

    public function trashFolder(User $actor, int $id, int $folderId): void
    {
        $this->workspaces->locked($actor, $id, 'editor', function (object $workspace) use ($actor, $id, $folderId): void {
            $this->deleteDirectory->handle($this->mutableFolder($workspace, $folderId));
            $this->workspaces->event($id, $actor->id, 'folder_trashed', directory: $folderId);
        });
    }

    public function upload(User $actor, int $id, ?int $directoryId, UploadedFile $file): FileOperation
    {
        $workspace = $this->workspaces->resolve($actor, $id, 'uploader');
        $directory = $this->workspaces->directory($workspace, $directoryId, 'uploader');
        $connection = $this->workspaces->connection($workspace);
        if ($connection->method === TelegramMethod::Bot && $file->getSize() > 20480 * 1024) {
            throw ValidationException::withMessages(['file' => __('Bot uploads are limited to 20 MiB.')]);
        }

        return $this->uploads->handle(User::query()->findOrFail($workspace->user_id), new UploadFileData($file, $connection, $directory->id),
            authorizeReservation: function () use ($actor, $id, $directory, $connection): void {
                $current = $this->workspaces->resolve($actor, $id, 'uploader', true);
                $this->workspaces->directory($current, $directory->id, 'uploader');
                abort_unless($this->workspaces->connection($current)->id === $connection->id, 409);
            },
            onReserved: fn (FileOperation $operation) => $this->workspaces->event($id, $actor->id, 'upload_requested', $operation->file_id),
        );
    }

    public function edit(User $actor, int $id, int $fileId, array $data): void
    {
        $this->workspaces->locked($actor, $id, 'editor', function (object $workspace) use ($actor, $id, $fileId, $data): void {
            $file = $this->file($workspace, $fileId, true, 'editor');
            if (array_key_exists('name', $data)) {
                $this->rename->handle($file, $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $this->description->handle($file, new UpdateFileDescriptionData($data['description']));
            }
            if (array_key_exists('directory_id', $data)) {
                $directory = $this->workspaces->directory($workspace, $data['directory_id'], 'editor');
                $source = $this->workspaces->directory($workspace, $file->directory_id, 'editor');
                $this->assertSameAccessBoundary($workspace, $source, $directory);
                $this->move->handle($file, $directory->id);
            }
            $this->workspaces->event($id, $actor->id, 'file_updated', $fileId);
        });
    }

    public function trash(User $actor, int $id, int $fileId): void
    {
        $this->workspaces->locked($actor, $id, 'editor', function (object $workspace) use ($actor, $id, $fileId): void {
            $this->delete->handle($this->file($workspace, $fileId, true, 'editor'));
            $this->workspaces->event($id, $actor->id, 'file_trashed', $fileId);
        });
    }

    /** Bounded file discussion; every request rechecks actual ancestry and membership. */
    public function fileComments(User $actor, int $id, int $fileId, ?int $before): array
    {
        return $this->workspaces->locked($actor, $id, 'viewer', function (object $workspace) use ($fileId, $before): array {
            $file = $this->file($workspace, $fileId, true);
            $rows = DB::table('workspace_file_comments as c')
                ->leftJoin('users as u', 'u.id', '=', 'c.actor_id')
                ->leftJoin('workspace_file_comments as p', fn ($join) => $join
                    ->on('p.id', '=', 'c.parent_id')->on('p.workspace_id', '=', 'c.workspace_id')->on('p.file_id', '=', 'c.file_id'))
                ->where('c.workspace_id', $workspace->id)->where('c.file_id', $file->id)
                ->when($before !== null, fn ($query) => $query->where('c.id', '<', $before))
                ->orderByDesc('c.id')->limit(51)
                ->get(['c.id', 'c.parent_id', 'c.body', 'c.created_at', 'u.name as actor', 'p.body as parent_body']);
            $comments = $rows->take(50)->values();

            return ['comments' => $comments, 'next_before' => $rows->count() > 50 ? (int) $comments->last()->id : null];
        });
    }

    public function postFileComment(User $actor, int $id, int $fileId, string $body, ?int $parentId): int
    {
        return $this->workspaces->locked($actor, $id, 'viewer', function (object $workspace) use ($actor, $fileId, $body, $parentId): int {
            $file = $this->file($workspace, $fileId, true);
            if ($parentId !== null) {
                abort_unless(DB::table('workspace_file_comments')->where('workspace_id', $workspace->id)
                    ->where('file_id', $file->id)->where('id', $parentId)->whereNull('parent_id')->exists(), 404);
            }
            $comment = DB::table('workspace_file_comments')->insertGetId([
                'workspace_id' => $workspace->id, 'file_id' => $file->id, 'actor_id' => $actor->id,
                'parent_id' => $parentId, 'body' => $body, 'created_at' => now(),
            ]);
            // Keep the text out of workspace-wide events and unread projections.
            $this->workspaces->event($workspace->id, $actor->id, 'file_comment_added', $file->id);

            return $comment;
        });
    }

    private function assertTransfer(object $workspace, File $file, bool $preview): void
    {
        abort_unless($preview ? $this->preview->canPreview($file) : $this->workspaces->permits($workspace->role, 'downloader'), 403);
    }

    public function transfer(User $actor, int $id, int $fileId, bool $preview, string $mode): mixed
    {
        return $this->workspaces->locked($actor, $id, 'viewer', function (object $workspace) use ($actor, $id, $fileId, $preview, $mode): mixed {
            $file = $this->file($workspace, $fileId, true, $preview ? 'viewer' : 'downloader');
            $this->assertTransfer($workspace, $file, $preview);
            if ($mode === 'prepare') {
                // Dispatch only after the outer transaction commits; the worker cannot see uncommitted operations.
                $operation = $this->downloads->handle($file, deferDispatch: true);

                return ['status' => $operation->status->value];
            }
            $operation = $this->downloads->prepared($file, null, verifyContent: $mode !== 'status');
            if ($mode === 'status') {
                return ['ready' => $operation !== null && $this->downloads->isReady($operation), 'status' => $operation?->status->value];
            }
            abort_if($operation === null || $operation->status !== FileOperationStatus::Completed, 409);
            abort_unless($this->downloads->isReady($operation), 410);
            $response = response()->file($this->storage->fullPath($operation->metadata['downloaded_path']), [
                'Content-Type' => $preview ? $file->mime_type : 'application/octet-stream',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "sandbox; default-src 'none'", 'Referrer-Policy' => 'no-referrer',
            ]);
            abort_if($preview && $file->mime_type === 'text/plain' && $response->getFile()->getSize() > 1024 * 1024, 403);
            $response->setContentDisposition($preview ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $file->name, 'download');
            $this->workspaces->event($id, $actor->id, $preview ? 'file_previewed' : 'file_downloaded', $fileId);

            return $response;
        });
    }
}
