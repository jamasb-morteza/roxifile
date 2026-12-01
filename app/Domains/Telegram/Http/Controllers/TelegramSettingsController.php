<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\AuthenticateRoxiTelegramAccount;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TelegramSettingsController
{
    public function __invoke(Request $request, AuthenticateRoxiTelegramAccount $roxiLogin): Response
    {
        $proxy = $request->user()->isSuperAdmin()
            ? TelegramWorkerSettings::query()->find(1)
            : null;

        $proxyConfig = $proxy?->proxyConfig();

        return Inertia::render('settings/Telegram', [
            'proxy_options' => $request->user()->isSuperAdmin() ? TelegramProxy::query()->orderBy('name')->get(['id', 'name', 'type']) : [],
            'connection_limit' => $request->user()->effectiveConnectionLimit(),
            'personal_account_limit' => $request->user()->effectivePersonalTelegramAccountLimit(),
            'personal_account_count' => $request->user()->personalTelegramAccounts()->count(),
            'connections' => TelegramConnection::query()
                ->where('user_id', $request->user()->id)
                ->orderBy('name')
                ->get(['id', 'name', 'metadata'])
                ->map(fn (TelegramConnection $connection): array => [
                    'id' => $connection->id,
                    'name' => $connection->name,
                    'sync_caption_tags' => $connection->syncsCaptionTags(),
                ]),
            'personal_accounts' => TelegramConnection::query()
                ->where('user_id', $request->user()->id)
                ->where('method', TelegramMethod::Personal)
                ->orderBy('name')
                ->get()
                ->map(fn (TelegramConnection $connection): array => [
                    'id' => $connection->id,
                    'name' => $connection->name,
                    'description' => $connection->description,
                    'status' => $connection->status->value,
                    'step' => $connection->metadata['personal_login_step'] ?? null,
                ]),
            'roxi_username' => $request->user()->isSuperAdmin()
                ? ltrim(trim((string) config('telegram.roxi.username')), '@')
                : null,
            'roxi_signed_in' => $request->user()->isSuperAdmin() && TelegramAccount::query()->where('method', TelegramMethod::Roxi)->where('is_system', true)->where('status', TelegramAccountStatus::Connected)->exists(),
            'roxi_login_step' => $request->user()->isSuperAdmin()
                ? $roxiLogin->step($request->session())->value
                : null,
            'roxi_login_open' => $request->user()->isSuperAdmin()
                && (bool) $request->session()->pull('roxi_login_open', false),
            'proxy_settings' => [
                'type' => $proxyConfig['type'] ?? null,
                'host' => $proxyConfig['host'] ?? null,
                'port' => $proxyConfig['port'] ?? null,
                'username_configured' => filled($proxyConfig['username'] ?? null),
                'password_configured' => filled($proxyConfig['password'] ?? null),
            ],
        ]);
    }
}
