<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\FileShareData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ManageFileShares
{
    public function eligibleFiles(int $owner): Builder
    {
        return File::query()->where('files.user_id', $owner)->where('status', 'uploaded')
            ->whereNull('encryption_header')->whereHas('connection', fn ($q) => $q->where('user_id', $owner)->where('encryption_mode', 'none')->where('status', 'connected'))
            ->where(fn ($q) => $q->whereNull('directory_id')->orWhereHas('directory', fn ($dir) => $dir->where('user_id', $owner)->where('purging', false)));
    }

    public function save(User $user, FileShareData $data, ?int $id = null): array
    {
        return DB::transaction(function () use ($user, $data, $id): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $values = $data->attributes;
            $existing = $id === null ? null : $this->owned($user, $id, true);
            abort_if($existing !== null && $existing->revoked_at !== null, 409);
            $recipient = null;
            if ($values['audience'] === 'recipient') {
                $recipient = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($values['recipient_email'])])->whereNotNull('email_verified_at')->whereKeyNot($user->id)->first();
                if ($recipient === null) {
                    throw ValidationException::withMessages(['recipient_email' => __('Select a verified RoxiFile account other than your own.')]);
                }
            }
            $attributes = [
                'name' => $values['name'], 'recipient_id' => $recipient?->id, 'permission' => $values['permission'],
                'expires_at' => empty($values['expires_at']) ? null : Carbon::parse($values['expires_at'])->utc(),
                'download_limit' => $values['download_limit'] ?? null,
                'updated_at' => now(),
            ];
            if (! empty($values['password'])) {
                if (strlen($values['password']) > 72) {
                    throw ValidationException::withMessages(['password' => __('The password must be at most 72 bytes.')]);
                }
                $attributes['password_hash'] = Hash::make($values['password']);
            } elseif ($values['clear_password'] ?? false) {
                $attributes['password_hash'] = null;
            }

            if ($existing === null) {
                if (DB::table('file_shares')->where('user_id', $user->id)->whereNull('revoked_at')->count() >= 200) {
                    throw ValidationException::withMessages(['name' => __('Revoke an existing share before creating another.')]);
                }
                $kind = $values['kind'];
                $directoryId = null;
                $ids = [];
                if ($kind === 'folder') {
                    $directoryId = Directory::query()->where('user_id', $user->id)->where('purging', false)->findOrFail($values['directory_id'])->id;
                } else {
                    $ids = array_map(intval(...), $values['file_ids']);
                    if ($ids === []) {
                        throw ValidationException::withMessages(['file_ids' => __('Select at least one file.')]);
                    }
                    if ($this->eligibleFiles($user->id)->whereIn('files.id', $ids)->count() !== count($ids)) {
                        throw ValidationException::withMessages(['file_ids' => __('Some files are unavailable or encrypted and cannot be shared.')]);
                    }
                }
                $token = bin2hex(random_bytes(32));
                $id = DB::table('file_shares')->insertGetId([
                    ...$attributes, 'user_id' => $user->id, 'kind' => $kind, 'directory_id' => $directoryId,
                    'token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token), 'created_at' => now(),
                ]);
                if ($ids !== []) {
                    DB::table('file_share_items')->insert(array_map(fn (int $fileId) => ['file_share_id' => $id, 'file_id' => $fileId], $ids));
                }
            } else {
                DB::table('file_shares')->where('id', $id)->update($attributes);
            }
            $this->audit($id, $user->id, $existing === null ? 'created' : 'updated');

            return $this->serialize($this->owned($user, $id));
        });
    }

    public function owned(User $user, int $id, bool $lock = false): object
    {
        $row = DB::table('file_shares')->where('user_id', $user->id)->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_if($row === null, 404);

        return $row;
    }

    public function revoke(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            $share = $this->owned($user, $id, true);
            if ($share->revoked_at === null) {
                DB::table('file_shares')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
                $this->audit($id, $user->id, 'revoked');
            }
        });
    }

    public function audit(int $id, ?int $actor, string $event, ?int $file = null): void
    {
        DB::table('file_share_events')->insert(['file_share_id' => $id, 'actor_id' => $actor, 'file_id' => $file, 'event' => $event, 'created_at' => now()]);
    }

    public function dashboard(User $user): array
    {
        $owned = DB::table('file_shares')->where('user_id', $user->id)->orderByDesc('id')->paginate(30, ['*'], 'owned_page');
        $received = DB::table('file_shares')->where('recipient_id', $user->id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('id')->paginate(30, ['*'], 'received_page');
        $recipients = User::query()->whereIn('id', $owned->getCollection()->pluck('recipient_id')->filter())->pluck('email', 'id');
        $owned->through(fn ($row) => $this->serialize($row, true, $recipients));
        $received->through(fn ($row) => $this->serialize($row, false));

        return ['owned' => $owned, 'received' => $received];
    }

    public function serialize(object $row, bool $owner = true, ?Collection $recipients = null): array
    {
        $result = [
            'id' => (int) $row->id, 'name' => $row->name, 'kind' => $row->kind, 'permission' => $row->permission,
            'url' => $row->revoked_at === null ? route('public-shares.show', ['token' => Crypt::decryptString($row->encrypted_token)]) : null,
            'expires_at' => $row->expires_at === null ? null : Carbon::parse($row->expires_at)->toIso8601String(),
            'revoked_at' => $row->revoked_at, 'download_limit' => $row->download_limit === null ? null : (int) $row->download_limit,
            'download_count' => (int) $row->download_count, 'password_protected' => $row->password_hash !== null,
            'audience' => $row->recipient_id === null ? 'link' : 'recipient',
        ];
        if ($owner) {
            $result['recipient_email'] = $row->recipient_id === null ? null : ($recipients !== null ? $recipients->get($row->recipient_id) : User::query()->whereKey($row->recipient_id)->value('email'));
        }

        return $result;
    }

    public function activity(User $user, int $id): array
    {
        $this->owned($user, $id);

        return DB::table('file_share_events')->where('file_share_id', $id)->orderByDesc('id')->limit(100)->get(['id', 'event', 'file_id', 'actor_id', 'created_at'])->all();
    }
}
