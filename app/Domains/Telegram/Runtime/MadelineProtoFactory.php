<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Telegram\Models\TelegramWorkerSettings;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto\SpecialMethodType;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\AppInfo;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Settings\Database\Postgres;
use danog\MadelineProto\Stream\Proxy\HttpProxy;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use LogicException;
use RuntimeException;

use function Amp\delay;

/**
 * Builds MadelineProto settings from config/telegram.php.
 *
 * Session state lives in a dedicated PostgreSQL database (roxifile_madeline);
 * the application never queries its tables (design doc §6.9).
 */
class MadelineProtoFactory
{
    public function roxiSessionName(): string
    {
        return storage_path('app/private/madeline/roxi');
    }

    /**
     * @param  array<string, mixed>  $config  config('telegram.*') root array
     */
    public function build(array $config, string $session): Settings
    {
        $settings = new Settings;

        // Keep MTProto diagnostics outside the public document root for both
        // web sign-in and CLI/IPC workers.
        $settings->getLogger()
            ->setType(Logger::FILE_LOGGER)
            ->setExtra(storage_path('logs/MadelineProto.log'));

        $settings->setAppInfo(
            (new AppInfo)
                ->setApiId((int) $config['app_id'])
                ->setApiHash((string) $config['api_hash'])
                ->setDeviceModel((string) ($config['roxi']['device_model'] ?? 'Roxivia Web')),
        );

        $db = $config['database'] ?? [];

        $settings->setDb(
            (new Postgres)
                ->setUri(sprintf('tcp://%s:%s', $db['host'] ?? '127.0.0.1', $db['port'] ?? '5432'))
                ->setDatabase((string) ($db['database'] ?? 'roxifile_madeline'))
                ->setUsername((string) ($db['username'] ?? ''))
                ->setPassword((string) ($db['password'] ?? '')),
        );

        $proxy = array_key_exists('proxy_config', $config)
            ? $config['proxy_config']
            : (TelegramWorkerSettings::getConnectionResolver() === null ? null : TelegramWorkerSettings::query()->find(1)?->proxyConfig());
        if ($proxy !== null) {
            $proxyClass = $proxy['type'] === 'socks5' ? SocksProxy::class : HttpProxy::class;
            $settings->setConnection(
                $settings->getConnection()->setRetry(false)->addProxy($proxyClass, [
                    'address' => $proxy['host'],
                    'port' => $proxy['port'],
                    ...array_intersect_key($proxy, array_flip(['username', 'password'])),
                ]),
            );
        }

        return $settings;
    }

    /**
     * Instantiate the MadelineProto API for the given session (async boot).
     *
     * @param  array<string, mixed>  $config
     */
    public function make(array $config, string $session): API
    {
        return new API($session, $this->build($config, $session));
    }

    /**
     * Build settings for an owner-scoped personal session.
     *
     * MadelineProto's database serializer is not encrypted. Production
     * deployments must confirm encryption for the database storage and its
     * backups before personal authorization state can be persisted.
     *
     * @param  array<string, mixed>  $config
     */
    public function buildPersonal(array $config, string $session): Settings
    {
        if (($config['database']['encryption_at_rest_confirmed'] ?? false) !== true) {
            throw new PersonalTelegramStorageUnavailable('Personal Telegram sessions require encrypted PostgreSQL storage and backups.');
        }

        $settings = $this->build($config, $session);
        $database = $settings->getDb();

        if (! $database instanceof Postgres) {
            throw new LogicException('Personal Telegram sessions require the dedicated PostgreSQL database.');
        }

        // Pin the ORM tables to this RoxiFile owner/account rather than
        // MadelineProto's fallback Telegram-user ID, which can be shared.
        $database->setEphemeralFilesystemPrefix('p'.substr(hash('sha256', basename($session)), 0, 32));

        return $settings;
    }

    /**
     * Instantiate a personal MadelineProto API with owner-scoped persistence.
     *
     * @param  array<string, mixed>  $config
     */
    public function makePersonal(array $config, string $session): API
    {
        return new API($session, $this->buildPersonal($config, $session));
    }

    /**
     * Restart only an already authenticated, owner-scoped IPC daemon.
     * Caller holds exclusive activity and verifies worker ownership.
     *
     * @param  callable(): void  $assertOwnership
     */
    public function restartPersonal(API $api, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
    {
        $call = static fn (callable $rpc): mixed => MadelineProtoPartTransport::awaitIpcCall($rpc, $deadline, $activity);
        $assertOwnership();
        if (! $api->isIpc() || $call($api->getSessionName(...)) !== $session) {
            throw new RuntimeException('Unexpected personal IPC session.');
        }
        $client = Client::giveInstanceBySession($session);
        if (! $client instanceof Client) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable.');
        }
        $rpc = static fn (string $method, array $args = []): mixed => $call(fn () => $client->__call($method, $args));
        $self = $rpc('getSelf');
        if ($rpc('getAuthorization') !== API::LOGGED_IN || ! is_array($self) || ($self['id'] ?? null) !== $expectedSelf
            || ($self['bot'] ?? false)) {
            throw new RuntimeException('Personal reconnect identity mismatch.');
        }
        $settings = $rpc('getSettings');
        if (! $settings instanceof Settings) {
            throw new RuntimeException('Personal reconnect settings unavailable.');
        }
        $route = $this->reconnectRoute($settings->getConnection());
        $paths = $client->getSession();
        $previous = $call($paths->getIpcState(...));
        if ($previous === null || $previous->getException() !== null) {
            throw new RuntimeNotAvailable('Personal IPC startup state temporarily unavailable.');
        }
        $assertOwnership();
        $rpc('restart');
        // Wait for a different daemon startup ID, not merely a delay or a
        // cached getSelf reply from the process being restarted.
        do {
            delay(0.25, cancellation: $deadline);
            $fresh = $call($paths->getIpcState(...));
        } while ($fresh === null || $fresh->getStartupId() === $previous->getStartupId());
        if ($fresh->getException() !== null) {
            throw new RuntimeNotAvailable('Personal IPC restart temporarily unavailable.');
        }
        $assertOwnership();
        $users = $rpc('methodCallAsyncRead', ['users.getUsers', [
            'id' => [['_' => 'inputUserSelf']],
            'specialMethodType' => SpecialMethodType::USER_RELATED,
            'cancellation' => $deadline, 'timeout' => max(0.001, $deadline->remainingSeconds()), 'floodWaitLimit' => 0,
        ], null]);
        $settings = $rpc('getSettings');
        if ($call(fn () => $api->getAuthorization()) !== API::LOGGED_IN || ($users[0]['id'] ?? null) !== $expectedSelf
            || ($users[0]['bot'] ?? false) || ! $settings instanceof Settings || ! hash_equals($route, $this->reconnectRoute($settings->getConnection()))) {
            throw new RuntimeException('Personal reconnect route or identity changed.');
        }
        $assertOwnership();
        $deadline->throwIfRequested();
    }

    /** Stop only an authenticated, previously fenced orphan; never attach an auto-reconnecting client. */
    public function stopDirtyPersonal(array $config, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, callable $assertOwnership): void
    {
        $expected = $this->buildPersonal($config, $session)->getConnection();
        (new DirtyPersonalIpcRecovery)->stop($session, $expectedSelf, $deadline, $assertOwnership,
            fn (Settings $actual): bool => hash_equals($this->reconnectRoute($expected), $this->reconnectRoute($actual->getConnection())));
    }

    public function verifyRecoveredPersonal(API $api, array $config, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity): void
    {
        $call = static fn (callable $rpc): mixed => MadelineProtoPartTransport::awaitIpcCall($rpc, $deadline, $activity);
        $self = $call($api->getSelf(...));
        $actual = $call($api->getSettings(...));
        $expected = $this->buildPersonal($config, $session)->getConnection();
        if (! $api->isIpc() || $call($api->getSessionName(...)) !== $session
            || $call($api->getAuthorization(...)) !== API::LOGGED_IN || ! is_array($self)
            || ($self['id'] ?? null) !== $expectedSelf || ($self['bot'] ?? false)
            || ! $actual instanceof Settings || ! hash_equals($this->reconnectRoute($expected), $this->reconnectRoute($actual->getConnection()))) {
            throw new RuntimeException('Recovered personal IPC identity or route mismatch.');
        }
    }

    /**
     * The vendor IPC runner boots from persisted settings before the new API
     * wrapper can apply its constructor settings. Stage the approved route
     * while the old authenticated daemon is exclusively fenced and idle.
     * An uncertain update/serialization must quarantine the session.
     */
    public function stagePersonalHandoff(API $api, array $old, array $next, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
    {
        $assertOwnership();
        $this->verifyRecoveredPersonal($api, $old, $session, $expectedSelf, $deadline, $activity);
        $client = Client::giveInstanceBySession($session);
        if (! $client instanceof Client) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable.');
        }
        $settings = $this->buildPersonal($next, $session)->getConnection();
        $call = static fn (string $method, array $args = []): mixed => MadelineProtoPartTransport::awaitIpcCall(fn () => $client->__call($method, $args), $deadline, $activity);
        $assertOwnership();
        $call('updateSettings', [$settings]);
        $this->verifyRecoveredPersonal($api, $next, $session, $expectedSelf, $deadline, $activity);
        $assertOwnership();
        $call('serialize');
        $this->verifyRecoveredPersonal($api, $next, $session, $expectedSelf, $deadline, $activity);
        $assertOwnership();
        $deadline->throwIfRequested();
    }

    /** Disable the old client's automatic reconnect before raw IPC shutdown. */
    public function disconnectPersonal(API $api, string $session, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity): void
    {
        $call = static fn (callable $rpc): mixed => MadelineProtoPartTransport::awaitIpcCall($rpc, $deadline, $activity);
        if (! $api->isIpc() || $call($api->getSessionName(...)) !== $session) {
            throw new RuntimeException('Unexpected personal IPC session.');
        }
        $client = Client::giveInstanceBySession($session);
        if (! $client instanceof Client) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable.');
        }
        $call($client->disconnect(...));
    }

    /** Complete the old API destructor before creating a replacement client. */
    public function finalizePersonalDisconnect(MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity): void
    {
        MadelineProtoPartTransport::awaitIpcCall(API::finalize(...), $deadline, $activity);
    }

    public function assertPersonalStopped(string $session): void
    {
        if (! PersonalSessionFence::daemonStopped($session)) {
            throw new PersonalSessionBusy;
        }
    }

    /** Verify live self and the authorized DC before admitting a payload RPC. */
    public function verifyPersonalHandoff(API $api, array $config, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
    {
        $assertOwnership();
        $this->verifyRecoveredPersonal($api, $config, $session, $expectedSelf, $deadline, $activity);
        $client = Client::giveInstanceBySession($session);
        if (! $client instanceof Client) {
            throw new RuntimeNotAvailable('Personal IPC temporarily unavailable.');
        }
        $call = static fn (string $method, array $args): mixed => MadelineProtoPartTransport::awaitIpcCall(fn () => $client->__call($method, $args), $deadline, $activity);
        $users = $call('methodCallAsyncRead', ['users.getUsers', [
            'id' => [['_' => 'inputUserSelf']],
            'specialMethodType' => SpecialMethodType::USER_RELATED,
            'cancellation' => $deadline, 'timeout' => max(0.001, $deadline->remainingSeconds()), 'floodWaitLimit' => 0,
        ], null]);
        if (($users[0]['id'] ?? null) !== $expectedSelf || ($users[0]['bot'] ?? false)) {
            throw new RuntimeException('Personal handoff live identity mismatch.');
        }
        $authorized = MadelineProtoPartTransport::resolveIpcMediaDc($call, $deadline);
        MediaDcPolicy::configured()->initial($authorized);
        $assertOwnership();
        $deadline->throwIfRequested();
    }

    protected function reconnectRoute(Connection $settings): string
    {
        return hash('sha256', serialize([$settings->getProxies(), $settings->getRetry(), $settings->getProtocol(),
            $settings->getTransport(), $settings->getIpv6(), $settings->getTestMode(), $settings->getObfuscated()]));
    }
}
