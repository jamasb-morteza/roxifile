<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Services\TelegramProxyResolver;
use danog\MadelineProto\FileRedirect;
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
                $proxy = ['account' => $connection->telegram_account_id, 'configured' => $resolver->forAccount($connection->account)];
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

        return $this->remaining($scope) === 0;
    }

    public function remaining(array $scope): int
    {
        return max(0, ($this->routes[$scope['route']]['until'] ?? 0) - now()->timestamp,
            ($this->accounts[$scope['account']]['until'] ?? 0) - now()->timestamp);
    }

    public function recovering(?array $scope): bool
    {
        return $scope !== null && app(AdaptiveWorkerCapacity::class)->adaptive()
            && ($this->routes[$scope['route']]['recovering'] ?? false);
    }

    /** Wrap only the transport operation, not local validation or publication bookkeeping. */
    public function run(?TelegramConnection $connection, callable $operation): mixed
    {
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
        $now = now()->timestamp;
        if ($kind === 'unauthorized') {
            $this->authorizationFaults++;

            return;
        }
        if (in_array($kind, ['flood_wait', 'rate_limit'], true)) {
            $prior = $this->accounts[$scope['account']]['until'] ?? 0;
            $this->remember($this->accounts, $scope['account'], ['until' => max($prior, $now + max(1, min(300, $delay))), 'kind' => $kind, 'at' => $now]);

            return;
        }
        if (! in_array($kind, ['network', 'timeout'], true)) {
            return;
        }
        $route = $scope['route'];
        $state = $this->routes[$route] ?? ['transport' => $scope['transport'], 'failures' => [], 'until' => 0, 'recovering' => false, 'successes' => 0];
        $state['failures'] = array_slice([...array_filter($state['failures'], static fn (int $at): bool => $at >= $now - 30), $now], -3);
        $state['successes'] = 0;
        $state['kind'] = $kind;
        $state['at'] = $now;
        if (count($state['failures']) >= 3 || $state['recovering']) {
            $state['until'] = $now + 30;
            $state['recovering'] = true;
        }
        $this->remember($this->routes, $route, $state);
    }

    public function success(?array $scope): void
    {
        app(AdaptiveWorkerCapacity::class)->success();
        if ($scope === null || ! app(AdaptiveWorkerCapacity::class)->adaptive()) {
            return;
        }
        $route = $scope['route'];
        $state = $this->routes[$route] ?? ['transport' => $scope['transport'], 'failures' => [], 'until' => 0, 'recovering' => false, 'successes' => 0, 'kind' => null];
        if ($state['until'] > now()->timestamp) {
            return;
        }
        $state['at'] = now()->timestamp;
        $state['last_success'] = $state['at'];
        if ($state['recovering'] && ++$state['successes'] >= 2) {
            $state['recovering'] = false;
            $state['failures'] = [];
            $state['until'] = 0;
        }
        $this->remember($this->routes, $route, $state);
    }

    public function snapshot(): array
    {
        $now = now()->timestamp;
        $rows = [];
        foreach ($this->routes as $route => $state) {
            if ($state['at'] < $now - 600 && $state['until'] <= $now) {
                unset($this->routes[$route]);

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
            } else {
                $cooldowns++;
            }
        }

        usort($rows, static fn (array $a, array $b): int => [($a['state'] === 'closed' ? 1 : 0), -$a['cooldown_seconds'], -($a['last_success_at'] ?? 0)] <=> [($b['state'] === 'closed' ? 1 : 0), -$b['cooldown_seconds'], -($b['last_success_at'] ?? 0)]);

        return ['routes' => array_slice($rows, 0, 32), 'tracked_routes' => count($rows), 'account_cooldowns' => $cooldowns,
            'authorization_faults' => $this->authorizationFaults, 'dc_redirects' => $this->dcRedirects, 'dc_conflicts' => $this->dcConflicts];
    }

    private function remember(array &$entries, int|string $key, array $state): void
    {
        unset($entries[$key]);
        if (count($entries) >= self::LIMIT) {
            unset($entries[array_key_first($entries)]);
        }
        $entries[$key] = $state;
    }
}
