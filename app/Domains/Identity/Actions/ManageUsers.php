<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Data\ManageUserData;
use App\Domains\Identity\Data\PersonalTelegramQuotaData;
use App\Domains\Identity\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ManageUsers
{
    public function create(User $actor, ManageUserData $data): User
    {
        return DB::transaction(function () use ($actor, $data): User {
            $admin = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->assertAdmin($admin);

            $user = new User([
                'name' => $data->name,
                'email' => $data->email,
                'password' => $data->password,
                'is_super_admin' => $data->isSuperAdmin,
            ]);
            $user->connection_limit = $data->connectionLimit;
            $user->personal_telegram_account_limit = $data->personalTelegramAccountLimit;
            $user->save();

            return $user;
        });
    }

    public function update(User $actor, User $target, ManageUserData $data): void
    {
        DB::transaction(function () use ($actor, $target, $data): void {
            [$admin, $user] = $this->lockUsers($actor, $target);
            $this->assertAdmin($admin);
            abort_if($user->deletion_requested_at !== null, 409, 'Account deletion is in progress.');

            if ($admin->id === $user->id && ! $data->isSuperAdmin) {
                throw ValidationException::withMessages(['role' => 'You cannot remove your own administrator role.']);
            }

            if ($user->isSuperAdmin() && ! $data->isSuperAdmin) {
                $limit = ($data->updatePersonalTelegramAccountLimit ? $data->personalTelegramAccountLimit : $user->personal_telegram_account_limit)
                    ?? User::defaultPersonalTelegramAccountLimit();
                if ($user->personalTelegramAccounts()->count() > $limit) {
                    throw ValidationException::withMessages(['role' => 'Increase the personal Telegram account limit or remove extra accounts before changing this user to a regular user.']);
                }
            }

            $user->fill(['name' => $data->name, 'email' => $data->email, 'is_super_admin' => $data->isSuperAdmin]);
            if ($data->updateConnectionLimit) {
                $user->connection_limit = $data->connectionLimit;
            }
            if ($data->updatePersonalTelegramAccountLimit) {
                $user->personal_telegram_account_limit = $data->personalTelegramAccountLimit;
            }
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $user->save();
        });
    }

    public function updateDefaultPersonalTelegramAccountLimit(User $actor, PersonalTelegramQuotaData $data): void
    {
        DB::transaction(function () use ($actor, $data): void {
            $admin = User::query()->lockForUpdate()->findOrFail($actor->id);
            $this->assertAdmin($admin);
            DB::table('telegram_quota_settings')->where('id', 1)->update(['default_personal_account_limit' => $data->limit]);
        });
    }

    public function verifyEmail(User $actor, User $target): void
    {
        DB::transaction(function () use ($actor, $target): void {
            [$admin, $user] = $this->lockUsers($actor, $target);
            $this->assertAdmin($admin);
            abort_if($user->deletion_requested_at !== null, 409);

            if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
                event(new Verified($user));
                Log::info('Email manually verified by administrator.', ['actor_id' => $admin->id, 'user_id' => $user->id]);
            }
        });
    }

    public function delete(User $actor, User $target, DeleteUserProfile $deletion): void
    {
        DB::transaction(function () use ($actor, $target, $deletion): void {
            [$admin, $user] = $this->lockUsers($actor, $target);
            $this->assertAdmin($admin);

            if ($user->isSuperAdmin()) {
                throw ValidationException::withMessages(['user' => 'Administrator accounts cannot be deleted here. Demote the other administrator first.']);
            }

            $deletion->requestDeletion($user);
        });
    }

    /** @return array{User, User} */
    private function lockUsers(User $actor, User $target): array
    {
        $users = User::query()->orderBy('id')->lockForUpdate()->findOrFail(array_values(array_unique([$actor->id, $target->id])))->keyBy('id');

        return [$users[$actor->id], $users[$target->id]];
    }

    private function assertAdmin(User $user): void
    {
        abort_unless($user->isSuperAdmin() && $user->deletion_requested_at === null, 403);
    }
}
