<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\StoragePlacementData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageStoragePlacement
{
    public function __construct(private readonly StorageAccounting $accounting) {}

    public function snapshot(User $user): array
    {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($user, $nested): array {
            if (! $nested && DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $settings = DB::table('storage_placement_settings')->where('user_id', $user->id)->first();
            $totals = $this->accounting->totals($user);
            $connections = $this->accounting->placementConnections($user);
            $folders = Directory::query()->where('user_id', $user->id)->where('purging', false)
                ->orderBy('path')->orderBy('id')->limit(501)->get(['id', 'path']);
            $rules = $settings === null ? [] : json_decode($settings->rules, true, flags: JSON_THROW_ON_ERROR);

            // Do not truncate silently and accidentally route around an omitted destination.
            return [
                'revision' => (int) ($settings->revision ?? 0),
                'rules' => $rules,
                'connections' => array_slice($connections, 0, 200),
                'connections_truncated' => count($connections) > 200,
                'folders' => $folders->take(500)->values()->all(),
                'folders_truncated' => $folders->count() > 500,
                'remaining_bytes' => max(0, $totals['limit_bytes'] - $totals['used_bytes']),
                'max_upload_bytes' => (int) config('telegram.storage.max_upload_kib', 204800) * 1024,
            ];
        });
    }

    public function save(User $user, StoragePlacementData $data): void
    {
        DB::transaction(function () use ($user, $data): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($owner->deletion_requested_at !== null, 409);
            $old = DB::table('storage_placement_settings')->where('user_id', $user->id)->first();
            abort_unless((int) ($old->revision ?? 0) === $data->revision, 409, 'Placement rules changed. Refresh and retry.');
            $ids = collect($data->rules)->flatMap(fn ($rule) => $rule['destinations'])->unique()->sort()->values();
            $connections = TelegramConnection::query()->where('user_id', $user->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $folderIds = collect($data->rules)->pluck('directory_id')->filter(fn ($id) => $id !== null)->unique();
            $folders = Directory::query()->where('user_id', $user->id)->where('purging', false)->whereIn('id', $folderIds)->pluck('id')->all();
            $rules = [];
            foreach ($data->rules as $index => $rule) {
                if ($rule['directory_id'] !== null && ! in_array((int) $rule['directory_id'], $folders, true)) {
                    throw ValidationException::withMessages(["rules.$index.directory_id" => 'The folder is unavailable.']);
                }
                $destinations = array_map('intval', $rule['destinations']);
                if (count(array_unique($destinations)) !== count($destinations)) {
                    throw ValidationException::withMessages(["rules.$index.destinations" => 'Choose distinct destinations.']);
                }
                foreach ($destinations as $id) {
                    if ($connections->get($id)?->encryption_mode !== $rule['encryption_mode']) {
                        throw ValidationException::withMessages(["rules.$index.destinations" => 'Choose owned destinations with the same encryption mode.']);
                    }
                }
                if ($rule['min_bytes'] !== null && $rule['max_bytes'] !== null && $rule['min_bytes'] > $rule['max_bytes']) {
                    throw ValidationException::withMessages(["rules.$index.max_bytes" => 'Maximum size must be at least minimum size.']);
                }
                $rules[] = [
                    'name' => $rule['name'], 'encryption_mode' => $rule['encryption_mode'],
                    'file_type' => $rule['file_type'],
                    'directory_id' => $rule['directory_id'] === null ? null : (int) $rule['directory_id'],
                    'min_bytes' => $rule['min_bytes'] === null ? null : (int) $rule['min_bytes'],
                    'max_bytes' => $rule['max_bytes'] === null ? null : (int) $rule['max_bytes'],
                    'destinations' => $destinations,
                ];
            }
            DB::table('storage_placement_settings')->updateOrInsert(['user_id' => $user->id], [
                'revision' => $data->revision + 1, 'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
                'created_at' => $old->created_at ?? now(), 'updated_at' => now(),
            ]);
        });
    }
}
