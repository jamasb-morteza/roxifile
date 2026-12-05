<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Paginated, filterable file listing (spec §19, §45).
 *
 * All ids passed in must already be owner-validated by the caller. Sorting is
 * whitelisted; search keeps case-insensitive substring matching across
 * supported databases and adds PostgreSQL trigram matching when available.
 */
class SearchFiles
{
    public const SORTS = ['name', 'size', 'created_at', 'updated_at', 'file_type'];

    /**
     * @param  array{
     *     q?: ?string,
     *     description?: ?string,
     *     min_size?: ?int,
     *     max_size?: ?int,
     *     match_none?: bool,
     *     exclude_protected?: bool,
     *     file_type?: ?string,
     *     mime_type?: ?string,
     *     tag_ids?: ?list<int>,
     *     tag_mode?: ?string,
     *     telegram_account_id?: ?int,
     *     telegram_connection_id?: ?int,
     *     created_after?: ?string,
     *     created_before?: ?string,
     *     directory_id?: ?int,
     *     sort?: ?string,
     *     direction?: ?string,
     *     per_page?: ?int,
     *     trash?: bool,
     *     duplicates_only?: bool,
     *     global?: bool,
     *     conditions?: list<array<string, mixed>>,
     *     condition_mode?: string,
     * }  $filters
     * @return LengthAwarePaginator<int, File>
     */
    public function handle(User $user, array $filters = []): LengthAwarePaginator
    {
        $query = File::query()
            ->with(['account', 'connection.account', 'tags', 'directory' => fn ($query) => $query->withTrashed()])
            ->where('files.user_id', $user->id);

        if ($filters['match_none'] ?? false) {
            $query->whereRaw('1 = 0');
        }
        if ($filters['exclude_protected'] ?? false) {
            $query->whereDoesntHave('connection', fn ($connection) => $connection->where('encryption_mode', 'contents_and_metadata'));
        }
        if (isset($filters['min_size'])) {
            $query->where('files.size', '>=', $filters['min_size']);
        }
        if (isset($filters['max_size'])) {
            $query->where('files.size', '<=', $filters['max_size']);
        }
        if (($description = trim($filters['description'] ?? '')) !== '') {
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $description).'%';
            $query->whereRaw('files.description '.$this->likeOperator()." ? ESCAPE '!'", [$needle]);
        }

        if ($filters['duplicates_only'] ?? false) {
            // Only confirmed, unencrypted, owner-owned rows with a stored
            // SHA-256 are eligible. Ciphertext equality is not plaintext equality.
            $query->where('files.status', 'uploaded')->whereNull('files.deleted_at')
                ->whereNull('files.encryption_header')->whereRaw('length(files.checksum) = 64')
                ->whereDoesntHave('connection', fn ($connection) => $connection->where('encryption_mode', '!=', 'none'))
                ->whereExists(function (QueryBuilder $duplicates): void {
                    $duplicates->selectRaw('1')->from('files as duplicate')
                        ->whereColumn('duplicate.user_id', 'files.user_id')
                        ->whereColumn('duplicate.checksum', 'files.checksum')
                        ->whereColumn('duplicate.size', 'files.size')
                        ->whereColumn('duplicate.id', '!=', 'files.id')
                        ->where('duplicate.status', 'uploaded')->whereNull('duplicate.deleted_at')
                        ->whereNull('duplicate.encryption_header')
                        ->whereNotExists(fn (QueryBuilder $connections) => $connections->selectRaw('1')->from('telegram_connections')
                            ->whereColumn('telegram_connections.id', 'duplicate.telegram_connection_id')
                            ->where('encryption_mode', '!=', 'none'));
                });
        }

        if ($filters['trash'] ?? false) {
            $query->onlyTrashed();
        }

        if (! empty($filters['directory_id']) && ! ($filters['global'] ?? false)) {
            $query->where('files.directory_id', $filters['directory_id']);
        } elseif (! ($filters['trash'] ?? false) && ! ($filters['global'] ?? false)) {
            $query->whereNull('files.directory_id');
        }

        if (($q = trim($filters['q'] ?? '')) !== '') {
            $operator = $this->likeOperator();
            $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $trigramSearchEnabled = $this->trigramSearchEnabled();

            $query->whereIn('files.id', $this->matchingFileIds($user, $operator, $needle, $q, $trigramSearchEnabled));

            $this->orderByRelevance($query, $operator, $needle, $q, $trigramSearchEnabled);
        }

        if (! empty($filters['file_type'])) {
            $query->where('files.file_type', $filters['file_type']);
        }

        if (! empty($filters['mime_type'])) {
            $query->where('files.mime_type', $filters['mime_type']);
        }

        if (! empty($filters['tag_ids'])) {
            $tagIds = array_values(array_unique($filters['tag_ids']));
            $matchingTags = fn ($tags) => $tags->where('tags.user_id', $user->id)->whereIn('tags.id', $tagIds);

            match ($filters['tag_mode'] ?? 'any') {
                'all' => $query->whereHas('tags', $matchingTags, '=', count($tagIds)),
                'none' => $query->whereDoesntHave('tags', $matchingTags),
                default => $query->whereHas('tags', $matchingTags),
            };
        }

        if (! empty($filters['telegram_account_id'])) {
            $query->where('files.telegram_account_id', $filters['telegram_account_id']);
        }

        if (! empty($filters['telegram_connection_id'])) {
            $query->where('files.telegram_connection_id', $filters['telegram_connection_id']);
        }

        if (! empty($filters['created_after'])) {
            $query->whereDate('files.created_at', '>=', $filters['created_after']);
        }

        if (! empty($filters['created_before'])) {
            $query->whereDate('files.created_at', '<=', $filters['created_before']);
        }

        app(ApplyFileConditions::class)->handle($query, $user->id, $filters['conditions'] ?? [], $filters['condition_mode'] ?? 'all');

        $sort = in_array($filters['sort'] ?? '', self::SORTS, true)
            ? $filters['sort']
            : 'updated_at';

        $direction = strtolower($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query->orderBy("files.$sort", $direction)->orderBy('files.id', $direction);

        $perPage = min(max((int) ($filters['per_page'] ?? 50), 10), 100);

        /** @var LengthAwarePaginator<int, File> */
        return $query->paginate($perPage)->withQueryString();
    }

    /** @return 'ilike'|'like' */
    private function likeOperator(): string
    {
        return config('database.default') === 'pgsql' ? 'ilike' : 'like';
    }

    private function trigramSearchEnabled(): bool
    {
        if (config('database.default') !== 'pgsql') {
            return false;
        }

        $function = DB::selectOne("SELECT to_regprocedure('similarity(text,text)') IS NOT NULL AS available");

        return filter_var($function->available ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param 'ilike'|'like' $operator */
    private function matchingFileIds(User $user, string $operator, string $needle, string $search, bool $trigramSearchEnabled): QueryBuilder
    {
        $fileMatches = DB::table('files')
            ->select('files.id')
            ->where('files.user_id', $user->id)
            ->where(function (QueryBuilder $matches) use ($operator, $needle, $search, $trigramSearchEnabled): void {
                $matches->whereRaw("files.name $operator ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("files.description $operator ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("files.mime_type $operator ? ESCAPE '!'", [$needle])
                    ->orWhereRaw("files.file_type $operator ? ESCAPE '!'", [$needle]);

                if ($trigramSearchEnabled) {
                    $matches->orWhereRaw('files.name % ?', [$search])
                        ->orWhereRaw('files.description % ?', [$search]);
                }
            });

        $tagMatches = DB::table('file_tags')
            ->join('tags', 'tags.id', '=', 'file_tags.tag_id')
            ->join('files', 'files.id', '=', 'file_tags.file_id')
            ->where('files.user_id', $user->id)
            ->whereNull('tags.deleted_at')
            ->where('tags.user_id', $user->id)
            ->where(function (QueryBuilder $matches) use ($operator, $needle, $user): void {
                $matches->whereRaw("tags.name $operator ? ESCAPE '!'", [$needle])
                    ->orWhereExists(fn (QueryBuilder $aliases) => $aliases->selectRaw('1')->from('tag_aliases')
                        ->whereColumn('tag_aliases.tag_id', 'tags.id')
                        ->where('tag_aliases.user_id', $user->id)
                        ->whereRaw("tag_aliases.name $operator ? ESCAPE '!'", [$needle]));
            })
            ->select('file_tags.file_id');

        $directoryMatches = DB::table('directories')
            ->select('directories.id')
            ->where(function (QueryBuilder $matches) use ($operator, $needle, $search, $trigramSearchEnabled): void {
                $matches->whereRaw("directories.path $operator ? ESCAPE '!'", [$needle]);

                if ($trigramSearchEnabled) {
                    $matches->orWhereRaw('directories.path % ?', [$search]);
                }
            });

        $pathFileMatches = DB::table('files')
            ->select('files.id')
            ->where('files.user_id', $user->id)
            ->whereIn('files.directory_id', $directoryMatches);

        return $fileMatches->unionAll($tagMatches)->unionAll($pathFileMatches);
    }

    /**
     * @param  EloquentBuilder<File>  $query
     * @param  'ilike'|'like'  $operator
     */
    private function orderByRelevance(EloquentBuilder $query, string $operator, string $needle, string $search, bool $trigramSearchEnabled): void
    {
        $query->orderByRaw(
            'CASE WHEN LOWER(files.name) = LOWER(?) THEN 0 '
            ."WHEN files.name $operator ? ESCAPE '!' THEN 1 "
            ."WHEN EXISTS (SELECT 1 FROM directories WHERE directories.id = files.directory_id AND directories.path $operator ? ESCAPE '!') THEN 2 "
            ."WHEN files.description $operator ? ESCAPE '!' THEN 3 ELSE 4 END",
            [$search, $needle, $needle, $needle],
        );

        if ($trigramSearchEnabled) {
            $query->orderByRaw(
                'GREATEST('
                .'similarity(files.name, ?), '
                .'COALESCE(similarity(files.description, ?), 0), '
                .'COALESCE((SELECT similarity(directories.path, ?) FROM directories WHERE directories.id = files.directory_id), 0)'
                .') DESC',
                [$search, $search, $search],
            );
        }
    }
}
