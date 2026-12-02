<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class ManageResumableUpload
{
    public function __construct(private readonly EnsureStorageCapacity $capacity) {}

    public function maxSize(): int
    {
        return max(0, min((int) config('telegram.storage.max_upload_kib', 204800) * 1024, (int) config('resumable-upload.max_global_bytes')));
    }

    public function create(User $user, CreateResumableUploadData $data): ResumableUpload
    {
        abort_unless(config('resumable-upload.allow_plaintext'), 403);
        abort_if($data->length <= 0 || $data->length > $this->maxSize(), 413);

        return DB::transaction(function () use ($user, $data): ResumableUpload {
            // Serialize admission across users. Existing transfers already
            // serialize per-user capacity checks on the user row.
            if (DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first() === null) {
                throw new RuntimeException('Upload capacity lock missing.');
            }
            try {
                $this->capacity->handle($user, $data->length, $data->length);
            } catch (InvalidArgumentException) {
                abort(409, 'Transfer capacity exceeded.');
            }
            $connection = $this->destination($user->id, $data->connectionId, $data->directoryId);
            $reserved = (int) ResumableUpload::query()->sum('length');
            $free = disk_free_space($this->privateRoot());
            abort_if($reserved + $data->length > (int) config('resumable-upload.max_global_bytes')
                || $free === false || $free - $reserved - $data->length < max(0, (int) config('resumable-upload.min_free_bytes')), 507);
            if ($connection->encryption_locked_at === null) {
                $connection->update(['encryption_locked_at' => now()]);
            }

            return ResumableUpload::query()->create([
                'user_id' => $user->id, 'telegram_connection_id' => $connection->id,
                'telegram_account_id' => $connection->telegram_account_id, 'telegram_chat_id' => $connection->chat_id,
                'directory_id' => $data->directoryId, 'length' => $data->length, 'offset' => 0,
                'state' => 'receiving', 'filename' => $data->filename, 'upload_metadata' => $data->metadata,
                'expires_at' => now()->addHours(max(1, min(168, (int) config('resumable-upload.ttl_hours')))),
            ]);
        });
    }

    public function head(User $user, string $id): ResumableUpload
    {
        return DB::transaction(function () use ($user, $id): ResumableUpload {
            $upload = $this->owned($user, $id);
            $this->assertCommitted($upload);

            return $upload;
        });
    }

    public function append(User $user, string $id, int $offset, string $bytes): ResumableUpload
    {
        return DB::transaction(function () use ($user, $id, $offset, $bytes): ResumableUpload {
            $upload = $this->owned($user, $id);
            $this->assertCommitted($upload);
            abort_unless($upload->offset === $offset, 409);
            abort_if(strlen($bytes) > $upload->length - $offset, 413);
            if ($bytes === '') {
                return $upload;
            }
            abort_unless($upload->state === 'receiving', 409);
            $path = $this->path($upload->id);
            $spool = is_dir($path)
                ? PipelinedUploadSpool::open($path)
                : PipelinedUploadSpool::create($path, $upload->length);
            $next = $spool->appendAtDatabaseOffset($offset, $bytes);
            $upload->update(['offset' => $next, 'state' => $next === $upload->length ? 'received' : 'receiving']);

            return $upload;
        });
    }

    public function terminate(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            $this->lockUser($user);
            $upload = ResumableUpload::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            // Deletion must remain possible if a destination was removed.
            $upload->update(['state' => 'retiring']);
        });
        $this->purge($id);
    }

    /** Retire an expired or orphaned reservation, then release quota only after deletion. */
    public function expire(string $id): void
    {
        $retired = DB::transaction(function () use ($id): bool {
            $upload = ResumableUpload::query()->lockForUpdate()->find($id);
            if ($upload === null) {
                return false;
            }
            if ($upload->state !== 'retiring' && $upload->expires_at->gt(now())
                && User::query()->whereKey($upload->user_id)->whereNull('deletion_requested_at')->exists()
                && TelegramConnection::query()->whereKey($upload->telegram_connection_id)->where('user_id', $upload->user_id)->exists()) {
                return false;
            }
            $upload->update(['state' => 'retiring']);

            return true;
        });
        if ($retired) {
            $this->purge($id);
        }
    }

    private function purge(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $upload = ResumableUpload::query()->lockForUpdate()->find($id);
            if ($upload === null || $upload->state !== 'retiring') {
                return;
            }
            $path = $this->path($id);
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new RuntimeException('Unsafe spool cleanup path.');
            }
            if (file_exists($path)) {
                if (! is_dir($path) || realpath($path) !== $path || fileowner($path) !== posix_geteuid() || (fileperms($path) & 0777) !== 0700) {
                    throw new RuntimeException('Unsafe spool cleanup path.');
                }
                $entries = iterator_to_array(new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS));
                foreach ($entries as $entry) {
                    if (! $entry instanceof \SplFileInfo || $entry->isLink() || ! $entry->isFile() || $entry->getOwner() !== posix_geteuid()
                        || ! preg_match('/^(payload|writer\.lock|checkpoint|checkpoint-[a-f0-9]{24})$/D', $entry->getFilename())) {
                        throw new RuntimeException('Unsafe spool cleanup entry.');
                    }
                }
                foreach ($entries as $entry) {
                    if (! unlink($entry->getPathname())) {
                        throw new RuntimeException('Spool cleanup failed.');
                    }
                }
                if (! rmdir($path)) {
                    throw new RuntimeException('Spool cleanup failed.');
                }
                $this->syncDirectory(dirname($path));
            }
            $upload->delete();
        });
    }

    private function owned(User $user, string $id): ResumableUpload
    {
        $this->lockUser($user);
        $upload = ResumableUpload::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
        abort_if($upload->state === 'retiring' || $upload->expires_at->lte(now()), 410);
        abort_unless(config('resumable-upload.allow_plaintext'), 403);
        $connection = $this->destination($user->id, $upload->telegram_connection_id, $upload->directory_id);
        abort_unless($connection->telegram_account_id === $upload->telegram_account_id && $connection->chat_id === $upload->telegram_chat_id, 409);

        return $upload;
    }

    private function lockUser(User $user): void
    {
        $current = User::query()->lockForUpdate()->findOrFail($user->id);
        abort_if($current->deletion_requested_at !== null, 403);
    }

    private function destination(int $userId, int $connectionId, ?int $directoryId): TelegramConnection
    {
        $connection = TelegramConnection::query()->where('user_id', $userId)->lockForUpdate()->findOrFail($connectionId);
        abort_unless($connection->status === TelegramConnectionStatus::Connected && $connection->chat_id !== null
            && $connection->method !== TelegramMethod::Bot && $connection->encryption_mode === 'none', 409);
        if ($directoryId !== null) {
            Directory::query()->where('user_id', $userId)->lockForUpdate()->findOrFail($directoryId);
        }

        return $connection;
    }

    private function assertCommitted(ResumableUpload $upload): void
    {
        $path = $this->path($upload->id);
        clearstatcache(true, $path);
        if ($upload->offset === 0 && ! file_exists($path) && ! is_link($path)) {
            return;
        }
        $checkpoint = PipelinedUploadSpool::open($path)->checkpoint();
        clearstatcache(true, $path.'/payload');
        $size = filesize($path.'/payload');
        if ($checkpoint['length'] !== $upload->length || $checkpoint['offset'] < $upload->offset || $size === false || $size < $upload->offset) {
            throw new RuntimeException('Durable ingress bytes missing.');
        }
    }

    private function privateRoot(): string
    {
        $root = rtrim(Storage::disk('local')->path(''), '/');
        if (! is_dir($root) || realpath($root) !== $root || is_link($root) || fileowner($root) !== posix_geteuid()) {
            throw new RuntimeException('Unsafe private storage root.');
        }

        return $root;
    }

    private function syncDirectory(string $path): void
    {
        $directory = fopen($path, 'r');
        if ($directory === false) {
            throw new RuntimeException('Cannot open storage directory for sync.');
        }
        try {
            if (! fsync($directory)) {
                throw new RuntimeException('Cannot sync storage directory.');
            }
        } finally {
            fclose($directory);
        }
    }

    private function path(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid spool identity.');
        }
        $root = $this->privateRoot().'/tus-spool';
        if (! is_dir($root)) {
            if (! @mkdir($root, 0700) && ! is_dir($root)) {
                throw new RuntimeException('Cannot create private spool root.');
            }
            $this->syncDirectory(dirname($root));
        }
        if (is_link($root) || realpath($root) !== $root || fileowner($root) !== posix_geteuid() || (fileperms($root) & 0777) !== 0700) {
            throw new RuntimeException('Unsafe private spool root.');
        }

        return $root.'/'.$id;
    }
}
