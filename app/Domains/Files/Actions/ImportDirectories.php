<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\ImportDirectoriesData;
use App\Domains\Files\Models\Directory;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportDirectories
{
    /** @return list<array{path:string,id:int}> */
    public function handle(User $user, ImportDirectoriesData $data): array
    {
        $paths = [];
        foreach ($data->paths as $path) {
            $segments = explode('/', $path);
            if (count($segments) > 16) {
                $this->invalid();
            }
            $prefix = '';
            foreach ($segments as $segment) {
                if ($segment === '' || trim($segment) !== $segment || in_array($segment, ['.', '..'], true)
                    || mb_strlen($segment) > 128 || str_contains($segment, '\\') || preg_match('/[\x00-\x1f\x7f]/', $segment)) {
                    $this->invalid();
                }
                $prefix = $prefix === '' ? $segment : $prefix.'/'.$segment;
                $paths[$prefix] = $prefix;
                if (count($paths) > 500) {
                    $this->invalid();
                }
            }
        }
        // Every parent precedes its children; the stable order also limits lock contention.
        uasort($paths, static fn (string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/') ?: strcmp($a, $b));

        return DB::transaction(function () use ($user, $data, $paths): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $parent = $data->parentId === null ? null : Directory::query()->where('user_id', $user->id)
                ->where('purging', false)->lockForUpdate()->findOrFail($data->parentId);
            $resolved = [];
            foreach ($paths as $path) {
                $separator = strrpos($path, '/');
                $relativeParent = $separator === false ? null : substr($path, 0, $separator);
                $name = $separator === false ? $path : substr($path, $separator + 1);
                $destination = $relativeParent === null ? $parent : $resolved[$relativeParent];
                $absolute = $destination === null ? $name : $destination->path.'/'.$name;
                if (mb_strlen($absolute) > 255) {
                    $this->invalid();
                }
                $directory = Directory::query()->where('user_id', $user->id)->where('parent_id', $destination?->id)
                    ->where('name', $name)->lockForUpdate()->first();
                if ($directory?->purging) {
                    $this->invalid();
                }
                $resolved[$path] = $directory ?? Directory::create([
                    'user_id' => $user->id, 'parent_id' => $destination?->id, 'name' => $name, 'path' => $absolute,
                ]);
            }

            return array_map(static fn (string $path): array => ['path' => $path, 'id' => $resolved[$path]->id], array_values($paths));
        });
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['paths' => __('Invalid or oversized folder structure.')]);
    }
}
