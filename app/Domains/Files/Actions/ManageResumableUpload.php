<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\EncryptedFileFormat;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\ResumableForwardCapacity;
use App\Domains\Files\Services\ResumableUploadAdmission;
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
    public function __construct(private readonly EnsureStorageCapacity $capacity, private readonly EncryptedFileFormat $format, private readonly ResumableForwardCapacity $forwardCapacity, private readonly ResumableUploadAdmission $admission) {}

    public function maxSize(): int
    {
        return max(0, min((int) config('telegram.storage.max_upload_kib', 204800) * 1024, (int) config('resumable-upload.max_global_bytes'), 4000 * PipelinedUploadSpool::PART_BYTES));
    }

    public function create(User $user, CreateResumableUploadData $data, ?\Closure $existing = null, ?\Closure $onReserved = null, ?string $reservationId = null): ResumableUpload
    {
        $this->assertModeEnabled($data->encryptionHeader !== null);
        abort_if($data->length <= 0 || $data->length > $this->maxSize(), 413);

        return DB::transaction(function () use ($user, $data, $existing, $onReserved, $reservationId): ResumableUpload {
            // Serialize admission across users. Existing transfers already
            // serialize per-user capacity checks on the user row.
            $gate = DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
            if ($gate === null) {
                throw new RuntimeException('Upload capacity lock missing.');
            }
            // Migration registration uses the same global-gate -> owner
            // order. Idempotent receipt recovery is not new admission.
            if ($existing !== null) {
                $this->lockUser($user);
                $previous = $existing();
                if ($previous !== null) {
                    return $previous;
                }
            }
            $this->admission->assertOpen($gate);
            try {
                $this->capacity->handle($user, $data->length, $data->length, $data->connectionId);
            } catch (InvalidArgumentException) {
                abort(409, 'Transfer capacity exceeded.');
            }
            $connection = $this->destination($user->id, $data->connectionId, $data->directoryId);
            $encrypted = $data->encryptionHeader !== null;
            abort_unless(($connection->encryption_mode !== 'none') === $encrypted, 409);
            if ($encrypted) {
                $header = base64_decode($data->encryptionHeader, true);
                abort_unless(is_string($header) && base64_encode($header) === $data->encryptionHeader, 422);
                $this->format->inspectHeader($header, $data->length, $connection->id);
                abort_unless(is_string($data->expectedSha256) && preg_match('/^[a-f0-9]{64}$/D', $data->expectedSha256), 422);
            }
            $protected = $connection->encryption_mode === 'contents_and_metadata';
            abort_if($protected !== ($data->protectedMetadata !== null), 422);
            abort_if($protected && ($data->plaintextMime !== null || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $data->filename)), 422);
            $reserved = (int) ResumableUpload::query()->where('state', '!=', 'cleaned')->sum('length');
            $free = disk_free_space($this->privateRoot());
            abort_if($reserved + $data->length > (int) config('resumable-upload.max_global_bytes')
                || $free === false || $free - $reserved - $data->length < max(0, (int) config('resumable-upload.min_free_bytes')), 507);
            if ($connection->encryption_locked_at === null) {
                $connection->update(['encryption_locked_at' => now()]);
            }

            $upload = ResumableUpload::query()->make([
                'user_id' => $user->id, 'telegram_connection_id' => $connection->id,
                'telegram_account_id' => $connection->telegram_account_id, 'telegram_chat_id' => $connection->chat_id,
                'directory_id' => $data->directoryId, 'length' => $data->length, 'offset' => 0,
                'state' => 'receiving', 'filename' => $data->filename, 'upload_metadata' => $data->metadata,
                'encryption_mode' => $connection->encryption_mode, 'encryption_header' => $data->encryptionHeader,
                'expected_sha256' => $data->expectedSha256, 'protected_metadata' => $data->protectedMetadata,
                'plaintext_mime' => $data->plaintextMime,
                'expires_at' => now()->addHours(max(1, min(168, (int) config('resumable-upload.ttl_hours')))),
            ]);
            // New reservations join the tail instead of starving existing
            // partially forwarded uploads under a continuous ingress workload.
            if ($reservationId !== null) {
                abort_if(ResumableUpload::query()->whereKey($reservationId)->exists()
                    || File::withTrashed()->where('uuid', $reservationId)->exists(), 409, 'Reservation ID already used.');
                $upload->id = $reservationId;
            }
            $upload->forceFill(['telegram_claim_order' => $this->forwardCapacity->nextOrder((int) $gate->claim_sequence)])->save();

            $onReserved?->__invoke($upload);

            return $upload;
        });
    }

    public function head(User $user, string $id): ResumableUpload
    {
        return DB::transaction(function () use ($user, $id): ResumableUpload {
            $upload = $this->owned($user, $id);
            if (! $upload->hasConfirmedPublication()) {
                $this->assertCommitted($upload);
            }

            return $upload;
        });
    }

    public function append(User $user, string $id, int $offset, string $bytes): ResumableUpload
    {
        return DB::transaction(function () use ($user, $id, $offset, $bytes): ResumableUpload {
            $upload = $this->owned($user, $id);
            abort_unless($upload->offset === $offset, 409);
            if ($upload->hasConfirmedPublication()) {
                abort_unless($bytes === '', 409);

                return $upload;
            }
            $this->assertCommitted($upload);
            abort_if(strlen($bytes) > $upload->length - $offset, 413);
            if ($bytes === '') {
                return $upload;
            }
            abort_unless($upload->state === 'receiving', 409);
            $watermark = (int) config('resumable-upload.backlog_bytes');
            if (config('resumable-upload.forward_enabled') && $watermark > 0) {
                // A request larger than the cap must still be able to advance;
                // do not hold a web worker waiting for Telegram.
                $watermark = max(PipelinedUploadSpool::MAX_CHUNK_BYTES, $watermark);
                abort_if($upload->offset - $upload->telegram_acked_bytes + strlen($bytes) > $watermark, 503, 'Transfer backpressure.', ['Retry-After' => '3']);
            }
            if ($upload->encryption_header !== null && $offset < 64) {
                $header = base64_decode($upload->encryption_header, true);
                $prefixLength = min(strlen($bytes), 64 - $offset);
                abort_unless(is_string($header) && hash_equals(substr($header, $offset, $prefixLength), substr($bytes, 0, $prefixLength)), 422);
            }
            $path = $this->path($upload->id);
            $spool = is_dir($path)
                ? PipelinedUploadSpool::open($path)
                : PipelinedUploadSpool::create($path, $upload->length);
            $next = $spool->appendAtDatabaseOffset($offset, $bytes);
            $checksum = null;
            if ($next === $upload->length) {
                $checksum = hash_file('sha256', $path.'/payload');
                if (! is_string($checksum)) {
                    throw new RuntimeException('Cannot hash completed source.');
                }
                abort_if($upload->expected_sha256 !== null && ! hash_equals($upload->expected_sha256, $checksum), 460);
            }
            $upload->update(['offset' => $next, 'state' => $next === $upload->length ? 'received' : 'receiving', 'checksum' => $checksum]);

            return $upload;
        });
    }

    /** Explicit owner retry of temporary-part transport only, never publication. */
    public function retryForwarding(User $user, string $id): ResumableUpload
    {
        abort_unless(config('resumable-upload.enabled') && config('resumable-upload.forward_enabled'), 404);

        return DB::transaction(function () use ($user, $id): ResumableUpload {
            $upload = $this->owned($user, $id);
            abort_unless(in_array($upload->state, ['receiving', 'received'], true)
                && $upload->telegram_state === 'failed'
                && in_array($upload->telegram_error, ['timeout', 'network', 'attempts_exhausted'], true)
                && $upload->publication_started_at === null
                && $upload->publication_document_id === null
                // A reserved random ID alone is not a send marker.
                && $upload->publication_candidate_message_id === null
                && $upload->publication_mime === null
                && $upload->publication_file_id === null
                && $upload->publication_message_id === null
                && $upload->telegram_lease_token === null
                && $upload->telegram_lease_expires_at === null
                && $upload->telegram_acked_bytes < $upload->offset, 409);
            $this->assertCommitted($upload);
            // Retain every source digest, generation, identity, quota and expiry.
            // The coordinator reauthorizes the route and rechecks the part bytes.
            if ($upload->telegram_window_mode) {
                DB::table('resumable_upload_parts')->where('upload_id', $upload->id)
                    ->where('generation', $upload->telegram_generation)->where('acknowledged', false)->update(['attempts' => 0]);
            }
            $upload->forceFill(['telegram_state' => 'retrying', 'telegram_attempts' => 0,
                'telegram_error' => null, 'telegram_available_at' => null])->save();

            return $upload;
        });
    }

    public function terminate(User $user, string $id, ?string $intent = null): string
    {
        $outcome = DB::transaction(function () use ($user, $id, $intent): string {
            $this->lockUser($user);
            $upload = ResumableUpload::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            if ($upload->hasConfirmedPublication()) {
                // A stale cancel must not clear an already-published receipt.
                abort_if($intent === 'cancel', 409, 'Transfer already published.');
                abort_if($upload->telegram_lease_expires_at?->gt(now()), 409, 'Publication lease is still active.');
                $this->purgeLocked($upload, forgetReceipt: true);

                return 'cleared';
            }
            abort_if($intent === 'clear' || $upload->publication_started_at !== null, 409, 'Publication requires reconciliation.');
            $upload->update(['state' => 'retiring']);

            return 'cancelled';
        });
        if ($outcome === 'cancelled') {
            $this->purge($id);
        }

        // Logical cancellation is committed, even if an active worker lease
        // defers physical spool retirement. No publication can now start.
        return $outcome;
    }

    /** Retire abandoned reservations and release successful spools, even with ingress disabled. */
    public function expire(string $id): void
    {
        $retired = DB::transaction(function () use ($id): bool {
            $ownerId = ResumableUpload::query()->whereKey($id)->value('user_id');
            if ($ownerId === null) {
                return false;
            }
            $owner = User::query()->whereKey($ownerId)->lockForUpdate()->first();
            $upload = ResumableUpload::query()->lockForUpdate()->find($id);
            if ($upload === null) {
                return false;
            }
            $abandoned = $owner === null || $owner->deletion_requested_at !== null
                || ! TelegramConnection::query()->whereKey($upload->telegram_connection_id)->where('user_id', $upload->user_id)->exists();
            if ($upload->hasConfirmedPublication()) {
                if ($upload->state !== 'cleaned' || $abandoned || $upload->expires_at->lte(now())) {
                    $this->purgeLocked($upload, forgetReceipt: $abandoned || ($upload->state === 'cleaned' && $upload->expires_at->lte(now())));
                }

                return false;
            }
            // Never remove an ambiguous remote publication, even after expiry.
            if ($upload->publication_started_at !== null) {
                return false;
            }
            if ($upload->state !== 'retiring' && $upload->expires_at->gt(now()) && ! $abandoned) {
                return false;
            }
            $upload->update(['state' => 'retiring']);

            return true;
        });
        if ($retired) {
            $this->purge($id);
        }
    }

    public function requestPublicationReconciliation(string $id): bool
    {
        if (! Str::isUuid($id) || ! config('resumable-upload.enabled') || ! config('resumable-upload.forward_enabled')
            || ! config('resumable-upload.publication_enabled')) {
            return false;
        }

        return DB::transaction(function () use ($id): bool {
            $ownerId = ResumableUpload::query()->whereKey($id)->value('user_id');
            $owner = User::query()->whereKey($ownerId)->lockForUpdate()->first();
            $upload = ResumableUpload::query()->lockForUpdate()->find($id);
            if ($owner === null || $upload === null || $upload->state !== 'received'
                || $upload->telegram_state !== 'needs_review' || $upload->publication_started_at === null
                || $upload->publication_document_id === null || $upload->publication_random_id === null
                || $upload->publication_file_id !== null || $upload->publication_message_id !== null
                || $upload->telegram_lease_expires_at?->gt(now()) || $upload->offset !== $upload->length
                || $upload->telegram_acked_bytes !== $upload->length
                || ! config($upload->encryption_mode === 'none' ? 'resumable-upload.allow_plaintext' : 'resumable-upload.allow_encrypted')) {
                return false;
            }
            $upload->forceFill(['telegram_state' => 'reconciling', 'publication_attempts' => 0,
                'telegram_available_at' => null, 'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();

            return true;
        });
    }

    private function purge(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $upload = ResumableUpload::query()->lockForUpdate()->find($id);
            if ($upload === null || $upload->publication_started_at !== null || $upload->state !== 'retiring') {
                return;
            }
            $this->purgeLocked($upload, forgetReceipt: true);
        });
    }

    /** Caller holds the reservation row lock. Disk retirement precedes quota release. */
    private function purgeLocked(ResumableUpload $upload, bool $forgetReceipt): void
    {
        if ($upload->telegram_lease_expires_at?->gt(now())) {
            return;
        }
        $published = $upload->hasConfirmedPublication();
        if (! $published && ($upload->publication_started_at !== null || $upload->state !== 'retiring')) {
            throw new RuntimeException('Reservation is not safe to retire.');
        }
        if ($upload->state === 'cleaned') {
            if ($forgetReceipt) {
                $upload->delete();
            }

            return;
        }

        $path = $this->path($upload->id);
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Unsafe spool cleanup path.');
        }
        if (file_exists($path)) {
            if (! is_dir($path) || realpath($path) !== $path || fileowner($path) !== posix_geteuid() || (fileperms($path) & 0777) !== 0700) {
                throw new RuntimeException('Unsafe spool cleanup path.');
            }
            $entries = iterator_to_array(new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS));
            // Validate every entry before removing any of them.
            foreach ($entries as $entry) {
                if (! $entry instanceof \SplFileInfo || $entry->isLink() || ! $entry->isFile() || $entry->getOwner() !== posix_geteuid()
                    || ($entry->getPerms() & 0777) !== 0600 || ! preg_match('/^(payload|writer\.lock|checkpoint|checkpoint-[a-f0-9]{24})$/D', $entry->getFilename())
                    || (lstat($entry->getPathname())['nlink'] ?? null) !== 1) {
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
        }
        // Also fsync when a previous process removed the directory but
        // crashed before the database commit (or the final directory sync).
        $this->syncDirectory(dirname($path));
        if ($forgetReceipt) {
            $upload->delete();

            return;
        }
        if ($upload->telegram_window_mode) {
            DB::table('resumable_upload_parts')->where('upload_id', $upload->id)->delete();
        }
        $upload->forceFill(['state' => 'cleaned',
            'expires_at' => now()->addHours(max(1, min(168, (int) config('resumable-upload.ttl_hours')))),
            'telegram_part_digests' => null, 'telegram_source_digests' => null, 'telegram_pending_digest' => null,
            'protected_metadata' => null, 'encryption_header' => null, 'expected_sha256' => null, 'plaintext_mime' => null,
            'telegram_lease_token' => null, 'telegram_lease_expires_at' => null])->save();
    }

    private function owned(User $user, string $id): ResumableUpload
    {
        $this->lockUser($user);
        $upload = ResumableUpload::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
        abort_if($upload->state === 'retiring' || ($upload->expires_at->lte(now()) && ($upload->publication_started_at === null || $upload->state === 'cleaned')), 410);
        $this->assertModeEnabled($upload->encryption_mode !== 'none');
        if ($upload->hasConfirmedPublication()) {
            return $upload;
        }
        $connection = $this->destination($user->id, $upload->telegram_connection_id, $upload->directory_id);
        abort_unless($connection->telegram_account_id === $upload->telegram_account_id && $connection->chat_id === $upload->telegram_chat_id
            && $connection->encryption_mode === $upload->encryption_mode, 409);

        return $upload;
    }

    /**
     * Worker-only, under the upload row lock. Read exactly one already
     * DB-committed part without waiting or exposing an uncommitted file tail.
     */
    public function committedPart(ResumableUpload $upload, int $offset, int $length): string
    {
        if ($offset < 0 || $length <= 0 || $length > PipelinedUploadSpool::PART_BYTES
            || $offset + $length > $upload->offset
            || ($upload->encryption_mode !== 'none' && ($upload->offset < 64 || $upload->encryption_header === null))) {
            throw new RuntimeException('Requested source range is not committed.');
        }
        $this->assertCommitted($upload);
        $bytes = file_get_contents($this->path($upload->id).'/payload', offset: $offset, length: $length);
        if (! is_string($bytes) || strlen($bytes) !== $length) {
            throw new RuntimeException('Committed source range unavailable.');
        }

        return $bytes;
    }

    /** @return array{md5: string, mime: string} */
    public function verifyPublicationSource(ResumableUpload $upload): array
    {
        $this->assertCommitted($upload);
        $path = $this->path($upload->id).'/payload';
        $digests = $upload->telegram_source_digests ?? [];
        $part = PipelinedUploadSpool::PART_BYTES;
        if (($upload->telegram_window_mode && DB::table('resumable_upload_parts')->where('upload_id', $upload->id)->exists())
            || $upload->state !== 'received' || $upload->offset !== $upload->length
            || $upload->telegram_acked_bytes !== $upload->length || $upload->telegram_pending_digest !== null
            || $digests !== $upload->telegram_part_digests || ! array_is_list($digests)
            || count($digests) !== intdiv($upload->length - 1, $part) + 1
            || ! is_string($upload->checksum) || ($upload->expected_sha256 !== null && ! hash_equals($upload->expected_sha256, $upload->checksum))) {
            throw new RuntimeException('Incomplete publication checkpoint.');
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Publication source unavailable.');
        }
        $sha = hash_init('sha256');
        $md5 = hash_init('md5');
        try {
            foreach ($digests as $i => $digest) {
                $length = min($part, $upload->length - $i * $part);
                $bytes = stream_get_contents($stream, $length);
                if (! is_string($bytes) || strlen($bytes) !== $length || ! hash_equals($digest, hash('sha256', $bytes))) {
                    throw new RuntimeException('Publication part integrity mismatch.');
                }
                hash_update($sha, $bytes);
                hash_update($md5, $bytes);
            }
            if (fread($stream, 1) !== '' || ! hash_equals($upload->checksum, hash_final($sha))) {
                throw new RuntimeException('Publication source integrity mismatch.');
            }
        } finally {
            fclose($stream);
        }

        return ['md5' => hash_final($md5), 'mime' => $upload->encryption_mode === 'none'
            ? ((new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream') : 'application/octet-stream'];
    }

    private function assertModeEnabled(bool $encrypted): void
    {
        abort_unless(config($encrypted ? 'resumable-upload.allow_encrypted' : 'resumable-upload.allow_plaintext'), 403);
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
            && $connection->method !== TelegramMethod::Bot && in_array($connection->encryption_mode, ['none', 'contents', 'contents_and_metadata'], true), 409);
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
        if ($upload->encryption_header !== null && $upload->offset > 0) {
            $header = base64_decode($upload->encryption_header, true);
            $length = min(64, $upload->offset);
            $prefix = file_get_contents($path.'/payload', length: $length);
            if (! is_string($header) || ! is_string($prefix) || ! hash_equals(substr($header, 0, $length), $prefix)) {
                throw new RuntimeException('Committed encrypted header mismatch.');
            }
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
