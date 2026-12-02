<?php

namespace App\Domains\Telegram\Runtime;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProto\SpecialMethodType;
use danog\MadelineProto\Settings\Connection;
use RuntimeException;

use function Amp\async;

/** Only existing worker-owned sessions; temporary parts and fenced publication. */
class MadelineProtoPartTransport
{
    public function __construct(private readonly RoxiRuntime $runtime, private readonly PersonalTelegramRuntimeManager $personal) {}

    /** @param callable(int, int, string): array{method: string, args: array<string, mixed>, dc?: int} $prepare */
    public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
    {
        $account = $connection->account()->firstOrFail();
        if ($account->status !== TelegramAccountStatus::Connected) {
            throw new RuntimeNotAvailable('Telegram account temporarily unavailable.');
        }
        if ($connection->method === TelegramMethod::Personal && $account->method === TelegramMethod::Personal
            && ! $account->is_system && $account->user_id === $connection->user_id) {
            return $this->personal->partOperation($account, fn (API $api, PersonalSessionActivity $activity): bool => $this->sendViaApi($api, $prepare, $deadline, $connection->chat_id, activity: $activity), $connection->chat_id, $deadline);
        }
        if (in_array($connection->method, [TelegramMethod::Roxi, TelegramMethod::Invite], true)
            && $account->method === TelegramMethod::Roxi && $account->is_system) {
            return $this->sendViaNative($this->runtime->client(), $prepare, $deadline);
        }

        throw new RuntimeException('Unsupported part transport account.');
    }

    /** @param callable(int, int, string, callable(string, array<string, mixed>, int): mixed): bool $operation */
    public function publication(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
    {
        $account = $connection->account()->firstOrFail();
        if ($account->status !== TelegramAccountStatus::Connected) {
            throw new RuntimeNotAvailable('Telegram account temporarily unavailable.');
        }
        if ($connection->method === TelegramMethod::Personal && $account->method === TelegramMethod::Personal
            && ! $account->is_system && $account->user_id === $connection->user_id) {
            return $this->personal->partOperation($account, fn (API $api, PersonalSessionActivity $activity): bool => $this->sendViaApi($api, $operation, $deadline, $connection->chat_id, true, $activity), deadline: $deadline);
        }
        if (in_array($connection->method, [TelegramMethod::Roxi, TelegramMethod::Invite], true)
            && $account->method === TelegramMethod::Roxi && $account->is_system) {
            return $this->sendViaNative($this->runtime->client(), $operation, $deadline, true);
        }

        throw new RuntimeException('Unsupported publication account.');
    }

    /** @param callable(int, int, string, callable): mixed $prepare */
    public function sendViaApi(API $api, callable $prepare, MadelineProtoTransferDeadline $deadline, ?int $expectedSelf, bool $publication = false, ?PersonalSessionActivity $activity = null): bool
    {
        if (! $api->isIpc()) {
            throw new RuntimeException('Expected an existing personal IPC session.');
        }
        $client = Client::giveInstanceBySession($api->getSessionName());
        if (! $client instanceof Client) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable.');
        }
        $call = static fn (string $method, array $args): mixed => self::awaitIpcCall(
            fn () => $client->__call($method, $args), $deadline, $activity,
        );
        $self = $call('getSelf', []);
        if (! is_array($self) || ! is_int($self['id'] ?? null)
            || $self['id'] <= 0 || $self['id'] !== $expectedSelf) {
            throw new RuntimeException('Personal transfer identity mismatch.');
        }
        $dc = self::resolveIpcMediaDc($call, $deadline);
        $settings = $call('getSettings', []);
        $route = $this->route($settings->getConnection(), $api->getSessionName());
        if ($publication) {
            return $prepare($self['id'], $dc, $route, fn (string $method, array $args, int $target): mixed => $call('methodCallAsyncRead', [$method, $this->publicationArguments($method, $args, $deadline), self::partDc($target)])) === true;
        }
        $request = $prepare($self['id'], $dc, $route, static fn (): never => throw new RuntimeException('Publication unavailable in part mode.'));
        $args = $this->arguments($request['method'], $request['args'], $deadline);
        $selected = self::partDc($request['dc'] ?? $dc);
        $result = $call('methodCallAsyncRead', [$request['method'], $args, $selected]);
        $deadline->throwIfRequested();

        return $result === true;
    }

    /** @param callable(int, int, string, callable): mixed $prepare */
    private function sendViaNative(MTProto $api, callable $prepare, MadelineProtoTransferDeadline $deadline, bool $publication = false): bool
    {
        $self = $api->getSelf();
        $login = $api->loginState->getState();
        $logical = $login->authorizedDc;
        if ($login->state !== API::LOGGED_IN || ! is_int($logical) || $logical <= 0 || ! is_array($self) || ! is_int($self['id'] ?? null)
            || $self['id'] <= 0 || ! $api->datacenter->has(-$logical)) {
            throw new RuntimeException('Expected an authorized media DC.');
        }
        $dc = -$logical;
        $route = $this->route($api->getSettings()->getConnection(), 'roxi');
        if ($publication) {
            return $prepare($self['id'], $dc, $route, function (string $method, array $args, int $target) use ($api, $deadline): mixed {
                $target = self::partDc($target);
                if (! $api->datacenter->has($target)) {
                    throw new RuntimeException('Selected Telegram DC is unavailable.');
                }

                return $api->methodCallAsyncRead($method, $this->publicationArguments($method, $args, $deadline), $target);
            }) === true;
        }
        $request = $prepare($self['id'], $dc, $route, static fn (): never => throw new RuntimeException('Publication unavailable in part mode.'));
        $selected = self::partDc($request['dc'] ?? $dc);
        if (! $api->datacenter->has($selected)) {
            throw new RuntimeException('Selected Telegram DC is unavailable.');
        }
        $result = $api->methodCallAsyncRead($request['method'], $this->arguments($request['method'], $request['args'], $deadline), $selected);
        $deadline->throwIfRequested();

        return $result === true;
    }

    /**
     * MadelineProto ExitFailure can replace the remote cancellation cause
     * with Client backtrace. Only a locally proven deadline expiry makes
     * an otherwise ambiguous cancellation retryable; preserve all other
     * failures (including authorization and integrity errors).
     */
    public static function awaitIpcCall(callable $call, MadelineProtoTransferDeadline $deadline, ?PersonalSessionActivity $activity = null): mixed
    {
        $deadline->throwIfRequested();
        try {
            $release = $activity?->retain();
            $result = async(static function () use ($call, $release, $activity): mixed {
                try {
                    return $call();
                } catch (\Throwable $error) {
                    // A broken channel can fail locally before the daemon's
                    // work settles. Do not mark the session safe to restart.
                    if (ErrorClassifier::classify($error)->kind === 'network') {
                        $activity?->inhibitReconnect();
                    }
                    throw $error;
                } finally {
                    $release?->__invoke();
                }
            })->ignore()
                ->await(new TimeoutCancellation(max(0.001, $deadline->remainingSeconds() + 5)));
        } catch (CancelledException $error) {
            $deadline->throwIfRequested();

            throw $error;
        }
        $deadline->throwIfRequested();

        return $result;
    }

    /**
     * IPC exposes currentDatacenter, not the authorized login DC. The
     * installed vendor routes USER_RELATED RPCs via authorizedDc.
     * Use this_dc (not nearest_dc); fail closed on invalid responses.
     *
     * @param  callable(string, array<int, mixed>): mixed  $call
     */
    public static function resolveIpcMediaDc(callable $call, MadelineProtoTransferDeadline $deadline): int
    {
        $deadline->throwIfRequested();
        $result = $call('methodCallAsyncRead', ['help.getNearestDc', [
            'specialMethodType' => SpecialMethodType::USER_RELATED,
            'cancellation' => $deadline,
            'timeout' => max(0.001, $deadline->remainingSeconds()),
            'floodWaitLimit' => 0,
        ], null]);
        $deadline->throwIfRequested();
        if (! is_array($result) || ! is_int($result['this_dc'] ?? null) || $result['this_dc'] <= 0) {
            throw new RuntimeException('Authorized Telegram DC could not be verified.');
        }

        return -$result['this_dc'];
    }

    private static function partDc(int $dc): int
    {
        if ($dc === 0 || abs($dc) > 5) {
            throw new RuntimeException('Invalid production Telegram DC.');
        }

        return $dc;
    }

    /** @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function publicationArguments(string $method, array $args, MadelineProtoTransferDeadline $deadline): array
    {
        if (! in_array($method, ['messages.uploadMedia', 'messages.sendMedia', 'messages.search', 'messages.getHistory', 'messages.getMessages', 'channels.getMessages'], true)) {
            throw new RuntimeException('Unsupported publication RPC.');
        }
        $deadline->throwIfRequested();

        $args += ['cancellation' => $deadline, 'timeout' => max(0.001, $deadline->remainingSeconds()), 'floodWaitLimit' => 0];
        // uploadMedia is a messages RPC on the generation's positive logical
        // DC. FILE_RELATED would cause MadelineProto to switch to a media
        // cluster and Telegram rejects it with MTPROTO_CLUSTER_INVALID.
        if ($method !== 'messages.uploadMedia') {
            $args['specialMethodType'] = SpecialMethodType::USER_RELATED;
        }

        return $args;
    }

    private function route(Connection $settings, string $session): string
    {
        return hash_hmac('sha256', serialize([$session, $settings->getProxies(), $settings->getRetry(),
            $settings->getProtocol(), $settings->getTransport(), $settings->getIpv6(), $settings->getTestMode(),
            $settings->getObfuscated()]), (string) config('app.key'));
    }

    /** @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function arguments(string $method, array $args, MadelineProtoTransferDeadline $deadline): array
    {
        if (! in_array($method, ['upload.saveFilePart', 'upload.saveBigFilePart'], true)) {
            throw new RuntimeException('Only temporary part RPCs are allowed.');
        }
        $deadline->throwIfRequested();

        return $args + ['cancellation' => $deadline, 'timeout' => max(0.001, $deadline->remainingSeconds()),
            'floodWaitLimit' => 0, 'specialMethodType' => SpecialMethodType::FILE_RELATED];
    }
}
