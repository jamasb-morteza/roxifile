<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\PersonalOrganizationData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManagePersonalOrganization
{
    public const MAX_STARRED = 1000;

    public const MAX_PINS = 100;

    public const MAX_RECENT = 100;

    public const MAX_COLLECTIONS = 100;

    public const MAX_COLLECTION_ITEMS = 1000;

    /** Only owner-owned, uploaded plaintext files with a live storage connection. */
    private function files(User $user): Builder
    {
        return File::query()->where('files.user_id', $user->id)->where('files.status', 'uploaded')->whereNull('files.encryption_header')
            ->whereHas('connection', fn ($query) => $query->where('user_id', $user->id)->where('encryption_mode', 'none'))
            ->where(fn ($query) => $query->whereNull('files.directory_id')->orWhereHas('directory', fn ($directory) => $directory->where('user_id', $user->id)->where('purging', false)));
    }

    private function directories(User $user): Builder
    {
        return Directory::query()->where('directories.user_id', $user->id)->where('directories.purging', false);
    }

    private function collections(User $user): QueryBuilder
    {
        return DB::table('personal_file_collections')->where('user_id', $user->id);
    }

    private function fileMarks(User $user): QueryBuilder
    {
        return DB::table('personal_file_marks')->where('user_id', $user->id);
    }

    private function directoryMarks(User $user): QueryBuilder
    {
        return DB::table('personal_directory_marks')->where('user_id', $user->id);
    }

    private function collection(User $user, int $id): object
    {
        $row = $this->collections($user)->where('id', $id)->first(['id', 'name']);
        abort_if($row === null, 404);

        return $row;
    }

    /** Bounded navigation/selection state, no protected names or content. */
    public function summary(User $user): array
    {
        return [
            'starred_file_ids' => $this->files($user)->whereIn('files.id', $this->fileMarks($user)->whereNotNull('starred_at')->select('file_id'))->limit(self::MAX_STARRED)->pluck('files.id')->all(),
            'starred_directory_ids' => $this->directories($user)->whereIn('directories.id', $this->directoryMarks($user)->whereNotNull('starred_at')->select('directory_id'))->limit(self::MAX_STARRED)->pluck('directories.id')->all(),
            'pins' => $this->directories($user)->whereIn('directories.id', $this->directoryMarks($user)->whereNotNull('pinned_at')->select('directory_id'))
                ->orderBy('name')->orderBy('id')->limit(self::MAX_PINS)->get(['id', 'name', 'path'])->all(),
            'collections' => $this->collections($user)->orderBy('name')->orderBy('id')->limit(self::MAX_COLLECTIONS)->get(['id', 'name'])->all(),
        ];
    }

    public function browse(User $user, string $view, ?int $collectionId): array
    {
        $collection = $view === 'collection' ? $this->collection($user, $collectionId ?? 0) : null;
        $query = $this->files($user)->with('directory:id,path');
        $directories = [];
        if ($view === 'favorites') {
            $query->whereIn('files.id', $this->fileMarks($user)->whereNotNull('starred_at')->select('file_id'));
            $directories = $this->directories($user)->whereIn('directories.id', $this->directoryMarks($user)->whereNotNull('starred_at')->select('directory_id'))
                ->orderBy('name')->orderBy('id')->paginate(50, ['id', 'name', 'path'], 'folders_page')->withQueryString();
        } elseif ($view === 'recent') {
            $query->join('personal_file_marks as marks', 'marks.file_id', '=', 'files.id')->where('marks.user_id', $user->id)->whereNotNull('marks.opened_at')->orderByDesc('marks.opened_at');
        } else {
            $query->whereIn('files.id', DB::table('personal_file_collection_items')->where('collection_id', $collection->id)->select('file_id'));
        }

        return [
            'collection' => $collection,
            'view' => $view,
            'folders' => $directories,
            'files' => $query->orderBy('files.name')->orderBy('files.id')->paginate(50, ['files.id', 'files.uuid', 'files.name', 'files.size', 'files.directory_id'])->withQueryString()
                ->through(fn (File $file): array => ['id' => $file->id, 'uuid' => $file->uuid, 'name' => $file->name, 'size' => $file->size, 'path' => $file->directory?->path ?? '/']),
        ];
    }

    public function change(User $user, PersonalOrganizationData $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($owner->deletion_requested_at !== null, 409);
            $ids = $data->fileIds;
            $op = $data->operation;
            $collection = in_array($op, ['rename_collection', 'delete_collection', 'add_files', 'remove_files'], true)
                ? $this->collection($user, $data->collectionId ?? 0) : null;

            // Validate every member under the same owner lock used by move/trash.
            if (in_array($op, ['star_files', 'record_open', 'add_files', 'create_collection'], true) && $ids !== []) {
                $files = $this->files($user)->whereKey($ids)->orderBy('files.id')->lockForUpdate()->get(['files.id']);
                abort_unless($files->count() === count($ids), 404);
            }
            if (in_array($op, ['star_directory', 'pin_directory'], true)) {
                $this->directories($user)->lockForUpdate()->findOrFail($data->directoryId);
                $column = $op === 'star_directory' ? 'starred_at' : 'pinned_at';
                $limit = $op === 'star_directory' ? self::MAX_STARRED : self::MAX_PINS;
                $marks = $this->directoryMarks($user);
                $this->checkCapacity((clone $marks)->whereNotNull($column)->where('directory_id', '!=', $data->directoryId), $data->enabled ? 1 : 0, $limit);
                $this->mark('personal_directory_marks', $user, 'directory_id', [$data->directoryId], $column, $data->enabled);
                (clone $marks)->whereNull('starred_at')->whereNull('pinned_at')->delete();
            } elseif ($op === 'star_files') {
                $this->checkCapacity($this->fileMarks($user)->whereNotNull('starred_at')->whereNotIn('file_id', $ids), $data->enabled ? count($ids) : 0, self::MAX_STARRED);
                $this->mark('personal_file_marks', $user, 'file_id', $ids, 'starred_at', $data->enabled);
                $this->pruneFileMarks($user);
            } elseif ($op === 'record_open') {
                $this->mark('personal_file_marks', $user, 'file_id', $ids, 'opened_at', true);
                $recent = $this->fileMarks($user)->whereNotNull('opened_at')->orderByDesc('opened_at')->orderByDesc('file_id')->limit(self::MAX_RECENT)->pluck('file_id');
                $this->fileMarks($user)->whereNotNull('opened_at')->whereNotIn('file_id', $recent)->update(['opened_at' => null]);
                $this->pruneFileMarks($user);
            } elseif ($op === 'clear_recent') {
                $this->fileMarks($user)->whereNotNull('opened_at')->update(['opened_at' => null]);
                $this->pruneFileMarks($user);
            } elseif ($op === 'delete_collection') {
                $this->collections($user)->where('id', $collection->id)->delete();
            } elseif ($op === 'create_collection' || $op === 'rename_collection') {
                $name = trim((string) $data->name);
                if ($name === '' || $this->collections($user)->where('name', $name)->when($collection, fn ($query) => $query->where('id', '!=', $collection->id))->exists()) {
                    throw ValidationException::withMessages(['name' => __('A collection with this name already exists or the name is empty.')]);
                }
                if ($op === 'create_collection') {
                    $this->checkCapacity($this->collections($user), 1, self::MAX_COLLECTIONS);
                    $id = $this->collections($user)->insertGetId(['user_id' => $user->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
                    $this->attach($id, $ids);
                } else {
                    $this->collections($user)->where('id', $collection->id)->update(['name' => $name, 'updated_at' => now()]);
                }
            } elseif ($op === 'add_files') {
                $this->attach($collection->id, $ids);
            } elseif ($op === 'remove_files') {
                // Remove only references belonging to the caller's collection,
                // even if the original file is currently in Trash.
                DB::table('personal_file_collection_items')->where('collection_id', $collection->id)->whereIn('file_id', $ids)->delete();
            }

            return $this->summary($user);
        });
    }

    private function mark(string $table, User $user, string $key, array $ids, string $column, bool $enabled): void
    {
        if ($enabled) {
            DB::table($table)->upsert(array_map(fn (int $id): array => ['user_id' => $user->id, $key => $id, $column => $column === 'opened_at' ? now()->format('Y-m-d H:i:s.u') : now()], $ids), ['user_id', $key], [$column]);
        } else {
            DB::table($table)->where('user_id', $user->id)->whereIn($key, $ids)->update([$column => null]);
        }
    }

    private function pruneFileMarks(User $user): void
    {
        $this->fileMarks($user)->whereNull('starred_at')->whereNull('opened_at')->delete();
    }

    private function attach(int $collectionId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->checkCapacity(DB::table('personal_file_collection_items')->where('collection_id', $collectionId)->whereNotIn('file_id', $ids), count($ids), self::MAX_COLLECTION_ITEMS);
        DB::table('personal_file_collection_items')->insertOrIgnore(array_map(fn (int $id): array => ['collection_id' => $collectionId, 'file_id' => $id, 'created_at' => now()], $ids));
    }

    private function checkCapacity(QueryBuilder $query, int $additional, int $limit): void
    {
        if ($additional > 0 && $query->count() + $additional > $limit) {
            throw ValidationException::withMessages(['organization' => __('Personal organization limit reached.')]);
        }
    }
}
