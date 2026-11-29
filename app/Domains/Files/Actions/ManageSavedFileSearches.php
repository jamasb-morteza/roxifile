<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\FileConditionTree;
use App\Domains\Files\Data\SavedFileSearchData;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageSavedFileSearches
{
    public const DEFAULT_FILTERS = [
        'q' => null, 'description' => null, 'file_type' => null, 'mime_type' => null,
        'tag_ids' => [], 'tag_mode' => 'any', 'telegram_connection_id' => null,
        'created_after' => null, 'created_before' => null, 'min_size' => null, 'max_size' => null,
        'directory_id' => null, 'scope' => 'all', 'sort' => 'updated_at', 'direction' => 'desc',
        'condition_mode' => 'all', 'conditions' => [],
    ];

    public function list(User $user): array
    {
        return $this->query($user->id)->orderBy('kind')->orderBy('name')->orderBy('id')->get()
            ->map($this->serialize(...))->all();
    }

    public function find(User $user, int $id): array
    {
        $row = $this->query($user->id)->where('id', $id)->first();
        abort_if($row === null, 404);

        return $this->serialize($row);
    }

    public function save(User $user, SavedFileSearchData $data, ?int $id = null): array
    {
        return DB::transaction(function () use ($user, $data, $id): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $query = $this->query($user->id);
            abort_if($id !== null && ! (clone $query)->where('id', $id)->exists(), 404);
            if ((clone $query)->where('kind', $data->kind)->where('name', $data->name)->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                throw ValidationException::withMessages(['name' => __('A saved view with this name already exists.')]);
            }
            if ($id === null && (clone $query)->count() >= 100) {
                throw ValidationException::withMessages(['name' => __('You can save up to 100 views.')]);
            }

            $filters = array_replace(self::DEFAULT_FILTERS, array_filter($data->filters, fn ($value) => $value !== null && $value !== ''));
            foreach (['telegram_connection_id', 'directory_id', 'min_size', 'max_size'] as $key) {
                $filters[$key] = $filters[$key] === null ? null : (int) $filters[$key];
            }
            $filters['tag_ids'] = array_values(array_unique(array_map(intval(...), $filters['tag_ids'])));
            $filters['conditions'] = FileConditionTree::mapLeaves($filters['conditions'], function (array $condition): array {
                if (in_array($condition['field'], ['size', 'tag', 'telegram_connection_id'], true) || $condition['operator'] === 'last_days') {
                    $condition['value'] = (int) $condition['value'];
                }

                return $condition;
            });
            if ($filters['scope'] === 'all') {
                $filters['directory_id'] = null;
            }
            if ($this->hasUnavailableRules($user, $filters)) {
                throw ValidationException::withMessages(['filters' => __('A saved view contains an unavailable tag, folder or storage source.')]);
            }
            $attributes = ['name' => $data->name, 'kind' => $data->kind, 'filters' => json_encode($filters, JSON_THROW_ON_ERROR), 'updated_at' => now()];
            if ($id === null) {
                $id = $query->insertGetId(['user_id' => $user->id, 'created_at' => now(), ...$attributes]);
            } else {
                $query->where('id', $id)->update($attributes);
            }

            return $this->find($user, $id);
        });
    }

    public function delete(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($this->query($user->id)->where('id', $id)->delete() === 0, 404);
        });
    }

    /** A missing reference must not silently broaden a saved query (especially NOT tags). */
    public function hasUnavailableRules(User $user, array $filters): bool
    {
        $conditions = collect(FileConditionTree::leaves($filters['conditions'] ?? []));
        $ids = array_values(array_unique([...($filters['tag_ids'] ?? []), ...$conditions->where('field', 'tag')->pluck('value')->all()]));
        $connections = array_values(array_unique(array_filter([$filters['telegram_connection_id'] ?? null, ...$conditions->where('field', 'telegram_connection_id')->pluck('value')->all()], fn ($id) => $id !== null)));
        if ($connections !== [] && $user->telegramConnections()->whereIn('id', $connections)->where('encryption_mode', '!=', 'contents_and_metadata')->count() !== count($connections)) {
            return true;
        }
        if ($ids !== [] && $user->tags()->whereIn('id', $ids)->count() !== count($ids)) {
            return true;
        }
        if (isset($filters['directory_id']) && ! $user->directories()->whereKey($filters['directory_id'])->exists()) {
            return true;
        }

        return false;
    }

    /** Rewrites canonical tag references under the tag owner's transaction lock. */
    public function mergeTag(int $userId, int $sourceId, int $targetId): void
    {
        foreach ($this->query($userId)->get(['id', 'filters']) as $row) {
            $filters = json_decode($row->filters, true, flags: JSON_THROW_ON_ERROR);
            $updated = false;
            $conditions = FileConditionTree::mapLeaves($filters['conditions'] ?? [], function (array $condition) use ($sourceId, $targetId, &$updated): array {
                if ($condition['field'] === 'tag' && $condition['value'] === $sourceId) {
                    $condition['value'] = $targetId;
                    $updated = true;
                }

                return $condition;
            });
            if (! $updated && ! in_array($sourceId, $filters['tag_ids'] ?? [], true)) {
                continue;
            }
            $filters['conditions'] = $conditions;
            $filters['tag_ids'] = array_values(array_unique(array_map(fn (int $id): int => $id === $sourceId ? $targetId : $id, $filters['tag_ids'])));
            $this->query($userId)->where('id', $row->id)->update(['filters' => json_encode($filters, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }
    }

    private function query(int $userId): Builder
    {
        return DB::table('saved_file_searches')->where('user_id', $userId);
    }

    private function serialize(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'kind' => $row->kind, 'filters' => array_replace(self::DEFAULT_FILTERS, json_decode($row->filters, true, flags: JSON_THROW_ON_ERROR))];
    }
}
