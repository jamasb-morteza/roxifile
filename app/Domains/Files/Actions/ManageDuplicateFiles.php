<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\CleanupDuplicatesData;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageDuplicateFiles
{
    private const LIMIT = 100;

    public function __construct(private readonly DeleteFile $deleteFile) {}

    /** @return array<string, mixed> */
    public function preview(User $user, File $file): array
    {
        return DB::transaction(function () use ($user, $file): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            return $this->snapshot($user, $file->id);
        });
    }

    /** @return array<string, mixed> */
    public function cleanup(User $user, File $file, CleanupDuplicatesData $data): array
    {
        return DB::transaction(function () use ($user, $file, $data): array {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            $snapshot = $this->snapshot($user, $file->id);
            abort_unless(hash_equals($snapshot['fingerprint'], $data->fingerprint), 409, __('Duplicate group changed. Review it again.'));
            $rows = collect($snapshot['files'])->keyBy('id');
            $keep = $rows->get($data->keepId);
            if ($snapshot['truncated'] || $keep === null || ! $keep['can_keep'] || in_array($data->keepId, $data->fileIds, true)) {
                $this->invalid();
            }
            foreach ($data->fileIds as $id) {
                if (! ($rows->get($id)['can_trash'] ?? false)) {
                    $this->invalid();
                }
            }
            // Owner serialization and locked members cover the check and all
            // Trash transitions. Never run remote deletion from this action.
            $files = File::query()->where('user_id', $user->id)->whereIn('id', $data->fileIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($files->count() === count($data->fileIds), 409);
            foreach ($files as $candidate) {
                $this->deleteFile->handle($candidate);
            }

            return ['trashed' => $files->count(), 'potential_bytes' => $files->sum('size'), 'freed_bytes' => 0, 'keep_id' => $data->keepId];
        });
    }

    /** Review only the retained file and the exact archived source, including Trash. */
    public function retirementPreview(User $user, File $target, File $source, bool $observed = false, ?int $retirementId = null): array
    {
        return $this->snapshot($user, $target->id, $source->id, $observed, $retirementId);
    }

    /** @return Builder<File> */
    private function candidates(User $user): Builder
    {
        return File::query()->where('user_id', $user->id)->where('status', 'uploaded')->whereNull('encryption_header')
            ->whereHas('connection', fn ($query) => $query->where('user_id', $user->id)->where('encryption_mode', 'none'));
    }

    /** @return array<string, mixed> */
    private function snapshot(User $user, int $anchorId, ?int $retiredId = null, bool $observed = false, ?int $retirementId = null): array
    {
        $anchor = $this->candidates($user)->lockForUpdate()->findOrFail($anchorId);
        if (! is_string($anchor->checksum) || ! preg_match('/^[a-f0-9]{64}$/D', $anchor->checksum) || $anchor->size < 1) {
            $this->invalid();
        }
        $query = $this->candidates($user)->where('checksum', $anchor->checksum)->where('size', $anchor->size);
        if ($retiredId !== null) {
            $query = File::withTrashed()->where('user_id', $user->id)->whereIn('id', [$anchorId, $retiredId])
                ->whereIn('status', ['uploaded', 'deleting'])->whereNull('encryption_header')
                ->whereHas('connection', fn ($query) => $query->where('user_id', $user->id)->where('encryption_mode', 'none'))
                ->when(! $observed, fn ($query) => $query->where('checksum', $anchor->checksum))->where('size', $anchor->size);
        }

        $count = (clone $query)->count();
        $files = $query->orderBy('id')->limit(self::LIMIT)->lockForUpdate()->with(['connection', 'directory', 'tags'])->get();
        $ids = $files->modelKeys();
        $reasons = array_fill_keys($ids, []);
        $add = function (iterable $matches, string $reason) use (&$reasons): void {
            foreach ($matches as $id) {
                if (isset($reasons[$id])) {
                    $reasons[$id][] = $reason;
                }
            }
        };

        // Preserve existing explicit references, even inactive historical
        // memberships, instead of guessing that they are safe to remove.
        foreach ([
            'file_share_items' => ['file_id', 'shared'],
            'personal_file_collection_items' => ['file_id', 'collection'],
            'file_version_members' => ['file_id', 'version'],
            'file_version_groups' => ['current_file_id', 'version'],
            'encrypted_file_grants' => ['file_id', 'shared'],
            'encrypted_collection_entries' => ['file_id', 'shared'],
            'workspace_file_comments' => ['file_id', 'workspace'],
            'workspace_events' => ['file_id', 'workspace'],
            'shared_playlist_entries' => ['file_id', 'playlist'],
            'media_playlists' => ['cover_file_id', 'playlist'],
            'media_playback_events' => ['file_id', 'media_history'],
            'media_track_preferences' => ['file_id', 'media_history'],
            'file_request_submissions' => ['file_id', 'request'],
            'telegram_import_requests' => ['file_id', 'import'],
            'shared_file_copies' => ['source_file_id', 'copy'],
            'file_share_events' => ['file_id', 'shared'],
        ] as $table => [$column, $reason]) {
            $add(DB::table($table)->whereIn($column, $ids)->distinct()->pluck($column), $reason);
        }

        $add(DB::table('personal_file_marks')->where('user_id', $user->id)->whereIn('file_id', $ids)->whereNotNull('starred_at')->pluck('file_id'), 'favorite');

        // Playlist membership is JSON, not a foreign key. Use indexed owner
        // scope and the database JSON predicate rather than loading all lists.
        $playlistMembers = DB::table('media_playlists')->where('user_id', $user->id)
            ->where(function ($query) use ($ids): void {
                foreach ($ids as $id) {
                    $query->orWhereJsonContains('file_ids', $id)->orWhereJsonContains('file_ids', (string) $id);
                }
            })->select('file_ids')->cursor();
        foreach ($playlistMembers as $playlist) {
            $add(array_map(intval(...), json_decode($playlist->file_ids, true, flags: JSON_THROW_ON_ERROR)), 'playlist');
        }

        $add(DB::table('resumable_uploads')->whereIn('publication_file_id', $ids)->where('state', '!=', 'cleaned')->pluck('publication_file_id'), 'transfer');
        $active = FileOperation::query()->whereNotIn('status', ['completed', 'cancelled', 'failed'])->when($retirementId !== null, fn ($q) => $q->where('id', '!=', $retirementId));
        $add((clone $active)->whereIn('file_id', $ids)->pluck('file_id'), 'transfer');
        foreach (['source_file_id', 'text_edit->base_file_id'] as $key) {
            $query = FileOperation::query()->where('user_id', $user->id)->where(function ($query) use ($ids, $key): void {
                foreach ($ids as $id) {
                    $query->orWhere('metadata->'.$key, $id);
                }
            });
            if ($key === 'source_file_id') {
                $query->whereNotIn('status', ['completed', 'cancelled', 'failed']);
            }
            foreach ($query->select('metadata')->cursor() as $operation) {
                $add([$key === 'source_file_id' ? ($operation->metadata['source_file_id'] ?? null) : ($operation->metadata['text_edit']['base_file_id'] ?? null)], 'transfer');
            }
        }

        $folderRoots = DB::table('file_shares')->where('user_id', $user->id)->where('kind', 'folder')->whereNotNull('directory_id')->pluck('directory_id')
            ->merge(DB::table('workspaces')->where('user_id', $user->id)->whereNotNull('directory_id')->pluck('directory_id'));
        $rootPaths = DB::table('directories')->where('user_id', $user->id)->whereIn('id', $folderRoots)->pluck('path')->all();
        $hasSmart = DB::table('media_playlists')->where('user_id', $user->id)->whereNotNull('smart_rules')->exists();
        $remotePairs = $files->filter(fn (File $candidate): bool => $candidate->telegram_chat_id !== null && $candidate->telegram_message_id > 0);
        $aliases = [];
        $mediaReferences = [];
        if ($remotePairs->isNotEmpty()) {
            $pairs = function ($query, string $chat, string $message) use ($remotePairs): void {
                foreach ($remotePairs as $candidate) {
                    $query->orWhere(fn ($pair) => $pair->where($chat, $candidate->telegram_chat_id)->where($message, $candidate->telegram_message_id));
                }
            };
            $aliases = File::withTrashed()->where(fn ($query) => $pairs($query, 'telegram_chat_id', 'telegram_message_id'))
                ->groupBy('telegram_chat_id', 'telegram_message_id')->havingRaw('COUNT(*) > 1')
                ->get(['telegram_chat_id', 'telegram_message_id'])->mapWithKeys(fn (File $row): array => [$row->telegram_chat_id.':'.$row->telegram_message_id => true])->all();
            $mediaReferences = DB::table('media_tracks')->join('media_sources', 'media_sources.id', '=', 'media_tracks.media_source_id')
                ->where(fn ($query) => $pairs($query, 'media_sources.chat_id', 'media_tracks.telegram_message_id'))
                ->distinct()->get(['media_sources.chat_id', 'media_tracks.telegram_message_id'])
                ->mapWithKeys(fn (object $row): array => [$row->chat_id.':'.$row->telegram_message_id => true])->all();
        }
        $rows = [];
        foreach ($files as $candidate) {
            $id = $candidate->id;
            $remote = $candidate->telegram_chat_id !== null && $candidate->telegram_message_id > 0
                && $candidate->telegram_account_id !== null && $candidate->connection?->telegram_account_id === $candidate->telegram_account_id
                && $candidate->connection?->chat_id === $candidate->telegram_chat_id
                && $candidate->connection?->status->value === 'connected';
            if (! $remote || isset($candidate->metadata['reconciliation'])) {
                $reasons[$id][] = 'unverified';
            }
            $remoteKey = $candidate->telegram_chat_id.':'.$candidate->telegram_message_id;
            if ($remote && (isset($aliases[$remoteKey]) || isset($mediaReferences[$remoteKey]))) {
                $reasons[$id][] = 'remote_reference';
            }
            $path = $candidate->directory?->path;
            if ($candidate->directory_id !== null && ($path === null || $candidate->directory?->purging || $candidate->directory?->user_id !== $user->id)) {
                $reasons[$id][] = 'unverified';
            }
            if ($path !== null && array_any($rootPaths, fn (string $root): bool => $path === $root || str_starts_with($path, $root.'/'))) {
                $reasons[$id][] = 'shared_folder';
            }
            if ($hasSmart && $candidate->file_type->value === 'audio') {
                $reasons[$id][] = 'playlist';
            }
            if ($candidate->tags->isNotEmpty() || filled($candidate->description) || filled($candidate->metadata['media_details'] ?? null)) {
                $reasons[$id][] = 'metadata';
            }
            $blocked = array_values(array_unique($reasons[$id]));
            sort($blocked);
            $rows[] = [
                'id' => $id, 'name' => $candidate->name, 'directory' => $path, 'connection' => $candidate->connection?->name,
                'size' => $candidate->size, 'updated_at' => $candidate->updated_at?->toIso8601String(),
                'can_keep' => $remote && ! in_array('unverified', $blocked, true) && ! in_array('transfer', $blocked, true),
                'can_trash' => $blocked === [],
                'blockers' => $blocked,
                // Opaque state digest binds remote identity and metadata without
                // returning Telegram message/account identifiers to the UI.
                'state' => hash('sha256', json_encode([$candidate->getRawOriginal(), $candidate->tags->modelKeys(), $candidate->connection?->getRawOriginal('updated_at'), $path], JSON_THROW_ON_ERROR)),
            ];
        }
        $truncated = $count > self::LIMIT;
        $canKeep = array_values(array_filter($rows, fn (array $row): bool => $row['can_keep']));
        $safe = array_values(array_filter($rows, fn (array $row): bool => $row['can_trash']));
        $recommended = collect($canKeep)->first(fn (array $row): bool => ! $row['can_trash']) ?? ($canKeep[0] ?? null);
        $potential = $truncated || $recommended === null ? 0 : $anchor->size * (count($safe) - (int) $recommended['can_trash']);
        $fingerprint = hash_hmac('sha256', json_encode([$user->id, $anchor->checksum, $anchor->size, $count, $rows], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return ['checksum' => $anchor->checksum, 'size' => $anchor->size, 'count' => $count, 'truncated' => $truncated,
            'files' => array_map(fn (array $row): array => array_diff_key($row, ['state' => true]), $rows),
            'recommended_keep_id' => $recommended['id'] ?? null, 'potential_bytes' => $potential, 'fingerprint' => $fingerprint];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file_ids' => __('Choose a retained file and eligible duplicates without protected dependencies.')]);
    }
}
