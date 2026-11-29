<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\File;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ApplyFileConditions
{
    /** @param Builder<File> $query
     * @param  list<array<string, mixed>>  $conditions
     */
    public function handle(Builder $query, int $userId, array $conditions, string $mode): void
    {
        if ($conditions === []) {
            return;
        }

        $query->where(function (Builder $group) use ($userId, $conditions, $mode): void {
            foreach ($conditions as $condition) {
                $group->where(function (Builder $clause) use ($userId, $condition): void {
                    if (array_key_exists('conditions', $condition)) {
                        $this->handle($clause, $userId, $condition['conditions'], $condition['mode']);
                    } else {
                        $this->apply($clause, $userId, $condition);
                    }
                }, boolean: $mode === 'any' ? 'or' : 'and');
            }
        });
    }

    private function apply(Builder $query, int $userId, array $condition): void
    {
        ['field' => $field, 'operator' => $operator, 'value' => $value] = $condition;

        if ($field === 'tag' || $field === 'tagged') {
            $match = fn (Builder $tags) => $tags->where('tags.user_id', $userId)
                ->when($field === 'tag', fn (Builder $tags) => $tags->where('tags.id', $value));
            if ($operator === 'not_equals' || ($field === 'tagged' && $value === false)) {
                $query->whereDoesntHave('tags', $match);
            } else {
                $query->whereHas('tags', $match);
            }

            return;
        }

        if (in_array($field, ['created_at', 'updated_at'], true)) {
            if ($operator === 'last_days') {
                $query->where('files.'.$field, '>=', now()->subDays((int) $value));
            } else {
                $query->whereDate('files.'.$field, $operator === 'after' ? '>=' : '<=', $value);
            }

            return;
        }

        if (in_array($field, ['name', 'description', 'extension', 'mime_type'], true)) {
            $column = $field === 'extension' ? 'files.name' : 'files.'.$field;
            $needle = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $value);
            $pattern = match (true) {
                $field === 'extension' => '%.'.$needle,
                in_array($operator, ['contains', 'not_contains'], true) => '%'.$needle.'%',
                default => $needle,
            };
            $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $negated = in_array($operator, ['not_equals', 'not_contains'], true);
            $query->whereRaw("COALESCE($column, '') ".($negated ? 'not ' : '')."$like ? ESCAPE '!'", [$pattern]);

            return;
        }

        $column = match ($field) {
            'size' => 'files.size',
            'file_type' => 'files.file_type',
            'status' => 'files.status',
            'telegram_connection_id' => 'files.telegram_connection_id',
        };
        $comparison = match ($operator) {
            'gte' => '>=',
            'lte' => '<=',
            'not_equals' => '!=',
            default => '=',
        };
        $query->where($column, $comparison, $value);
        if ($field === 'telegram_connection_id' && $operator === 'not_equals') {
            $query->orWhereNull($column);
        }
    }
}
