<?php

namespace App\Domains\Telegram\Http\Controllers;

use App\Domains\Telegram\Actions\ManageTelegramProxies;
use App\Domains\Telegram\Actions\ProbeTelegramProxy;
use App\Domains\Telegram\Http\Requests\ManageTelegramProxyRequest;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Services\TelegramProxyProbeHistory;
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
                'fallback_proxy_id' => $proxy->fallback_proxy_id,
                'fallback_for_count' => TelegramProxy::query()->where('fallback_proxy_id', $proxy->id)->count(),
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

    public function probe(Request $request, ProbeTelegramProxy $action, TelegramProxyProbeHistory $history): JsonResponse
    {
        $data = $request->validate(['telegram_proxy_id' => ['present', 'nullable', 'integer', 'exists:telegram_proxies,id'], 'include_packets' => ['sometimes', 'boolean']]);
        $proxy = isset($data['telegram_proxy_id']) ? TelegramProxy::query()->findOrFail((int) $data['telegram_proxy_id']) : null;

        $extended = (bool) ($data['include_packets'] ?? false);
        $observed = now();
        $started = hrtime(true);
        $result = $action->handle($proxy, $extended);
        if ($extended) {
            $result['history_id'] = $history->record($proxy?->id, false, $proxy?->type ?? 'direct',
                $request->routeIs('api.*') ? 'api' : 'panel', $observed,
                (int) round((hrtime(true) - $started) / 1e6), $result);
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function probeHistory(Request $request, TelegramProxyProbeHistory $history): JsonResponse
    {
        $data = $request->validate([
            'telegram_proxy_id' => ['nullable', 'integer', 'exists:telegram_proxies,id', 'prohibits:worker'],
            'worker' => ['sometimes', 'boolean'],
            'before' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json($history->recent(isset($data['telegram_proxy_id']) ? (int) $data['telegram_proxy_id'] : null,
            (bool) ($data['worker'] ?? false), isset($data['before']) ? (int) $data['before'] : null))->header('Cache-Control', 'no-store');
    }

    public function setDefault(Request $request, ManageTelegramProxies $action): RedirectResponse
    {
        $data = $request->validate(['telegram_proxy_id' => ['present', 'nullable', 'integer', 'exists:telegram_proxies,id']]);
        $action->setDefault(isset($data['telegram_proxy_id']) ? (int) $data['telegram_proxy_id'] : null);

        return back();
    }
}
