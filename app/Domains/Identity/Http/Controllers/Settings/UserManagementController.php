<?php

namespace App\Domains\Identity\Http\Controllers\Settings;

use App\Domains\Identity\Actions\DeleteUserProfile;
use App\Domains\Identity\Actions\ManageUsers;
use App\Domains\Identity\Http\Requests\Settings\ManageUserRequest;
use App\Domains\Identity\Http\Requests\Settings\UpdatePersonalTelegramQuotaRequest;
use App\Domains\Identity\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UserManagementController
{
    public function index(): Response
    {
        $defaultPersonalLimit = User::defaultPersonalTelegramAccountLimit();

        return Inertia::render('settings/Users', [
            'default_personal_account_limit' => $defaultPersonalLimit,
            'default_connection_limit' => User::defaultConnectionLimit(),
            'users' => User::query()->withCount(['telegramConnections', 'personalTelegramAccounts'])->orderBy('id')->paginate(20)
                ->through(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified' => $user->hasVerifiedEmail(),
                    'role' => $user->isSuperAdmin() ? 'super_admin' : 'user',
                    'deleting' => $user->deletion_requested_at !== null,
                    'connections_count' => $user->telegram_connections_count,
                    'connection_limit' => $user->connection_limit,
                    'effective_connection_limit' => $user->effectiveConnectionLimit(),
                    'personal_accounts_count' => $user->personal_telegram_accounts_count,
                    'personal_telegram_account_limit' => $user->personal_telegram_account_limit,
                    'effective_personal_account_limit' => $user->effectivePersonalTelegramAccountLimit($defaultPersonalLimit),
                ]),
        ]);
    }

    public function updatePersonalQuota(UpdatePersonalTelegramQuotaRequest $request, ManageUsers $action): RedirectResponse
    {
        $action->updateDefaultPersonalTelegramAccountLimit($request->user(), $request->toDto());

        return back();
    }

    public function store(ManageUserRequest $request, ManageUsers $action): RedirectResponse
    {
        $action->create($request->user(), $request->toDto());

        return to_route('settings.users.index');
    }

    public function update(ManageUserRequest $request, User $user, ManageUsers $action): RedirectResponse
    {
        $action->update($request->user(), $user, $request->toDto());

        return back();
    }

    public function verifyEmail(Request $request, User $user, ManageUsers $action): RedirectResponse
    {
        $action->verifyEmail($request->user(), $user);

        return back();
    }

    public function destroy(Request $request, User $user, ManageUsers $action, DeleteUserProfile $deletion): RedirectResponse
    {
        $action->delete($request->user(), $user, $deletion);

        return back();
    }
}
