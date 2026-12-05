<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\SaveSharedFileData;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Actions\PlaySharedTrack;
use App\Domains\Media\Data\SharedChatCopySource;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaveSharedFile
{
    public function __construct(
        private readonly AccessFileShare $access,
        private readonly ManageFileShares $shares,
        private readonly ManageWorkspaces $workspaces,
        private readonly AccessWorkspace $workspaceAccess,
        private readonly EnsureStorageCapacity $capacity,
    ) {}

    public function options(User $actor): array
    {
        $this->verify($actor);

        return [
            'request_id' => (string) Str::uuid(),
            'directories' => Directory::query()->where('user_id', $actor->id)->where('purging', false)->orderBy('path')->get(['id', 'path']),
            'connections' => TelegramConnection::query()->where('user_id', $actor->id)->where('status', 'connected')->where('encryption_mode', 'none')->orderBy('name')->get(['id', 'name', 'method']),
        ];
    }

    private function verify(User $actor): void
    {
        abort_if($actor->email_verified_at === null || $actor->deletion_requested_at !== null, 403);
    }

    private function fingerprint(object $share): ?string
    {
        return $share->password_hash === null ? null : hash('sha256', $share->password_hash);
    }

    public function fromLink(Request $request, string $token, int $fileId, SaveSharedFileData $data): FileOperation
    {
        $actor = $request->user();
        $this->verify($actor);
        $hash = $this->payloadHash('link:'.hash('sha256', $token), $fileId, $data);
        if ($existing = $this->existing($actor, $data, $hash)) {
            return $existing;
        }
        $share = $this->access->resolve($token);
        abort_unless($this->access->authorized($share, $request), 403);
        $this->access->copySource($share, $fileId);

        return $this->reserve($actor, (int) $share->user_id, $data, $hash, function () use ($token, $request, $fileId, $actor): array {
            $share = $this->access->resolve($token, true);
            abort_unless($this->access->authorized($share, $request), 403);
            abort_if($share->download_limit !== null && $share->download_count >= $share->download_limit, 403, 'Download limit reached.');
            $file = $this->access->copySource($share, $fileId, true);
            DB::table('file_shares')->where('id', $share->id)->increment('download_count');
            $this->shares->audit($share->id, $actor->id, 'save_requested', $fileId);

            return [$file, ['file_share_id' => $share->id, 'password_fingerprint' => $this->fingerprint($share)]];
        });
    }

    public function fromWorkspace(User $actor, int $id, int $fileId, SaveSharedFileData $data): FileOperation
    {
        $this->verify($actor);
        $hash = $this->payloadHash('workspace:'.$id, $fileId, $data);
        if ($existing = $this->existing($actor, $data, $hash)) {
            return $existing;
        }
        $workspace = $this->workspaces->resolve($actor, $id, 'downloader');
        $this->workspaceAccess->copySource($workspace, $fileId);

        return $this->reserve($actor, (int) $workspace->user_id, $data, $hash, function () use ($actor, $id, $fileId): array {
            $workspace = $this->workspaces->resolve($actor, $id, 'downloader', true);
            $file = $this->workspaceAccess->copySource($workspace, $fileId, true);
            $this->workspaces->event($id, $actor->id, 'file_save_requested', $fileId);

            return [$file, ['workspace_id' => $id]];
        });
    }

    public function fromPlaylist(User $actor, string $token, int $entry, SaveSharedFileData $data): FileOperation
    {
        $this->verify($actor);
        $hash = $this->payloadHash('playlist:'.hash('sha256', $token), $entry, $data);
        if ($existing = $this->existing($actor, $data, $hash)) {
            return $existing;
        }
        $play = app(PlaySharedTrack::class);
        $initial = $play->copySource($actor, $token, $entry);

        return $this->reserve($actor, $initial['owner']->id, $data, $hash, function () use ($actor, $token, $entry, $play): array {
            $track = $play->copySource($actor, $token, $entry, true);

            return [$this->playlistSource($track), ['shared_playlist_entry_id' => $entry]];
        });
    }

    private function playlistSource(array $track): File|SharedChatCopySource
    {
        if ($track['file'] !== null) {
            return $track['file'];
        }
        $chat = $track['chat'];

        return new SharedChatCopySource($track['owner'], (int) $chat->id, (int) $chat->telegram_account_id, (int) $chat->chat_id, (int) $chat->telegram_message_id, $chat->name, $chat->mime_type, (int) $chat->size);
    }

    private function payloadHash(string $context, int $fileId, SaveSharedFileData $data): string
    {
        return hash('sha256', json_encode([$context, $fileId, $data->connectionId, $data->directoryId, $data->name], JSON_THROW_ON_ERROR));
    }

    private function existing(User $actor, SaveSharedFileData $data, string $hash): ?FileOperation
    {
        $grant = DB::table('shared_file_copies')->where('recipient_id', $actor->id)->where('request_id', $data->requestId)->first();
        if ($grant === null) {
            return null;
        }
        abort_unless(hash_equals($grant->payload_hash, $hash), 409, 'This request ID was already used for a different copy.');

        return FileOperation::query()->where('user_id', $actor->id)->findOrFail($grant->file_operation_id);
    }

    private function reserve(User $actor, int $ownerId, SaveSharedFileData $data, string $hash, \Closure $authorize): FileOperation
    {
        $operation = DB::transaction(function () use ($actor, $ownerId, $data, $hash, $authorize): FileOperation {
            // Opposite-direction copies acquire user locks in the same order.
            User::query()->whereIn('id', array_unique([$actor->id, $ownerId]))->orderBy('id')->lockForUpdate()->get();
            $actor = User::query()->findOrFail($actor->id);
            $this->verify($actor);
            if ($existing = $this->existing($actor, $data, $hash)) {
                return $existing;
            }
            [$source,$grant] = $authorize();
            $connection = TelegramConnection::query()->where('user_id', $actor->id)->where('status', 'connected')->where('encryption_mode', 'none')->lockForUpdate()->findOrFail($data->connectionId);
            if ($data->directoryId !== null) {
                Directory::query()->where('user_id', $actor->id)->where('purging', false)->findOrFail($data->directoryId);
            }
            if ($connection->method === TelegramMethod::Bot && $source->size > 20 * 1024 ** 2) {
                throw ValidationException::withMessages(['connection_id' => __('Bot uploads are limited to 20 MiB.')]);
            }
            $this->capacity->handle($actor, $source->size, $source->size, $connection->id);
            $name = trim($data->name ?? $source->name);
            if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\/\\\\]/u', $name)) {
                throw ValidationException::withMessages(['name' => __('Choose a valid filename.')]);
            }
            if (File::query()->where('user_id', $actor->id)->where('directory_id', $data->directoryId)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => __('Choose a non-empty name that is not already used in this folder.')]);
            }
            if ($connection->encryption_locked_at === null) {
                $connection->update(['encryption_locked_at' => now()]);
            }
            // Copy only the file's public name and content identity, never source metadata/tags or Telegram identifiers.
            $copy = $actor->files()->create([
                'directory_id' => $data->directoryId, 'telegram_account_id' => $connection->telegram_account_id,
                'telegram_connection_id' => $connection->id, 'telegram_chat_id' => $connection->chat_id,
                'name' => $name, 'original_name' => $name, 'extension' => mb_substr(pathinfo($name, PATHINFO_EXTENSION), 0, 16) ?: null,
                'mime_type' => $source->mime_type, 'file_type' => $source->file_type, 'size' => $source->size,
                'checksum' => $source->checksum, 'status' => FileStatus::Pending,
            ]);
            $operation = $actor->fileOperations()->create([
                'file_id' => $copy->id, 'telegram_account_id' => $connection->telegram_account_id, 'telegram_connection_id' => $connection->id,
                'operation' => FileOperationType::Copy, 'status' => 'pending', 'reserved_temp_bytes' => $source->size,
                'metadata' => ['shared_copy' => true, 'file_name' => $name, 'temp_path' => 'telegram-upload/'.Str::ulid(), 'random_id' => random_int(1, PHP_INT_MAX)],
            ]);
            DB::table('shared_file_copies')->insert([
                ...$grant, 'file_operation_id' => $operation->id, 'recipient_id' => $actor->id, 'source_file_id' => $source instanceof File ? $source->id : null,
                'request_id' => $data->requestId, 'payload_hash' => $hash, 'created_at' => now(),
            ]);

            return $operation;
        });
        if ($operation->wasRecentlyCreated) {
            TelegramOperationJob::dispatch($operation->id);
        }

        return $operation->refresh();
    }

    /** The worker can only read a cross-owner source through this server-created operation grant. */
    public function sourceForWorker(FileOperation $operation): File|SharedChatCopySource
    {
        $grant = DB::table('shared_file_copies')->where('file_operation_id', $operation->id)->where('recipient_id', $operation->user_id)->first();
        abort_if($grant === null, 404);
        $actor = User::query()->findOrFail($operation->user_id);
        $this->verify($actor);
        if ($grant->shared_playlist_entry_id !== null) {
            $source = $this->playlistSource(app(PlaySharedTrack::class)->copySourceByEntry($actor, (int) $grant->shared_playlist_entry_id));
            abort_unless($source instanceof File ? (int) $grant->source_file_id === $source->id : $grant->source_file_id === null, 404);
        } elseif ($grant->file_share_id !== null && $grant->source_file_id !== null) {
            $share = $this->access->resolveById((int) $grant->file_share_id);
            abort_if($share->recipient_id !== null && (int) $share->recipient_id !== $actor->id, 403);
            abort_unless($grant->password_fingerprint === $this->fingerprint($share), 403);
            // The transfer limit was consumed atomically at reservation; do not consume it again.
            $source = $this->access->copySource($share, (int) $grant->source_file_id);
        } elseif ($grant->workspace_id !== null && $grant->source_file_id !== null) {
            $source = $this->workspaces->locked($actor, (int) $grant->workspace_id, 'downloader', fn (object $workspace) => $this->workspaceAccess->copySource($workspace, (int) $grant->source_file_id, true));
        } else {
            abort(404);
        }
        $destination = File::query()->where('user_id', $actor->id)->findOrFail($operation->file_id);
        $connection = TelegramConnection::query()->where('user_id', $actor->id)->where('status', 'connected')->where('encryption_mode', 'none')->findOrFail($operation->telegram_connection_id);
        abort_unless($destination->telegram_connection_id === $connection->id && $destination->encryption_header === null && $source->size === $destination->size && $source->checksum === $destination->checksum, 409);
        abort_if($destination->directory_id !== null && ! Directory::query()->where('user_id', $actor->id)->where('purging', false)->whereKey($destination->directory_id)->exists(), 404);

        return $source;
    }
}
