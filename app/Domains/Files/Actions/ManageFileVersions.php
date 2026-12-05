<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\ChangeFileVersionData;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageFileVersions
{
    private const MAX_VERSIONS = 100;

    /** @return array<string, mixed> */
    public function history(User $user, File $file): array
    {
        return DB::transaction(function () use ($user, $file): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $anchor = $this->owned($user, $file->id);
            $this->requireEligible($anchor);
            $group = $this->group($user, $anchor->id);

            return $this->snapshot($user, $anchor, $group);
        });
    }

    /** @return array<string, mixed> */
    public function change(User $user, File $file, ChangeFileVersionData $data): array
    {
        return DB::transaction(function () use ($user, $file, $data): array {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            $anchor = $this->owned($user, $file->id);
            $this->requireEligible($anchor);
            $group = $this->group($user, $anchor->id);
            $revision = $group === null ? 0 : (int) $group->revision;
            $head = $group === null ? $anchor->id : ($group->current_file_id === null ? null : (int) $group->current_file_id);
            abort_if($revision !== $data->expectedRevision || $head !== $data->expectedCurrentFileId, 409, __('Version history changed. Refresh and try again.'));

            $target = $this->owned($user, $data->fileId);
            $this->requireEligible($target);
            if ($data->operation === 'append') {
                if ($head === null) {
                    $this->invalid();
                }
                $current = $head === $anchor->id ? $anchor : $this->owned($user, $head);
                $this->requireEligible($current);
                if ($target->id === $current->id ||
                    $target->directory_id !== $current->directory_id ||
                    $target->telegram_connection_id !== $current->telegram_connection_id ||
                    $target->telegram_account_id !== $current->telegram_account_id ||
                    $target->telegram_chat_id !== $current->telegram_chat_id ||
                    $target->telegram_message_id === $current->telegram_message_id ||
                    DB::table('file_version_members')->where('file_id', $target->id)->exists()) {
                    $this->invalid();
                }
                if ($group === null) {
                    $id = DB::table('file_version_groups')->insertGetId([
                        'user_id' => $user->id, 'current_file_id' => $anchor->id, 'revision' => 0,
                        'next_version' => 2, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('file_version_members')->insert(['group_id' => $id, 'file_id' => $anchor->id, 'version' => 1, 'created_at' => now()]);
                    $group = $this->group($user, $anchor->id);
                }
                if ((int) $group->next_version > self::MAX_VERSIONS ||
                    DB::table('file_version_members')->join('files', 'files.id', '=', 'file_version_members.file_id')
                        ->where('group_id', $group->id)->where('files.telegram_chat_id', $target->telegram_chat_id)
                        ->where('files.telegram_message_id', $target->telegram_message_id)->exists()) {
                    $this->invalid();
                }
                DB::table('file_version_members')->insert([
                    'group_id' => $group->id, 'file_id' => $target->id, 'version' => $group->next_version, 'created_at' => now(),
                ]);
                DB::table('file_version_groups')->where('id', $group->id)->update([
                    'current_file_id' => $target->id, 'revision' => $revision + 1,
                    'next_version' => $group->next_version + 1, 'updated_at' => now(),
                ]);
            } else {
                if ($group === null || ! DB::table('file_version_members')->where('group_id', $group->id)->where('file_id', $target->id)->exists()) {
                    $this->invalid();
                }
                if ($head !== $target->id) {
                    DB::table('file_version_groups')->where('id', $group->id)->update([
                        'current_file_id' => $target->id, 'revision' => $revision + 1, 'updated_at' => now(),
                    ]);
                }
            }

            return $this->snapshot($user, $anchor, $this->group($user, $anchor->id));
        });
    }

    private function owned(User $user, int $id): File
    {
        return File::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
    }

    private function group(User $user, int $fileId): ?object
    {
        return DB::table('file_version_groups')->join('file_version_members', 'file_version_members.group_id', '=', 'file_version_groups.id')
            ->where('file_version_groups.user_id', $user->id)->where('file_version_members.file_id', $fileId)
            ->select('file_version_groups.*')->first();
    }

    private function requireEligible(File $file): void
    {
        if (! $this->eligible($file)) {
            $this->invalid();
        }
    }

    private function eligible(File $file): bool
    {
        return ! $file->trashed() && $file->status === FileStatus::Uploaded && $file->encryption_header === null
            && $file->connection?->encryption_mode === 'none' && $file->connection?->user_id === $file->user_id
            && $file->telegram_chat_id !== null && $file->telegram_message_id > 0
            && $file->connection?->chat_id === $file->telegram_chat_id && $file->connection?->telegram_account_id === $file->telegram_account_id
            && $file->telegram_account_id !== null && ! isset($file->metadata['reconciliation']);
    }

    /** @param list<int> $fileIds
     * @return array<int, array{version:int,current:bool}>
     */
    public function markers(User $user, array $fileIds): array
    {
        if ($fileIds === []) {
            return [];
        }

        return DB::table('file_version_members')->join('file_version_groups', 'file_version_groups.id', '=', 'file_version_members.group_id')
            ->where('file_version_groups.user_id', $user->id)->whereIn('file_version_members.file_id', $fileIds)
            ->get(['file_version_members.file_id', 'file_version_members.version', 'file_version_groups.current_file_id'])
            ->mapWithKeys(fn (object $member): array => [(int) $member->file_id => [
                'version' => (int) $member->version, 'current' => (int) $member->file_id === (int) $member->current_file_id,
            ]])->all();
    }

    /** @return array<string, mixed> */
    private function snapshot(User $user, File $anchor, ?object $group): array
    {
        $members = $group === null
            ? collect([$this->summary($anchor, 1, $anchor->created_at?->toIso8601String())])
            : File::withTrashed()->where('files.user_id', $user->id)->with('connection')
                ->join('file_version_members', 'files.id', '=', 'file_version_members.file_id')
                ->where('group_id', $group->id)->whereNull('files.encryption_header')->whereHas('connection', fn ($query) => $query->where('encryption_mode', 'none')->where('user_id', $user->id))->orderBy('version')
                ->get(['files.*', 'file_version_members.version as version_number', 'file_version_members.created_at as version_created_at'])
                ->map(fn (File $member): array => $this->summary($member, (int) $member->version_number, $member->version_created_at));
        $head = $group === null ? $anchor->id : ($group->current_file_id === null ? null : (int) $group->current_file_id);
        $current = $head === $anchor->id ? $anchor : ($head === null ? null : File::query()->where('user_id', $user->id)->with('connection')->find($head));
        $canAppend = $current !== null && $this->eligible($current) && ($group === null || $group->next_version <= self::MAX_VERSIONS);
        $candidates = ! $canAppend
            ? collect()
            : File::query()->where('user_id', $user->id)->where('telegram_connection_id', $current->telegram_connection_id)
                ->where('telegram_account_id', $current->telegram_account_id)->where('telegram_chat_id', $current->telegram_chat_id)
                ->where('directory_id', $current->directory_id)->where('status', FileStatus::Uploaded)
                ->whereNull('encryption_header')->where('telegram_message_id', '>', 0)->where('telegram_message_id', '!=', $current->telegram_message_id)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('file_version_members')->whereColumn('file_version_members.file_id', 'files.id'))
                ->orderByDesc('id')->limit(100)->get(['id', 'name', 'size', 'mime_type', 'checksum', 'metadata'])
                ->reject(fn (File $candidate): bool => isset($candidate->metadata['reconciliation']))
                ->map(fn (File $candidate): array => $candidate->only(['id', 'name', 'size', 'mime_type', 'checksum']))->values();

        return ['revision' => $group === null ? 0 : (int) $group->revision, 'current_file_id' => $head, 'can_append' => $canAppend, 'versions' => $members->values(), 'candidates' => $candidates];
    }

    /** @return array<string, mixed> */
    private function summary(File $file, int $version, ?string $created): array
    {
        $available = $this->eligible($file);

        return [
            'id' => $file->id, 'version' => $version, 'name' => $file->name, 'size' => $file->size,
            'mime_type' => $file->mime_type, 'checksum' => $file->checksum, 'created_at' => $created === null ? null : Carbon::parse($created)->toIso8601String(),
            'available' => $available, 'trashed' => $file->trashed(),
        ];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file_id' => __('Only eligible independent stored files can be linked or restored as versions.')]);
    }
}
