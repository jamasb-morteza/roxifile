<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\AuthenticateRoxiTelegramAccount;
use App\Domains\Telegram\Actions\ManageTelegramConnection;
use App\Domains\Telegram\Actions\VerifyTelegramConnection;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Http\Requests\AdminUpdateTelegramConnectionRequest;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminTelegramConnectionController
{
    public function index(Request $request, AuthenticateRoxiTelegramAccount $roxiLogin): Response
    {
        $filter = $request->validate(['user' => ['nullable', 'integer', 'min:1']]);

        $roxi = TelegramAccount::query()->where('method', TelegramMethod::Roxi)->where('is_system', true)->first();

        return Inertia::render('settings/Connections', [
            'roxi_username' => ltrim(trim((string) config('telegram.roxi.username')), '@'),
            'roxi_login_step' => $roxiLogin->step($request->session())->value,
            'roxi_login_open' => (bool) $request->session()->pull('roxi_login_open', false),
            'roxi_signed_in' => $roxi?->status === TelegramAccountStatus::Connected,
            'roxi_sharing_enabled' => $roxi?->allowsSharedConnections() ?? true,

            'proxies' => TelegramProxy::query()->orderBy('name')->get(['id', 'name', 'type']),
            'default_proxy_id' => TelegramWorkerSettings::query()->find(1)?->telegram_proxy_id,
            'default_proxy_is_direct' => TelegramWorkerSettings::query()->find(1)?->proxyConfig() === null,
            'connections' => TelegramConnection::query()->with(['user:id,name,email,deletion_requested_at', 'proxy:id,name'])
                ->withCount(['files' => fn ($query) => $query->withTrashed()])
                ->when(isset($filter['user']), fn ($query) => $query->where('user_id', $filter['user']))
                ->orderBy('id')->paginate(20)->withQueryString()
                ->through(fn (TelegramConnection $connection): array => [
                    'id' => $connection->id,
                    'name' => $connection->name,
                    'telegram_proxy_id' => $connection->telegram_proxy_id,
                    'proxy_bypass' => $connection->proxy_bypass,
                    'proxy_name' => $connection->proxy?->name,
                    'can_select_proxy' => in_array($connection->method, [TelegramMethod::Bot, TelegramMethod::Personal], true),
                    'method' => $connection->method->value,
                    'status' => $connection->status->value,
                    'owner' => ['id' => $connection->user_id, 'name' => $connection->user->name, 'email' => $connection->user->email],
                    'owner_deleting' => $connection->user->deletion_requested_at !== null,
                    'files_count' => $connection->files_count,
                    'personal_login_step' => $connection->metadata['personal_login_step'] ?? null,
                    'can_verify' => $connection->method !== TelegramMethod::Personal && $connection->status !== TelegramConnectionStatus::Disabled && $connection->chat_id !== null,
                ]),
            'user_filter' => isset($filter['user']) ? (int) $filter['user'] : null,
        ]);
    }

    public function update(AdminUpdateTelegramConnectionRequest $request, TelegramConnection $connection, ManageTelegramConnection $action): JsonResponse
    {
        abort_if($connection->user->deletion_requested_at !== null, 409, 'Account deletion is in progress.');
        $data = $request->toDto();
        if ($data->enabled !== null && $connection->method === TelegramMethod::Personal) {
            abort_unless(($connection->metadata['personal_login_step'] ?? null) === 'connected', 409, 'Only an authenticated personal connection can be enabled or disabled.');
        }

        $connection = $action->update($connection, $data);

        return response()->json(['status' => $connection->status->value]);
    }

    public function verify(TelegramConnection $connection, VerifyTelegramConnection $action): JsonResponse
    {
        abort_if($connection->user->deletion_requested_at !== null, 409, 'Account deletion is in progress.');
        abort_if($connection->method === TelegramMethod::Personal || $connection->chat_id === null, 422, 'This connection must be verified by its owner.');
        $action->queue($connection);

        return response()->json(['queued' => true], 202);
    }

    public function destroy(TelegramConnection $connection, ManageTelegramConnection $action): JsonResponse
    {
        abort_if($connection->user->deletion_requested_at !== null, 409, 'Account deletion is in progress.');
        $deleted = $action->delete($connection);

        return response()->json(['deleted' => $deleted], $deleted ? 200 : 202);
    }
}
