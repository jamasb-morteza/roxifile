<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\ManageTelegramProxies;
use App\Domains\Telegram\Actions\ProbeTelegramProxy;
use App\Domains\Telegram\Http\Requests\ManageTelegramProxyRequest;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TelegramProxyController
{
    public function index(): Response
    {
        $settings = TelegramWorkerSettings::query()->find(1);

        return Inertia::render('settings/Proxies', [
            'default_proxy_id' => $settings?->telegram_proxy_id,
            'legacy_default_configured' => $settings?->telegram_proxy_id === null && $settings?->proxyConfig() !== null,
            'proxies' => TelegramProxy::query()->orderBy('name')->get()->map(fn (TelegramProxy $proxy): array => [
                'id' => $proxy->id, 'name' => $proxy->name, 'type' => $proxy->type,
                'host' => $proxy->host, 'port' => $proxy->port,
                'credentials_configured' => filled($proxy->username) || filled($proxy->password),
                'connections_count' => TelegramConnection::withTrashed()->where('telegram_proxy_id', $proxy->id)->count(),
            ]),
        ]);
    }

    public function store(ManageTelegramProxyRequest $request, ManageTelegramProxies $action): RedirectResponse
    {
        $action->save(null, $request->toDto());

        return back();
    }

    public function update(ManageTelegramProxyRequest $request, TelegramProxy $proxy, ManageTelegramProxies $action): RedirectResponse
    {
        $action->save($proxy, $request->toDto());

        return back();
    }

    public function destroy(TelegramProxy $proxy, ManageTelegramProxies $action): RedirectResponse
    {
        $action->delete($proxy);

        return back();
    }

    public function probe(Request $request, ProbeTelegramProxy $action): JsonResponse
    {
        $data = $request->validate(['telegram_proxy_id' => ['present', 'nullable', 'integer', 'exists:telegram_proxies,id']]);
        $proxy = isset($data['telegram_proxy_id']) ? TelegramProxy::query()->findOrFail((int) $data['telegram_proxy_id']) : null;

        return response()->json($action->handle($proxy))->header('Cache-Control', 'no-store');
    }

    public function setDefault(Request $request, ManageTelegramProxies $action): RedirectResponse
    {
        $data = $request->validate(['telegram_proxy_id' => ['present', 'nullable', 'integer', 'exists:telegram_proxies,id']]);
        $action->setDefault(isset($data['telegram_proxy_id']) ? (int) $data['telegram_proxy_id'] : null);

        return back();
    }
}
