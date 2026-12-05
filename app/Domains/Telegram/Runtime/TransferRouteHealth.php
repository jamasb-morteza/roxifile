<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Services\TelegramProxyResolver;
use danog\MadelineProto\FileRedirect;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Stream\Proxy\HttpProxy;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bounded, worker-local route health. A failure is evidence about the selected
 * transport path, not proof that its proxy (rather than Telegram) is faulty.
 * Never changes the configured route, the session, or the DC policy.
 */
final class TransferRouteHealth
{
    private const LIMIT = 256;

    private array $routes = [];

    private array $accounts = [];

    private int $dcRedirects = 0;

    private int $dcConflicts = 0;

    private int $authorizationFaults = 0;

    private bool $loaded = false;

    private bool $dirty = false;

    private bool $persistenceAvailable = false;

    private bool $writeFailed = false;

    private int $fallbackSelections = 0;

    private array $botProbes = [];

    private array $personalObservations = [];

    private function restore(): void
    {
        if ($this->loaded) {
            return;
        }
        try {
            $raw = DB::table('telegram_route_health_state')->where('id', 1)->value('state');
            $saved = $raw === null ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $now = now()->timestamp;
            $this->routes = array_slice(array_filter($saved['routes'] ?? [], static fn (array $state): bool => $state['at'] >= $now - 600 || $state['until'] > $now), -self::LIMIT, null, true);
            $this->accounts = array_slice(array_filter($saved['accounts'] ?? [], static fn (array $state): bool => $state['until'] > $now), -self::LIMIT, null, true);
            $this->fallbackSelections = (int) ($saved['fallback_selections'] ?? 0);
            $this->persistenceAvailable = true;
        } catch (Throwable) {
            // A rolling migration or storage outage must not disrupt existing
            // transfers. Do not overwrite unread durable state.
        }
        $this->loaded = true;
    }

    public function persist(): void
    {
        $this->restore();
        if (! $this->dirty || ! $this->persistenceAvailable) {
            return;
        }
        try {
            DB::table('telegram_route_health_state')->upsert([[
                'id' => 1,
                'state' => json_encode(['routes' => $this->routes, 'accounts' => $this->accounts, 'fallback_selections' => $this->fallbackSelections], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]], ['id'], ['state', 'updated_at']);
            $this->dirty = false;
            $this->writeFailed = false;
        } catch (Throwable) {
            $this->writeFailed = true;
            // Retry on a subsequent heartbeat; retain local observations.
        }
    }

    private function accountKey(int $account): string
    {
        return hash_hmac('sha256', 'account:'.$account, (string) config('app.key'));
    }

    private function botScope(TelegramConnection $connection, ?array $proxy): array
    {
        if ($proxy !== null) {
            ksort($proxy);
        }

        return ['route' => hash_hmac('sha256', serialize(['bot', $proxy]), (string) config('app.key')),
            'transport' => 'bot', 'account' => (int) $connection->telegram_account_id];
    }

    /** Resolve at most one explicitly approved fallback. Never follow a chain
     * or select a direct connection when a configured proxy is unavailable.
     *
     * @return array{proxy:?array,scope:?array,fallback:bool}
     */
    public function botSelection(?TelegramConnection $connection): array
    {
        $profile = null;
        if ($connection?->proxy_bypass) {
            $proxy = null;
        } else {
            // Resolve the profile and its fallback from the same primary
            // selection. Do not reread a potentially changed worker default.
            $settings = $connection?->telegram_proxy_id === null ? TelegramWorkerSettings::query()->find(1) : null;
            $id = $connection?->telegram_proxy_id ?? $settings?->telegram_proxy_id;
            $profile = $id === null ? null : TelegramProxy::query()->findOrFail($id);
            $proxy = $profile === null ? $settings?->proxyConfig() : $profile->proxyConfig();
        }
        $scope = $connection === null ? null : $this->botScope($connection, $proxy);
        $primary = ['proxy' => $proxy, 'scope' => $scope, 'fallback' => false];
        if ($connection === null || $connection->method !== TelegramMethod::Bot || $connection->proxy_bypass
            || $proxy === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return $primary;
        }
        $this->restore();
        if (($this->accounts[$this->accountKey($scope['account'])]['until'] ?? 0) > now()->timestamp) {
            return $primary;
        }
        if ($this->allows($scope) && ! isset($this->botProbes[$scope['route']])) {
            return $primary;
        }
        $fallback = $profile?->fallback_proxy_id === null ? null : TelegramProxy::query()->find($profile->fallback_proxy_id);
        if ($fallback === null || $fallback->id === $profile->id) {
            return $primary;
        }
        $alternate = $fallback->proxyConfig();
        $alternateScope = $this->botScope($connection, $alternate);
        if ($alternateScope['route'] === $scope['route'] || ! $this->allows($alternateScope) || isset($this->botProbes[$alternateScope['route']])) {
            return $primary;
        }

        return ['proxy' => $alternate, 'scope' => $alternateScope, 'fallback' => true];
    }

    public function personalHandoffEnabled(): bool
    {
        return (bool) config('resumable-upload.personal_proxy_handoff_enabled')
            && app(AdaptiveWorkerCapacity::class)->adaptive();
    }

    /** Capture the applied personal route before a long-lived producer starts. */
    public function personalMusicScope(TelegramAccount $account): ?array
    {
        if (! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return null;
        }
        try {
            $known = app(PersonalTelegramRuntimeManager::class)->knownProxy($account);

            // Without an observed IPC route, do not guess where a fault occurred.
            return $known === null ? null : $this->personalScope($account, $known['proxy']);
        } catch (Throwable) {
            return null;
        }
    }

    /** Keep the existing personal scope fingerprint for compatibility. */
    private function personalScope(TelegramAccount $account, ?array $proxy): array
    {
        return ['route' => hash_hmac('sha256', serialize(['personal', ['account' => $account->id, 'configured' => $proxy]]), (string) config('app.key')),
            'transport' => 'personal', 'account' => (int) $account->id];
    }

    /**
     * The fallback is authorized by the explicit primary profile and the
     * separate experimental worker flag. A legacy/mixed account is ineligible.
     * Only a temporary part may request a handoff; publication keeps the
     * already selected route. Never switch merely because a primary recovered
     * while a healthy temporary generation is still in progress.
     *
     * @return array{proxy:?array,scope:array,handoff:bool}
     */
    public function personalSelection(TelegramAccount $account, ?array $known, bool $temporary): array
    {
        $primary = app(TelegramProxyResolver::class)->forAccount($account);
        $selection = ['proxy' => $primary, 'scope' => $this->personalScope($account, $primary), 'handoff' => false];
        if (! $this->personalHandoffEnabled() || $known === null || $known['proxy'] === null || $primary === null) {
            return $selection;
        }
        $choices = $account->connections()->distinct()->get(['telegram_proxy_id', 'proxy_bypass']);
        if ($choices->count() !== 1 || $choices->first()->proxy_bypass) {
            return $selection;
        }
        $id = $choices->first()->telegram_proxy_id ?? TelegramWorkerSettings::query()->whereKey(1)->value('telegram_proxy_id');
        $profile = $id === null ? null : TelegramProxy::query()->find($id);
        if ($profile === null || $profile->proxyConfig() !== $primary) {
            return $selection;
        }
        $fallback = $profile->fallback_proxy_id === null ? null : TelegramProxy::query()->find($profile->fallback_proxy_id);
        $alternate = $fallback?->proxyConfig();
        if ($alternate === $primary) {
            $alternate = null;
        }
        $current = $known['proxy'];
        $active = ['proxy' => $current, 'scope' => $this->personalScope($account, $current), 'handoff' => false];
        $approved = $current === $primary || ($alternate !== null && $current === $alternate);
        // No route change in publication or other legacy operations. A
        // revoked fallback will instead hit the existing mismatch fence.
        if (! $temporary) {
            return $approved ? $active : $selection;
        }
        if (ResumableUpload::query()->where('telegram_account_id', $account->id)
            ->whereNotNull('publication_started_at')->whereNull('publication_file_id')->exists()) {
            return $approved ? $active : $selection;
        }
        // Account cooldown must never be evaded by route choice.
        $this->restore();
        if (($this->accounts[$this->accountKey((int) $account->id)]['until'] ?? 0) > now()->timestamp) {
            return $approved ? $active : $selection;
        }
        if (! $approved) {
            // Explicit operator change to a named primary, not an arbitrary
            // alternate. The old route must still be verified before stop.
            return [...$selection, 'handoff' => $this->allows($selection['scope'])];
        }
        if ($current === $primary) {
            if ($this->allows($selection['scope']) || $alternate === null) {
                return $selection;
            }
            $alternateScope = $this->personalScope($account, $alternate);

            return $this->allows($alternateScope) ? ['proxy' => $alternate, 'scope' => $alternateScope, 'handoff' => true] : $selection;
        }
        $busyGeneration = ResumableUpload::query()->where('telegram_account_id', $account->id)
            ->whereIn('state', ['receiving', 'received'])->whereNotNull('telegram_file_id')
            ->whereIn('telegram_state', ['waiting', 'forwarding', 'retrying', 'parts_ready', 'finalizing', 'reconciling'])->exists();
        if ($this->allows($selection['scope']) && (! $busyGeneration || ! $this->allows($active['scope']))) {
            return [...$selection, 'handoff' => true];
        }

        return $active;
    }

    public function personalAdmissionScope(?TelegramConnection $connection, bool $temporary): ?array
    {
        if ($connection?->method !== TelegramMethod::Personal || ! $this->personalHandoffEnabled()) {
            return $this->scope($connection);
        }
        try {
            $account = $connection->account;
            if ($account === null) {
                return null;
            }

            return $this->personalSelection($account, app(PersonalTelegramRuntimeManager::class)->knownProxy($account), $temporary)['scope'];
        } catch (Throwable) {
            return $this->scope($connection);
        }
    }

    public function admissionScope(?TelegramConnection $connection): ?array
    {
        try {
            return $connection?->method === TelegramMethod::Bot ? $this->botSelection($connection)['scope'] : $this->personalAdmissionScope($connection, false);
        } catch (Throwable) {
            return null;
        }
    }

    /** One immutable selected client per transfer. No retry or replay inside this wrapper. */
    public function runBot(?TelegramConnection $connection, callable $operation): mixed
    {
        $selection = $this->botSelection($connection);
        $scope = $selection['scope'];
        if (! $this->allows($scope)) {
            throw new RuntimeNotAvailable('Telegram route temporarily unavailable.');
        }
        $probe = $this->recovering($scope);
        if ($probe) {
            $this->botProbes[$scope['route']] = true;
        }
        if ($selection['fallback']) {
            $this->fallbackSelections++;
            $this->dirty = true;
        }
        try {
            $result = $operation($selection['proxy']);
            $this->success($scope);

            return $result;
        } catch (Throwable $error) {
            $this->exception($scope, $error);
            throw $error;
        } finally {
            if ($probe) {
                unset($this->botProbes[$scope['route']]);
            }
        }
    }

    /** @return array{route:string,transport:string,account:int}|null */
    public function scope(?TelegramConnection $connection): ?array
    {
        if ($connection === null || $connection->telegram_account_id === null) {
            return null;
        }
        try {
            $resolver = app(TelegramProxyResolver::class);
            $transport = $connection->method->value;
            if (in_array($connection->method, [TelegramMethod::Roxi, TelegramMethod::Invite], true)) {
                $transport = 'roxi';
                $runtime = app(RoxiRuntime::class);
                // The shared native session can retain old settings until a
                // controlled restart. Never attribute its failure to a newly
                // configured proxy that has not been applied.
                $proxy = $runtime->isRunning()
                    ? ['native' => $runtime->client()->getSettings()->getConnection()->getProxies()]
                    : ['configured' => $resolver->workerDefault()];
            } elseif ($connection->method === TelegramMethod::Personal) {
                // Personal IPC may be fenced or retain a previous applied
                // route. Keep its failure domain account-local rather than
                // falsely opening another account's configured proxy.
                $known = $this->personalHandoffEnabled() ? app(PersonalTelegramRuntimeManager::class)->knownProxy($connection->account) : null;
                $proxy = ['account' => $connection->telegram_account_id, 'configured' => $known === null ? $resolver->forAccount($connection->account) : $known['proxy']];
            } else {
                $proxy = $resolver->forConnection($connection);
            }
            if (is_array($proxy)) {
                ksort($proxy);
            }

            return [
                'route' => hash_hmac('sha256', serialize([$transport, $proxy]), (string) config('app.key')),
                'transport' => $transport,
                'account' => (int) $connection->telegram_account_id,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    public function allows(?array $scope): bool
    {
        if ($scope === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return true;
        }

        return $this->remaining($scope) === 0 && ! isset($this->botProbes[$scope['route']]);
    }

    public function remaining(array $scope): int
    {
        $this->restore();

        return max(0, ($this->routes[$scope['route']]['until'] ?? 0) - now()->timestamp,
            ($this->accounts[$this->accountKey($scope['account'])]['until'] ?? 0) - now()->timestamp);
    }

    public function recovering(?array $scope): bool
    {
        if ($scope === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return false;
        }
        $this->restore();

        return $this->routes[$scope['route']]['recovering'] ?? false;
    }

    /** Wrap only the transport operation, not local validation or publication bookkeeping. */
    public function run(?TelegramConnection $connection, callable $operation): mixed
    {
        // Bot driver pins and observes the exact selected client itself.
        if ($connection?->method === TelegramMethod::Bot) {
            return $operation();
        }
        $scope = app(AdaptiveWorkerCapacity::class)->adaptive() ? $this->scope($connection) : null;
        try {
            $result = $operation();
            $this->success($scope);

            return $result;
        } catch (Throwable $error) {
            $this->exception($scope, $error);
            throw $error;
        }
    }

    public function exception(?array $scope, Throwable $error): void
    {
        if ($error instanceof RuntimeNotAvailable || $error instanceof PersonalSessionBusy || $error instanceof TelegramUploadStreamException) {
            return;
        }
        if ($error instanceof MediaDcPinConflict) {
            $this->dcConflicts++;

            return;
        }
        if ($error instanceof FileRedirect) {
            $this->dcRedirects++;

            return;
        }
        $decision = ErrorClassifier::classify($error);
        $this->failure($scope, $decision->kind, $decision->delaySeconds ?? 0);
    }

    public function failure(?array $scope, string $kind, int $delay = 0): void
    {
        if ($scope === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return;
        }
        $this->restore();
        $now = now()->timestamp;
        if ($kind === 'unauthorized') {
            $this->authorizationFaults++;

            return;
        }
        if (in_array($kind, ['flood_wait', 'rate_limit'], true)) {
            $account = $this->accountKey($scope['account']);
            $prior = $this->accounts[$account]['until'] ?? 0;
            $this->remember($this->accounts, $account, ['until' => max($prior, $now + max(1, min(300, $delay))), 'kind' => $kind, 'at' => $now]);
            $this->persist();

            return;
        }
        if (! in_array($kind, ['network', 'timeout'], true)) {
            return;
        }
        $route = $scope['route'];
        $state = $this->routes[$route] ?? ['transport' => $scope['transport'], 'failures' => [], 'until' => 0, 'recovering' => false, 'successes' => 0];
        $state['failures'] = array_slice([...array_filter($state['failures'], static fn (int $at): bool => $at >= $now - 30), $now], -3);
        $state['successes'] = 0;
        // A native RPC may take 90s to time out: three sequential timeouts
        // cannot fit the short burst window even when the route never recovers.
        $state['timeout_streak'] = $kind === 'timeout'
            ? min(3, ($state['last_timeout_at'] ?? 0) >= $now - 300 ? ($state['timeout_streak'] ?? 0) + 1 : 1)
            : 0;
        $state['last_timeout_at'] = $kind === 'timeout' ? $now : 0;
        $state['kind'] = $kind;
        $state['at'] = $now;
        if (count($state['failures']) >= 3 || $state['timeout_streak'] >= 3 || $state['recovering']) {
            $state['until'] = $now + 30;
            $state['recovering'] = true;
        }
        $this->remember($this->routes, $route, $state);
        $this->persist();
    }

    public function success(?array $scope): void
    {
        app(AdaptiveWorkerCapacity::class)->success();
        if ($scope === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return;
        }
        $this->restore();
        $route = $scope['route'];
        $state = $this->routes[$route] ?? ['transport' => $scope['transport'], 'failures' => [], 'until' => 0, 'recovering' => false, 'successes' => 0, 'kind' => null];
        $wasRecovering = $state['recovering'];
        if ($state['until'] > now()->timestamp) {
            return;
        }
        $state['at'] = now()->timestamp;
        $state['last_success'] = $state['at'];
        $hadTimeoutStreak = ($state['timeout_streak'] ?? 0) > 0;
        $state['timeout_streak'] = 0;
        $state['last_timeout_at'] = 0;
        if ($state['recovering'] && ++$state['successes'] >= 2) {
            $state['recovering'] = false;
            $state['failures'] = [];
            $state['until'] = 0;
        }
        $this->remember($this->routes, $route, $state);
        if ($wasRecovering || $hadTimeoutStreak) {
            $this->persist();
        }
    }

    public function matchesPersonalProxy(Connection $settings, ?array $configured): bool
    {
        $expected = $configured === null ? [] : [
            ($configured['type'] === 'socks5' ? SocksProxy::class : HttpProxy::class) => [[
                'address' => $configured['host'], 'port' => $configured['port'],
                ...array_intersect_key($configured, array_flip(['username', 'password'])),
            ]],
        ];

        return $settings->getProxies() == $expected && ($configured === null || ! $settings->getRetry());
    }

    /** Refuse a stale daemon in the opt-in path before any payload/publication RPC. */
    public function assertPersonalRoute(TelegramConnection $connection, Connection $settings): void
    {
        if (! $this->personalHandoffEnabled()) {
            return;
        }
        $known = app(PersonalTelegramRuntimeManager::class)->knownProxy($connection->account);
        if ($known === null || ! $this->matchesPersonalProxy($settings, $known['proxy'])) {
            throw new PersonalSessionBusy;
        }
    }

    /** Advisory settings returned by the authenticated IPC session, not a
     * guarantee about its currently connected sockets. No extra IPC calls.
     */
    public function observePersonal(TelegramConnection $connection, Connection $settings): void
    {
        if ($connection->method !== TelegramMethod::Personal) {
            return;
        }
        try {
            $scope = $this->scope($connection);
            if ($scope === null) {
                return;
            }
            $configured = app(TelegramProxyResolver::class)->forAccount($connection->account);

            $actual = $settings->getProxies();
            $this->rememberObservation($scope['route'], [
                'route' => substr($scope['route'], 0, 12),
                'applied' => substr(hash_hmac('sha256', serialize($actual), (string) config('app.key')), 0, 12),
                'matches_config' => $this->matchesPersonalProxy($settings, $configured),
                'at' => now()->timestamp,
            ]);
        } catch (Throwable) {
            // Diagnostics must not change admission, ACKs or generation identity.
        }
    }

    private function rememberObservation(string $route, array $observation): void
    {
        unset($this->personalObservations[$route]);
        if (count($this->personalObservations) >= self::LIMIT) {
            unset($this->personalObservations[array_key_first($this->personalObservations)]);
        }
        $this->personalObservations[$route] = $observation;
    }

    public function snapshot(): array
    {
        $this->restore();
        $now = now()->timestamp;
        $rows = [];
        foreach ($this->routes as $route => $state) {
            if ($state['at'] < $now - 600 && $state['until'] <= $now) {
                unset($this->routes[$route]);
                $this->dirty = true;

                continue;
            }
            $rows[] = ['route' => substr($route, 0, 12), 'transport' => $state['transport'],
                'state' => $state['until'] > $now ? 'open' : ($state['recovering'] ? 'recovering' : 'closed'),
                'cooldown_seconds' => max(0, $state['until'] - $now), 'last_fault' => $state['kind'], 'last_success_at' => $state['last_success'] ?? null,
                'recent_failures' => count(array_filter($state['failures'], static fn (int $at): bool => $at >= $now - 30))];
        }
        $cooldowns = 0;
        foreach ($this->accounts as $account => $state) {
            if ($state['until'] <= $now) {
                unset($this->accounts[$account]);
                $this->dirty = true;
            } else {
                $cooldowns++;
            }
        }

        usort($rows, static fn (array $a, array $b): int => [($a['state'] === 'closed' ? 1 : 0), -$a['cooldown_seconds'], -($a['last_success_at'] ?? 0)] <=> [($b['state'] === 'closed' ? 1 : 0), -$b['cooldown_seconds'], -($b['last_success_at'] ?? 0)]);

        $this->personalObservations = array_filter($this->personalObservations, static fn (array $row): bool => $row['at'] >= $now - 300);
        $this->persist();

        return ['persistence_available' => $this->persistenceAvailable && ! $this->writeFailed,
            'personal_observations' => array_slice(array_values($this->personalObservations), -16), 'fallback_selections' => $this->fallbackSelections,
            'routes' => array_slice($rows, 0, 32), 'tracked_routes' => count($rows), 'account_cooldowns' => $cooldowns,
            'authorization_faults' => $this->authorizationFaults, 'dc_redirects' => $this->dcRedirects, 'dc_conflicts' => $this->dcConflicts];
    }

    private function remember(array &$entries, int|string $key, array $state): void
    {
        unset($entries[$key]);
        if (count($entries) >= self::LIMIT) {
            unset($entries[array_key_first($entries)]);
        }
        $entries[$key] = $state;
        $this->dirty = true;
    }
}
