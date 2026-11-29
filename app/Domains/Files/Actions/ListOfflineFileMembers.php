<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;

class ListOfflineFileMembers
{
    /** @return list<array{id: int, size: int}> */
    public function handle(int $userId, string $kind, int $id): array
    {
        $query = File::query()->where('user_id', $userId)->where('status', 'uploaded');

        if ($kind === 'file') {
            $query->whereKey($id);
            abort_unless($query->exists(), 404);
        } else {
            $directories = Directory::query()->where('user_id', $userId)->get(['id', 'parent_id']);
            abort_unless($directories->contains('id', $id), 404);
            $children = $directories->groupBy('parent_id');
            $ids = [$id];
            $seen = [$id => true];
            for ($i = 0; $i < count($ids); $i++) {
                foreach ($children->get($ids[$i], collect()) as $child) {
                    if (! isset($seen[$child->id])) {
                        $ids[] = $child->id;
                        $seen[$child->id] = true;
                    }
                }
            }
            $query->whereIntegerInRaw('directory_id', $ids);
        }

        $files = $query->orderBy('id')->limit(10001)->get(['id', 'size']);
        abort_if($files->count() > 10000, 422, 'This offline selection exceeds 10,000 files. Pin smaller folders.');

        return $files->map(fn (File $file): array => ['id' => (int) $file->id, 'size' => (int) $file->size])->all();
    }
}
