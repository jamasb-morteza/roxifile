<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Services\TelegramTempStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AccessFileShare
{
    public function __construct(private readonly ManageFileShares $shares, private readonly DownloadFile $downloads, private readonly TelegramTempStorage $storage) {}

    public function resolve(string $token, bool $lock = false): object
    {
        $share = DB::table('file_shares')->where('token_hash', hash('sha256', $token))->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $this->active($share);
    }

    public function resolveById(int $id, bool $lock = false): object
    {
        return $this->active(DB::table('file_shares')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first());
    }

    private function active(?object $share): object
    {
        abort_if($share === null || $share->revoked_at !== null || ($share->expires_at !== null && now()->gte(Carbon::parse($share->expires_at))), 404);
        abort_unless(User::query()->whereKey($share->user_id)->whereNull('deletion_requested_at')->exists(), 404);
        if ($share->kind === 'folder') {
            $this->root($share);
        }

        return $share;
    }

    public function authorized(object $share, Request $request): bool
    {
        if ($share->recipient_id !== null && ((int) $request->user()?->id !== (int) $share->recipient_id || $request->user()?->email_verified_at === null)) {
            return false;
        }
        if ($share->password_hash === null) {
            return true;
        }
        $grant = $request->session()->get('file_share_grants.'.$share->id);

        return is_array($grant) && ($grant['until'] ?? 0) > now()->timestamp
            && hash_equals(hash('sha256', $share->password_hash), $grant['fingerprint'] ?? '');
    }

    public function unlock(string $token, Request $request, string $password): void
    {
        $share = $this->resolve($token);
        abort_if($share->recipient_id !== null && ((int) $request->user()?->id !== (int) $share->recipient_id || $request->user()?->email_verified_at === null), 403);
        if ($share->password_hash === null || strlen($password) > 72 || ! Hash::check($password, $share->password_hash)) {
            throw ValidationException::withMessages(['password' => __('Incorrect share password.')]);
        }
        $request->session()->put('file_share_grants.'.$share->id, ['until' => now()->addHour()->timestamp, 'fingerprint' => hash('sha256', $share->password_hash)]);
    }

    private function root(object $share): Directory
    {
        return Directory::query()->where('user_id', $share->user_id)->where('purging', false)->findOrFail($share->directory_id);
    }

    private function directory(object $share, ?int $id): Directory
    {
        $root = $this->root($share);
        if ($id === null || $id === $root->id) {
            return $root;
        }

        return Directory::query()->where('user_id', $share->user_id)->where('purging', false)
            ->whereRaw('SUBSTR(path, 1, ?) = ?', [mb_strlen($root->path) + 1, $root->path.'/'])->findOrFail($id);
    }

    private function file(object $share, int $id, bool $lock = false): File
    {
        $query = $this->shares->eligibleFiles((int) $share->user_id);
        if ($share->kind === 'folder') {
            $root = $this->root($share);
            $query->whereHas('directory', fn ($q) => $q->where('user_id', $share->user_id)->where(fn ($dir) => $dir->whereKey($root->id)->orWhereRaw('SUBSTR(path, 1, ?) = ?', [mb_strlen($root->path) + 1, $root->path.'/'])));
        } else {
            $query->whereIn('files.id', DB::table('file_share_items')->where('file_share_id', $share->id)->select('file_id'));
        }

        return $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    /** A saved copy is a full transfer, not a preview. Verify actual ancestry for folder shares. */
    public function copySource(object $share, int $id, bool $lock = false): File
    {
        abort_unless($share->permission === 'downloader', 403);
        abort_unless(User::query()->whereKey($share->user_id)->whereNull('deletion_requested_at')->exists(), 404);
        $file = $this->file($share, $id, $lock);
        if ($share->kind === 'folder') {
            $current = $file->directory_id;
            $seen = [];
            while ($current !== (int) $share->directory_id) {
                abort_if($current === null || isset($seen[$current]), 404);
                $seen[$current] = true;
                $directory = Directory::query()->where('user_id', $share->user_id)->where('purging', false)->findOrFail($current);
                $current = $directory->parent_id;
            }
        }

        return $file;
    }

    public function listing(object $share, ?int $directoryId): array
    {
        $query = $this->shares->eligibleFiles((int) $share->user_id);
        $directory = null;
        $folders = collect();
        if ($share->kind === 'folder') {
            $directory = $this->directory($share, $directoryId);
            $query->where('directory_id', $directory->id);
            $folders = Directory::query()->where('user_id', $share->user_id)->where('parent_id', $directory->id)->where('purging', false)->orderBy('name')->paginate(50, ['id', 'name'], 'folders_page');
        } else {
            abort_if($directoryId !== null, 404);
            $query->whereIn('files.id', DB::table('file_share_items')->where('file_share_id', $share->id)->select('file_id'));
        }
        $files = $query->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name', 'mime_type', 'size'], 'files_page');

        return ['files' => $files, 'folders' => $folders, 'directory' => $directory, 'root_id' => $share->directory_id];
    }

    /** A read-only snapshot, including exhausted shares. Never reserves a transfer. */
    public function quota(string $token, Request $request): array
    {
        $share = $this->resolve($token);
        abort_unless($this->authorized($share, $request), 403);

        return ['remaining' => $share->download_limit === null ? null : max(0, $share->download_limit - $share->download_count)];
    }

    public function status(string $token, Request $request, int $id): array
    {
        $share = $this->resolve($token);
        abort_unless($this->authorized($share, $request), 403);
        $file = $this->file($share, $id);
        $this->assertTransfer($share, $file, $request->boolean('preview'));
        $operation = $this->downloads->prepared($file, null);

        return ['ready' => $operation !== null && $this->downloads->isReady($operation), 'status' => $operation?->status->value];
    }

    public function prepare(string $token, Request $request, int $id, bool $preview): void
    {
        $initial = $this->resolve($token);
        DB::transaction(function () use ($token, $request, $id, $preview, $initial): void {
            $owner = User::query()->whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 404);
            $share = $this->resolve($token, true);
            abort_unless($this->authorized($share, $request), 403);
            $file = $this->file($share, $id, true);
            $this->assertTransfer($share, $file, $preview);
            try {
                $this->downloads->handle($file, deferDispatch: true);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['file' => __('This file could not be prepared. Try again later.')]);
            }
        });
    }

    public function download(string $token, Request $request, int $id, bool $preview): BinaryFileResponse
    {
        $initialShare = $this->resolve($token);

        return DB::transaction(function () use ($token, $request, $id, $preview, $initialShare): BinaryFileResponse {
            User::query()->whereKey($initialShare->user_id)->lockForUpdate()->firstOrFail();
            $share = $this->resolve($token, true);
            abort_unless($this->authorized($share, $request), 403);
            $file = $this->file($share, $id, true);
            $this->assertTransfer($share, $file, $preview);
            $operation = $this->downloads->prepared($file, null, verifyContent: true);
            abort_if($operation === null || $operation->status !== FileOperationStatus::Completed, 409, 'Prepare this download first.');
            abort_unless($this->downloads->isReady($operation), 410);
            $response = response()->file($this->storage->fullPath($operation->metadata['downloaded_path']), [
                'Content-Type' => $preview ? $file->mime_type : 'application/octet-stream',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "sandbox; default-src 'none'", 'Referrer-Policy' => 'no-referrer',
            ]);
            abort_if($preview && $file->mime_type === 'text/plain' && $response->getFile()->getSize() > 1024 * 1024, 403);
            $response->setContentDisposition($preview ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $file->name, 'download');
            DB::table('file_shares')->where('id', $share->id)->increment('download_count');
            $this->shares->audit($share->id, $request->user()?->id, $preview ? 'preview' : 'download', $file->id);

            return $response;
        });
    }

    public function canPreview(File $file): bool
    {
        return in_array($file->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'application/pdf'], true)
            || ($file->mime_type === 'text/plain' && $file->size <= 1024 * 1024);
    }

    private function assertTransfer(object $share, File $file, bool $preview): void
    {
        abort_if($share->download_limit !== null && $share->download_count >= $share->download_limit, 403, 'Download limit reached.');
        abort_unless($preview ? $this->canPreview($file) : $share->permission === 'downloader', 403);
    }
}
