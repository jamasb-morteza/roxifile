<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\FileRequestData;
use App\Domains\Files\Models\Directory;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ManageFileRequests
{
    public function owned(User $owner, int $id, bool $lock = false): object
    {
        $row = DB::table('file_requests')->where('user_id', $owner->id)->where('id', $id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_if($row === null, 404);

        return $row;
    }

    public function destination(object $row): array
    {
        $owner = User::query()->whereKey($row->user_id)->whereNull('deletion_requested_at')->whereNotNull('email_verified_at')->firstOrFail();
        $directory = Directory::query()->where('user_id', $owner->id)->where('purging', false)->findOrFail($row->directory_id);
        $connection = TelegramConnection::query()->where('user_id', $owner->id)->where('status', 'connected')
            ->where('encryption_mode', 'none')->findOrFail($row->telegram_connection_id);

        return [$owner, $directory, $connection];
    }

    public function save(User $owner, FileRequestData $data, ?int $id = null): array
    {
        return DB::transaction(function () use ($owner, $data, $id): array {
            $owner = User::query()->whereKey($owner->id)->whereNull('deletion_requested_at')->whereNotNull('email_verified_at')->lockForUpdate()->firstOrFail();
            $values = $data->attributes;
            $existing = $id === null ? null : $this->owned($owner, $id, true);
            abort_if($existing?->revoked_at !== null, 409);
            $destination = $existing ?? (object) ['user_id' => $owner->id, 'directory_id' => $values['directory_id'], 'telegram_connection_id' => $values['connection_id']];
            [, , $connection] = $this->destination($destination);
            if ($connection->method === TelegramMethod::Bot && $values['max_file_mib'] > 20) {
                throw ValidationException::withMessages(['max_file_mib' => __('Bot uploads are limited to 20 MiB.')]);
            }
            $attributes = [
                'name' => $values['name'], 'description' => $values['description'] ?? null,
                'expires_at' => Carbon::parse($values['expires_at'])->utc(),
                'max_files' => $values['max_files'], 'max_file_bytes' => $values['max_file_mib'] * 1024 ** 2,
                'max_total_bytes' => $values['max_total_mib'] * 1024 ** 2, 'updated_at' => now(),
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
                if (DB::table('file_requests')->where('user_id', $owner->id)->whereNull('revoked_at')->count() >= 100) {
                    throw ValidationException::withMessages(['name' => __('Revoke an existing file request before creating another.')]);
                }
                $token = bin2hex(random_bytes(32));
                $id = DB::table('file_requests')->insertGetId([
                    ...$attributes, 'user_id' => $owner->id, 'directory_id' => $destination->directory_id,
                    'telegram_connection_id' => $destination->telegram_connection_id,
                    'token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token), 'created_at' => now(),
                ]);
            } else {
                DB::table('file_requests')->where('id', $id)->update($attributes);
            }

            return $this->serialize($this->owned($owner, $id));
        });
    }

    public function revoke(User $owner, int $id): void
    {
        DB::transaction(function () use ($owner, $id): void {
            User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $row = $this->owned($owner, $id, true);
            if ($row->revoked_at === null) {
                DB::table('file_requests')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function serialize(object $row): array
    {
        return [
            'id' => (int) $row->id, 'name' => $row->name, 'description' => $row->description,
            'directory_id' => $row->directory_id, 'connection_id' => $row->telegram_connection_id,
            'expires_at' => Carbon::parse($row->expires_at)->toIso8601String(), 'revoked_at' => $row->revoked_at,
            'max_files' => (int) $row->max_files, 'max_file_mib' => (int) ($row->max_file_bytes / 1024 ** 2),
            'max_total_mib' => (int) ($row->max_total_bytes / 1024 ** 2),
            'submission_count' => (int) $row->submission_count, 'submitted_bytes' => (int) $row->submitted_bytes,
            'password_protected' => $row->password_hash !== null,
            'url' => $row->revoked_at === null ? route('public-file-requests.show', Crypt::decryptString($row->encrypted_token)) : null,
        ];
    }

    public function listing(User $owner): array
    {
        return [
            'requests' => DB::table('file_requests')->where('user_id', $owner->id)->orderByDesc('id')->paginate(30)->through($this->serialize(...)),
            'directories' => Directory::query()->where('user_id', $owner->id)->where('purging', false)->orderBy('path')->get(['id', 'path']),
            'connections' => TelegramConnection::query()->where('user_id', $owner->id)->where('status', 'connected')->where('encryption_mode', 'none')->orderBy('name')->get(['id', 'name', 'method']),
            'max_file_mib' => max(1, (int) floor(config('telegram.storage.max_upload_kib', 204800) / 1024)),
        ];
    }

    public function submissions(User $owner, int $id): array
    {
        $this->owned($owner, $id);

        return ['submissions' => DB::table('file_request_submissions as s')
            ->leftJoin('file_operations as o', fn ($join) => $join->on('o.id', '=', 's.file_operation_id')->where('o.user_id', $owner->id))
            ->leftJoin('files as f', fn ($join) => $join->on('f.id', '=', 's.file_id')->where('f.user_id', $owner->id))
            ->where('s.file_request_id', $id)->orderByDesc('s.id')->paginate(30, [
                's.id', 's.filename', 's.sender_name', 's.size', 's.created_at', 'o.status', 'o.progress',
                'f.id as file_id', 'f.deleted_at', 'f.directory_id',
            ])];
    }
}
