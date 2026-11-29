<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Data\ManageUserData;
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

            if ($user->isSuperAdmin() && ! $data->isSuperAdmin && $user->telegramAccounts()->where('method', 'personal')->count() > 1) {
                throw ValidationException::withMessages(['role' => 'Remove extra personal Telegram accounts before changing this user to a regular user.']);
            }

            $user->fill(['name' => $data->name, 'email' => $data->email, 'is_super_admin' => $data->isSuperAdmin]);
            if ($data->updateConnectionLimit) {
                $user->connection_limit = $data->connectionLimit;
            }
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $user->save();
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
