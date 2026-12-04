<?php

namespace Tests\Live;

use Amp\ByteStream\WritableStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use App\Domains\Telegram\Actions\ProbeTelegramProxy;
use App\Domains\Telegram\Runtime\MadelineProtoIpcTransfer;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Services\TelegramProxyProbeTransport;
use danog\DialogId\DialogId;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Ipc\Wrapper;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Settings\Database\Memory;
use danog\MadelineProto\Stream\MTProtoTransport\AbridgedStream;
use danog\MadelineProto\Stream\MTProtoTransport\IntermediateStream;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

/** Test-only session: never reads Laravel's Telegram credentials or state. */
final class QaMtprotoSession implements QaMtprotoClient
{
    public const TITLES = [
        'sender' => 'RoxiFile Sharing QA Sender',
        'recipient' => 'RoxiFile Sharing QA Recipient',
    ];

    private const CONFIG = 'config.json';

    public const DEFAULT_PROXY_PORT = 2080;

    private $lock;

    private API $api;

    private array $configuration;

    private ?QaTcpFaultRelay $faultRelay = null;

    private ?Connection $originalConnection = null;

    private bool $interruptionRecovered = false;

    private ?string $interruptDirection = null;

    private int $attemptSeconds = 75;

    public static function attemptSeconds(int $fixtureBytes): int
    {
        if ($fixtureBytes < 0 || $fixtureBytes > QaMtprotoRuntime::MAX_FIXTURE_BYTES) {
            throw new RuntimeException('Invalid bounded QA fixture size.');
        }

        return $fixtureBytes > 2 * 1024 * 1024 ? 180 : 75;
    }

    public function __construct(public readonly string $root)
    {
        self::assertPrivateDirectory($root);
        $lockPath = $root.'/qa.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Invalid QA lock.');
        }
        // Do not inherit the QA lock into a spawned MadelineProto IPC worker.
        $this->lock = fopen($lockPath, 'ce');
        if (! is_resource($this->lock) || ! flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('QA session already in use.');
        }
        chmod($lockPath, 0600);
    }

    public static function profileRoot(string $home, string $profile): string
    {
        return $home.'/.local/share/'.match ($profile) {
            'default' => 'roxifile-sharing-qa',
            'dc2' => 'roxifile-sharing-qa-dc2',
            default => throw new RuntimeException('QA profile is invalid.'),
        };
    }

    public static function assertPrivateDirectory(string $root): void
    {
        if ((! str_ends_with($root, '/.local/share/roxifile-sharing-qa') && ! str_ends_with($root, '/.local/share/roxifile-sharing-qa-dc2'))
            || realpath($root) !== $root || ! is_dir($root)
            || fileowner($root) !== posix_geteuid() || (fileperms($root) & 0777) !== 0700) {
            throw new RuntimeException('Dedicated private QA directory required.');
        }
    }

    public function hasConfig(): bool
    {
        return is_file($this->root.'/'.self::CONFIG);
    }

    public function initialize(int $appId, string $appHash, string $protectedUsernameHash): void
    {
        if ($this->hasConfig() || file_exists($this->root.'/session')
            || $appId <= 0 || ! preg_match('/^[a-f0-9]{32}$/D', $appHash)
            || ! preg_match('/^[a-f0-9]{64}$/D', $protectedUsernameHash)) {
            throw new RuntimeException('Invalid fresh QA configuration.');
        }
        $this->writeConfig([
            'app_id' => $appId, 'api_hash' => $appHash,
            'protected_username_hash' => $protectedUsernameHash,
            'account_id' => null, 'chats' => [],
        ]);
    }

    /** Only the interactive setup path can perform login. */
    public function connect(bool $interactive = false, ?string $protectedUsernameHash = null, ?int $proxyOverride = null, bool $resumeOnly = false, ?string $interruptDirection = null, int $fixtureBytes = 0): void
    {
        $path = $this->root.'/'.self::CONFIG;
        if (! is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600 || fileowner($path) !== posix_geteuid()) {
            throw new RuntimeException('QA configuration missing or not private.');
        }
        $this->configuration = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $c = $this->configuration;
        if (! is_int($c['app_id'] ?? null) || $c['app_id'] <= 0
            || ! preg_match('/^[a-f0-9]{32}$/D', $c['api_hash'] ?? '')
            || ! preg_match('/^[a-f0-9]{64}$/D', $c['protected_username_hash'] ?? '')
            || $protectedUsernameHash === null || ! hash_equals($c['protected_username_hash'], $protectedUsernameHash)
            || (! $interactive && (! is_int($c['account_id'] ?? null) || $c['account_id'] <= 0 || array_keys($c['chats'] ?? []) !== array_keys(self::TITLES)))) {
            throw new RuntimeException('Complete the dedicated QA login and destination setup first.');
        }
        $port = $interactive ? ($proxyOverride ?? $c['proxy_port'] ?? self::DEFAULT_PROXY_PORT) : ($c['proxy_port'] ?? null);
        if (! is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('QA SOCKS5 proxy configuration missing or invalid. Run the setup again.');
        }
        if ($interactive && ($c['proxy_port'] ?? null) !== $port) {
            $c['proxy_port'] = $port;
            $this->configuration = $c;
            $this->writeConfig($c);
        }
        $comparison = self::comparisonProxyPort(getenv('ROXI_QA_COMPARE_PROXY_PORT'), $port);
        if ($comparison !== null) {
            $root = getenv('ROXI_SHARING_QA_ROOT');
            if ($interactive || $interruptDirection !== null || $fixtureBytes === 0
                || getenv('ROXI_QA_TRANSPORT') !== 'live'
                || ! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
                || realpath($root) !== $root || getcwd() !== $root
                || (fileperms($root) & 0777) !== 0700) {
                throw new RuntimeException('Alternate proxy comparison requires an explicit isolated live fixture.');
            }
            self::assertProxyAvailable($comparison);
        }
        if (! $interactive && $comparison === null && $interruptDirection === null) {
            $this->probeNetwork('before');
        }
        self::assertProxyAvailable($port);
        if ($interactive) {
            fwrite(STDOUT, "Connecting to Telegram through SOCKS5 127.0.0.1:$port. Waiting for MTProto initialization...\n");
        }
        $session = $this->root.'/session';
        if (is_link($session) || (file_exists($session) && (! is_dir($session) || realpath($session) !== $session
            || (fileperms($session) & 0777) !== 0700 || fileowner($session) !== posix_geteuid()))) {
            throw new RuntimeException('Unsafe QA session directory.');
        }
        if ((! $interactive || $resumeOnly) && (! is_file($session.'/safe.php') || is_link($session.'/safe.php'))) {
            throw new RuntimeException('QA session is not authorized. Run interactive setup and finish the login.');
        }
        if (is_dir($session)) {
            foreach (new \FilesystemIterator($session) as $entry) {
                if ($entry->isLink()) {
                    throw new RuntimeException('Symlinks are not allowed in the QA session.');
                }
            }
        }
        $this->attemptSeconds = self::attemptSeconds($fixtureBytes);
        $settings = new Settings;
        $settings->getAppInfo()->setApiId($c['app_id'])->setApiHash($c['api_hash'])
            ->setShowPrompt(false)->setDeviceModel('RoxiFile isolated sharing QA');
        // Small disposable QA accounts only: independent serialized session state,
        // never the application's PostgreSQL, Redis, or existing Madeline state.
        $settings->setDb(new Memory);
        $settings->getLogger()->setType(Logger::FILE_LOGGER)->setExtra($this->root.'/madeline-qa.log')->setLevel(Logger::NOTICE);
        // Do not kill the IPC daemon through background update RPCs
        // before the bounded payload deadline can take effect.
        $settings->getRpc()->setFloodTimeout(5)->setRpcDropTimeout(max(120, $this->attemptSeconds + 45));
        // Keep the dedicated QA proxy from being saturated by parallel parts.
        $settings->getFiles()->setUploadParallelChunks(1)->setDownloadParallelChunks(1);
        $framing = getenv('ROXI_QA_FRAMING') ?: 'abridged';
        $mediaSocketLimit = self::mediaSocketLimit(getenv('ROXI_QA_MEDIA_SOCKET_LIMIT'));
        if ($mediaSocketLimit !== 1 && ($interactive || $comparison !== null || $interruptDirection !== null
            || $framing !== 'abridged' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PIPELINE') !== '8' || ! in_array(getenv('ROXI_QA_LARGE_MIB'), ['10', '50', '100'], true)
            || getenv('ROXI_QA_PARALLEL_PARTS') !== '4')) {
            throw new RuntimeException('Media socket comparison requires the isolated 10/50/100 MiB parallel-4 fixture.');
        }
        if ($interruptDirection !== null && ($interactive || ! in_array($interruptDirection, ['download', 'upload'], true))) {
            throw new RuntimeException('Interruption testing requires a non-interactive QA run.');
        }
        $this->interruptDirection = $interruptDirection;
        $settings->setConnection(self::networkSettings($port, $framing, $mediaSocketLimit));
        $this->api = new API($session, $settings);
        if ($interactive && ! $resumeOnly && $this->api->getAuthorization() !== API::LOGGED_IN) {
            $this->api->start();
        }
        if ($this->api->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('QA session is not authorized. Run interactive setup and finish the login.');
        }
        // A newly authorized IPC session can return stale cached identity data.
        $self = $this->api->fullGetSelf();
        if (! is_array($self) || empty($self['id'])) {
            throw new RuntimeException('QA login succeeded, but Telegram identity could not be fetched. Retry setup.');
        }
        if (! empty($self['bot'])) {
            throw new RuntimeException('QA requires a Telegram user account, not a bot.');
        }
        $username = strtolower((string) ($self['username'] ?? ''));
        if ($username === '') {
            throw new RuntimeException('QA account has no username. Set a username in Telegram Settings and retry setup.');
        }
        if (hash_equals($c['protected_username_hash'], hash('sha256', $username))) {
            throw new RuntimeException('QA login belongs to the main Roxi account. Use the separate QA account.');
        }
        if ($c['account_id'] !== null && $c['account_id'] !== (int) $self['id']) {
            throw new RuntimeException('QA account does not match the previously authorized identity.');
        }
        if (str_ends_with($this->root, '/roxifile-sharing-qa-dc2')) {
            $oldRoot = dirname($this->root).'/roxifile-sharing-qa';
            self::assertPrivateDirectory($oldRoot);
            $oldConfig = $oldRoot.'/'.self::CONFIG;
            if (! is_file($oldConfig) || is_link($oldConfig) || fileowner($oldConfig) !== posix_geteuid()
                || (fileperms($oldConfig) & 0777) !== 0600) {
                throw new RuntimeException('QA original identity configuration cannot be verified.');
            }
            $oldId = json_decode(file_get_contents($oldConfig), true, flags: JSON_THROW_ON_ERROR)['account_id'] ?? null;
            if (! is_int($oldId) || $oldId <= 0 || $oldId === (int) $self['id']) {
                throw new RuntimeException('QA DC2 profile requires an account distinct from the original QA identity.');
            }
        }
        if ($interactive && $c['account_id'] === null) {
            $this->configuration['account_id'] = (int) $self['id'];
            $this->writeConfig($this->configuration);
        }

        // The API constructor queues updates when attaching to an existing IPC
        // process. Explicitly apply and check the effective transport profile.
        $this->api->updateSettings($settings->getConnection());
        $this->api->updateSettings($settings->getFiles());
        $this->api->updateSettings($settings->getRpc());
        $effective = $this->api->getSettings();
        $connection = $effective->getConnection();
        if ($connection->getProxies() !== $settings->getConnection()->getProxies()
            || $connection->getRetry() || $connection->getProtocol() !== $settings->getConnection()->getProtocol()
            || $connection->getMaxMediaSocketCount() !== $mediaSocketLimit
            || $effective->getFiles()->getUploadParallelChunks() !== 1
            || $effective->getFiles()->getDownloadParallelChunks() !== 1
            || $effective->getRpc()->getRpcDropTimeout() !== max(120, $this->attemptSeconds + 45)) {
            throw new RuntimeException('QA transport profile did not reach the IPC session.');
        }
        unset($effective);
        // Framing comparisons must use a fresh connection, not a settings
        // change applied to an already established media socket.
        if (($framing !== 'abridged' || $mediaSocketLimit !== 1) && ! $interactive && $comparison === null && $interruptDirection === null) {
            $this->originalConnection = self::networkSettings($port);
            $this->refreshQaTransport($settings->getConnection());
        }
        if ($comparison !== null) {
            // Only the pinned QA IPC session is restarted; its private config
            // and the application's configured default proxy are never edited.
            $this->originalConnection = self::networkSettings($port, $framing);
            $candidate = self::networkSettings($comparison, $framing);
            $this->api->updateSettings($candidate);
            $this->refreshQaTransport($candidate);
            fwrite(STDERR, "QA comparison route: explicitly authorized loopback SOCKS5 port $comparison.\n");
        }
        if ($interruptDirection !== null) {
            $this->originalConnection = self::networkSettings($port, $framing);
            $this->faultRelay = new QaTcpFaultRelay($port, $interruptDirection);
            $relayConnection = self::networkSettings($this->faultRelay->port, $framing);
            $this->api->updateSettings($relayConnection);
            $this->refreshQaTransport($relayConnection);
            $this->faultRelay->assertTraffic();
        }
        fwrite(STDERR, "QA MTProto framing=$framing, media_socket_limit=$mediaSocketLimit, upload_parallel=1, download_parallel=1, direct_retry=off, payload_deadline={$this->attemptSeconds}s\n");

    }

    /** Reconnect only the pinned, dedicated QA IPC session, never an app worker. */
    private function refreshQaTransport(Connection $connection): void
    {
        $self = $this->api->getSelf();
        if ($this->api->getSessionName() !== $this->root.'/session' || ! $this->api->isIpc()
            || ! is_array($self) || ($self['id'] ?? null) !== $this->configuration['account_id']
            || ! empty($self['bot']) || empty($self['username'])
            || hash_equals($this->configuration['protected_username_hash'], hash('sha256', strtolower($self['username'])))) {
            throw new RuntimeException('Refusing to restart an unverified QA IPC session.');
        }
        $this->api->restart();
        // The library reconnects the IPC client when the dedicated server exits.
        delay(1);
        $fresh = async(fn () => $this->api->fullGetSelf())->await(new TimeoutCancellation(45));
        if (! is_array($fresh) || ($fresh['id'] ?? null) !== $this->configuration['account_id']
            || $this->api->getSettings()->getConnection()->getProxies() !== $connection->getProxies()
            || $this->api->getSettings()->getConnection()->getProtocol() !== $connection->getProtocol()
            || $this->api->getSettings()->getConnection()->getMaxMediaSocketCount() !== $connection->getMaxMediaSocketCount()
            || $this->api->getSettings()->getConnection()->getRetry()) {
            throw new RuntimeException('Fresh QA transport verification failed.');
        }
    }

    public static function networkSettings(int $port, string $framing = 'abridged', int $mediaSocketLimit = 1): Connection
    {
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('QA SOCKS5 proxy port is invalid.');
        }

        self::mediaSocketLimit((string) $mediaSocketLimit);
        $protocol = match ($framing) {
            'abridged' => AbridgedStream::class,
            'intermediate' => IntermediateStream::class,
            default => throw new RuntimeException('Invalid QA MTProto framing.'),
        };

        return (new Connection)->setTimeout(5)->setRetry(false)->setIpv6(false)
            ->setMaxMediaSocketCount($mediaSocketLimit)->setProtocol($protocol)
            ->addProxy(SocksProxy::class, ['address' => '127.0.0.1', 'port' => $port]);
    }

    public static function mediaSocketLimit(string|false $requested): int
    {
        if ($requested === false || $requested === '') {
            return 1;
        }
        if (! in_array($requested, ['1', '2', '4', '8'], true)) {
            throw new RuntimeException('Invalid QA media socket limit.');
        }

        return (int) $requested;
    }

    public static function comparisonProxyPort(string|false $requested, int $configured): ?int
    {
        if ($requested === false || $requested === '') {
            return null;
        }
        if (! preg_match('/^[1-9][0-9]{0,4}$/D', $requested)
            || (int) $requested > 65535 || (int) $requested === $configured) {
            throw new RuntimeException('Comparison requires a different, valid, explicitly authorized local SOCKS5 port.');
        }

        return (int) $requested;
    }

    private static function assertProxyAvailable(int $port): void
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 3);
        if (! is_resource($socket)) {
            throw new RuntimeException('QA SOCKS5 proxy is not listening. Start your local proxy and retry.');
        }
        try {
            stream_set_timeout($socket, 3);
            // SOCKS5, one authentication method, no authentication.
            if (fwrite($socket, "\x05\x01\x00") !== 3 || fread($socket, 2) !== "\x05\x00") {
                throw new RuntimeException('QA SOCKS5 proxy did not accept the no-authentication handshake.');
            }
        } finally {
            fclose($socket);
        }
    }

    /** Discover only two deliberately named private, single-member QA channels. */
    public function discover(): void
    {
        $matches = array_fill_keys(array_keys(self::TITLES), []);
        foreach ($this->api->getDialogIds() as $id) {
            if (! DialogId::isSupergroupOrChannel($id)) {
                continue;
            }
            $info = $this->api->getInfo($id);
            $role = array_search($info['Chat']['title'] ?? null, self::TITLES, true);
            if ($role !== false) {
                $matches[$role][] = $id;
            }
        }
        foreach ($matches as $role => $ids) {
            if (count($ids) !== 1) {
                throw new RuntimeException('Create exactly one private channel for each required QA title.');
            }
            $this->assertDestination($ids[0], $role);
        }
        $this->configuration['chats'] = array_map(fn (array $ids): int => $ids[0], $matches);
        $this->writeConfig($this->configuration);
    }

    /** @return array{sender: int, recipient: int} */
    public function destinations(): array
    {
        $chats = $this->configuration['chats'] ?? [];
        if (array_keys($chats) !== array_keys(self::TITLES) || $chats['sender'] === $chats['recipient']) {
            throw new RuntimeException('Two independent QA channels are required.');
        }
        foreach ($chats as $role => $id) {
            if (! is_int($id)) {
                throw new RuntimeException('Invalid QA destination.');
            }
            $this->assertDestination($id, $role);
        }

        return $chats;
    }

    private function assertDestination(int $id, string $role): void
    {
        if (! DialogId::isSupergroupOrChannel($id)) {
            throw new RuntimeException('QA requires private channels.');
        }
        // MadelineProto disallows direct channels.getFullChannel calls.
        // Refresh both peer caches before checking the actual destination.
        $this->api->refreshPeerCache($id);
        $this->api->refreshFullPeerCache($id);
        $result = $this->api->getFullInfo($id);
        self::assertChannel($id, $role, $result['Chat'] ?? [], $result['full'] ?? []);
        // Refuse to send into a channel with previous content. Creation service
        // messages are harmless; an unknown previous send requires manual review.
        $history = $this->api->messages->getHistory(peer: $id, limit: 1, floodWaitLimit: 5);
        if (! is_array($history['messages'] ?? null) || (int) ($history['count'] ?? count($history['messages'])) > count($history['messages'])) {
            throw new RuntimeException('QA channel is not empty. Review existing messages manually.');
        }
        foreach ($history['messages'] as $message) {
            if (($message['_'] ?? '') !== 'messageService') {
                throw new RuntimeException('QA channel is not empty. Review existing messages manually.');
            }
        }
    }

    public static function assertChannel(int $id, string $role, array $chat, array $full): void
    {
        if (! isset(self::TITLES[$role]) || self::channelId($chat['id'] ?? null) !== $id
            || ($chat['_'] ?? '') !== 'channel' || ($chat['title'] ?? null) !== self::TITLES[$role]
            || empty($chat['creator']) || empty($chat['broadcast']) || ! empty($chat['megagroup'])
            || ! empty($chat['left']) || ! empty($chat['username']) || ! empty($chat['usernames'])
            || ($full['participants_count'] ?? null) !== 1 || ! empty($full['linked_chat_id'])) {
            throw new RuntimeException('QA destination must be a dedicated private channel owned solely by the QA user.');
        }
    }

    public static function channelId(mixed $id): ?int
    {
        if (! is_int($id)) {
            return null;
        }
        if ($id > 0) {
            return DialogId::fromSupergroupOrChannelId($id);
        }

        return DialogId::isSupergroupOrChannel($id) ? $id : null;
    }

    public function upload(callable $read, int $size, string $mime, string $name, callable $progress): array
    {
        // Exercise the same cancellable IPC payload transport as personal uploads.
        $workspace = QaMtprotoRuntime::workspaceFixture($size, $mime, $name);
        $playlist = QaMtprotoRuntime::playlistFixture($size, $mime, $name);
        if (! $workspace && ! $playlist && ($size < 80 || $size > QaMtprotoRuntime::MAX_FIXTURE_BYTES || $mime !== 'application/octet-stream')) {
            throw new RuntimeException('QA upload must contain a bounded authorized fixture.');
        }
        $bytes = $read(0, $size);
        if (! is_string($bytes) || strlen($bytes) !== $size || ($playlist ? $bytes !== QaMtprotoRuntime::playlistBytes() : ($workspace ? $bytes !== QaMtprotoRuntime::WORKSPACE_BYTES : substr($bytes, 0, 8) !== 'ROXIF001'))) {
            throw new RuntimeException('QA upload fixture bytes are invalid.');
        }
        $interrupt = $this->faultRelay !== null && $this->interruptDirection === 'upload' && ! $this->interruptionRecovered;
        if ($interrupt) {
            if ($this->faultRelay->wasCut()) {
                $this->faultRelay->awaitBlackoutEnd();
            } else {
                $this->faultRelay->arm();
            }
        }
        $deadline = new MadelineProtoTransferDeadline($this->attemptSeconds);
        $start = hrtime(true);
        $acknowledged = 0.0;
        fwrite(STDERR, "QA upload bytes=$size budget={$this->attemptSeconds}s\n");
        try {
            $result = MadelineProtoIpcTransfer::forApi($this->api)->upload(
                static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
                $size, $mime, $name, static function (float $percent) use ($progress, $start, &$acknowledged): void {
                    if ($percent > $acknowledged) {
                        $acknowledged = $percent;
                        $elapsed = round((hrtime(true) - $start) / 1e9, 1);
                        fwrite(STDERR, 'QA upload Telegram-confirmed progress='.round($percent, 1)."% elapsed={$elapsed}s\n");
                    }
                    $progress($percent);
                }, $deadline,
            );
        } finally {
            $elapsed = round((hrtime(true) - $start) / 1e9, 1);
            fwrite(STDERR, 'QA upload attempt ended confirmed='.round($acknowledged, 1)."% elapsed={$elapsed}s\n");
        }
        if ($interrupt) {
            $this->faultRelay->assertRecovered();
            $this->interruptionRecovered = true;
        }
        $progress(100.0);

        return $result;
    }

    public function send(array $arguments): array
    {
        return $this->api->messages->sendMedia(...$arguments, floodWaitLimit: 5);
    }

    public function edit(int $chat, int $id, string $caption): void
    {
        $this->api->messages->editMessage(peer: $chat, id: $id, message: $caption, entities: [], no_webpage: true, floodWaitLimit: 5);
    }

    public function messages(int $chat, array $ids): array
    {
        return $this->api->channels->getMessages(channel: $chat, id: $ids, floodWaitLimit: 5);
    }

    public function download(array $media, string $path): void
    {
        if ($this->faultRelay !== null && $this->interruptDirection === 'download' && ! $this->interruptionRecovered) {
            if ($this->faultRelay->wasCut()) {
                $this->faultRelay->awaitBlackoutEnd();
            } else {
                $this->faultRelay->arm();
            }
            MadelineProtoIpcTransfer::forApi($this->api)->download($media, $path, new MadelineProtoTransferDeadline($this->attemptSeconds));
            $this->faultRelay->assertRecovered();
            $this->interruptionRecovered = true;

            return;
        }
        MadelineProtoIpcTransfer::forApi($this->api)->download($media, $path, new MadelineProtoTransferDeadline($this->attemptSeconds));
    }

    /** QA-only actual remote range RPC through the dedicated IPC session. End is exclusive. */
    public function downloadRange(array $media, int $start, int $end): string
    {
        if (getenv('ROXI_QA_DIRECT_STREAM') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('APP_ENV') !== 'testing' || $start < 0 || $end <= $start
            || $end - $start > QaMtprotoRuntime::MAX_FIXTURE_BYTES
            || ! $this->api->isIpc() || $this->api->getSessionName() !== $this->root.'/session') {
            throw new RuntimeException('Unexpected direct range QA request.');
        }
        $client = Client::giveInstanceBySession($this->api->getSessionName());
        if (! $client instanceof Client) {
            throw new RuntimeException('Missing dedicated QA IPC client.');
        }
        $bytes = '';
        $read = static function (string $chunk, int $offset) use (&$bytes, $start, $end): int {
            if ($offset !== $start + strlen($bytes) || strlen($chunk) > $end - $offset) {
                throw new RuntimeException('Unexpected QA remote range bytes.');
            }
            $bytes .= $chunk;

            return strlen($chunk);
        };
        $deadline = new MadelineProtoTransferDeadline($this->attemptSeconds);
        $parameters = [$media, &$read, null, false, $start, $end, 512 * 1024, $deadline];
        $wrapper = Wrapper::create($parameters, $client->getSession(), $client->getLogger());
        $wrapper->wrap($read, false);
        async(fn () => $client->__call('downloadToCallable', $wrapper))->ignore()
            ->await(new TimeoutCancellation($deadline->remainingSeconds() + 5));
        $deadline->throwIfRequested();
        if (strlen($bytes) !== $end - $start) {
            throw new RuntimeException('Incomplete QA remote range.');
        }
        fwrite(STDERR, "QA real Telegram range: offset={$start}, bytes=".strlen($bytes)."\n");

        return $bytes;
    }

    /** Stream only the allowlisted remote fixture, keeping the IPC future until it settles. */
    public function downloadRangeStream(array $media, int $start, int $end, WritableStream $sink, Cancellation $cancellation): string
    {
        if (getenv('ROXI_QA_BRIDGE_CANCEL') !== '1' || getenv('ROXI_QA_DIRECT_STREAM') !== '1'
            || getenv('ROXI_QA_TRANSPORT') !== 'live' || getenv('APP_ENV') !== 'testing'
            || $start < 0 || $end <= $start || $end - $start > QaMtprotoRuntime::MAX_FIXTURE_BYTES
            || ! $this->api->isIpc() || $this->api->getSessionName() !== $this->root.'/session') {
            throw new RuntimeException('Unexpected live bridge stream fixture.');
        }
        $client = Client::giveInstanceBySession($this->api->getSessionName());
        if (! $client instanceof Client) {
            throw new RuntimeException('Missing dedicated QA IPC client.');
        }
        $received = 0;
        $callbackCancelled = false;
        $deadline = new MadelineProtoTransferDeadline($this->attemptSeconds);
        $cancel = new CompositeCancellation($cancellation, $deadline);
        $read = static function (string $chunk, int $offset) use ($sink, $cancel, $cancellation, &$callbackCancelled, &$received, $start, $end): int {
            try {
                $cancel->throwIfRequested();
                if ($offset !== $start + $received || strlen($chunk) > $end - $offset) {
                    throw new RuntimeException('Unexpected stream range bytes.');
                }
                $sink->write($chunk);
                $received += strlen($chunk);
                // Controlled callback pacing, not a network throughput benchmark.
                // Make the first verified block observable before the next RPC.
                if ($received < $end - $start) {
                    delay(1, cancellation: $cancel);
                }

                return strlen($chunk);
            } catch (\Throwable $error) {
                $callbackCancelled = $cancellation->isRequested();
                throw $error;
            }
        };
        $parameters = [$media, &$read, null, false, $start, $end, 512 * 1024, $deadline];
        $wrapper = Wrapper::create($parameters, $client->getSession(), $client->getLogger());
        $wrapper->wrap($read, false);
        try {
            // Do not cancel the local await: the remote RPC must acknowledge
            // cancellation or the test cannot assert that its work settled.
            async(fn () => $client->__call('downloadToCallable', $wrapper))
                ->await(new TimeoutCancellation($this->attemptSeconds + 10));
            if ($received !== $end - $start) {
                throw new RuntimeException('Remote stream ended incomplete.');
            }
            fwrite(STDERR, "QA live stream RPC completed bytes={$received}\n");

            return 'completed';
        } catch (\Throwable $error) {
            if (! $callbackCancelled || ! $cancellation->isRequested() || $received === 0 || $received >= $end - $start
                || $error instanceof CancelledException && $error->getPrevious() instanceof TimeoutException) {
                throw $error;
            }
            // The awaited IPC call returned an exception from the remote side,
            // not merely cancellation of the local response read.
            fwrite(STDERR, "QA live stream RPC cancelled bytes={$received} of ".($end - $start)."\n");

            return 'cancelled';
        }
    }

    /** Diagnostic only: the pinned QA proxy, never a production profile. */
    public function probeNetwork(string $phase): void
    {
        if (getenv('ROXI_QA_TRANSPORT') !== 'live' || getenv('ROXI_QA_PIPELINE') !== '8'
            || ! isset($this->configuration['proxy_port'])
            || ! in_array($phase, ['before', 'stall', 'failure'], true)) {
            return;
        }
        try {
            $configured = $this->configuration['proxy_port'];
            $port = self::comparisonProxyPort(getenv('ROXI_QA_COMPARE_PROXY_PORT'), $configured) ?? $configured;
            $result = (new ProbeTelegramProxy(new TelegramProxyProbeTransport))
                ->handleConfig(['type' => 'socks5', 'host' => '127.0.0.1', 'port' => $port], true);
            fwrite(STDERR, 'QA NETWORK PROBE '.$phase.' '.json_encode(['observed_at' => gmdate(DATE_ATOM), ...$result], JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (\Throwable) {
            fwrite(STDERR, 'QA NETWORK PROBE '.$phase.' unavailable'.PHP_EOL);
        }
    }

    /** Only the explicitly selected disposable-account Saved Messages fixture. */
    public function personalApi(): API
    {
        $self = $this->api->getSelf();
        if (getenv('ROXI_QA_TRANSPORT') !== 'live' || ! in_array(getenv('ROXI_QA_PERSONAL'), ['1', 'cleanup'], true)
            || $this->api->getSessionName() !== $this->root.'/session' || ! $this->api->isIpc()
            || ! is_array($self) || ($self['id'] ?? null) !== $this->configuration['account_id']
            || ! empty($self['bot']) || empty($self['username'])
            || hash_equals($this->configuration['protected_username_hash'], hash('sha256', strtolower($self['username'])))) {
            throw new RuntimeException('Refusing to expose a non-dedicated personal QA session.');
        }

        return $this->api;
    }

    /** Restart only the pinned QA IPC daemon for the explicit part-resume fixture. */
    public function restartPipelineIpc(): void
    {
        if (! in_array(getenv('ROXI_QA_PIPELINE'), ['3', '6', '9'], true)) {
            throw new RuntimeException('Explicit pipeline restart fixture required.');
        }
        $this->personalApi();
        $connection = $this->api->getSettings()->getConnection();
        $this->refreshQaTransport($connection);
    }

    /** QA operator action: stop only the authenticated, dedicated IPC daemon. */
    public function stopDedicatedPipelineDaemon(): void
    {
        if (getenv('ROXI_QA_TUS_LIVE_RECOVERY') !== '1' || getenv('ROXI_QA_REAL_SERVICES') !== '1') {
            throw new RuntimeException('Explicit real-service recovery fixture required.');
        }
        ProductionLikeIsolation::verify();
        $api = $this->personalApi();
        $name = $api->getSessionName();
        $client = Client::giveInstanceBySession($name);
        if (! $client instanceof Client
            || PersonalSessionFence::daemonStopped($name)) {
            throw new RuntimeException('Expected the dedicated running IPC daemon.');
        }
        async($client->stopIpcServer(...))->await(new TimeoutCancellation(30));
        $until = hrtime(true) + 60_000_000_000;
        while (! PersonalSessionFence::daemonStopped($name)) {
            if (hrtime(true) >= $until) {
                throw new RuntimeException('Could not prove dedicated IPC shutdown.');
            }
            delay(0.25);
        }
        fwrite(STDERR, "QA dedicated IPC shutdown verified by the actual vendor lock.\n");
    }

    /** Switch a drained, unfinished upload from the isolated relay to its authorized upstream. */
    public function switchPipelineRoute(): void
    {
        if (getenv('ROXI_QA_ROUTE_CHANGE') !== '1' || getenv('ROXI_QA_PIPELINE') !== '5'
            || $this->faultRelay === null || $this->originalConnection === null) {
            throw new RuntimeException('Explicit pipeline route-change QA required.');
        }
        $this->faultRelay->assertTraffic();
        $this->restoreTransport();
        fwrite(STDERR, "QA switched actual SOCKS5 endpoint; original authorized route verified.\n");
    }

    public function armPersonalFault(): void
    {
        $this->personalApi();
        if ($this->faultRelay === null) {
            throw new RuntimeException('Personal QA requires the isolated fault relay.');
        }
        $this->faultRelay->arm();
    }

    public function confirmPersonalRecovery(): void
    {
        $this->personalApi();
        if ($this->faultRelay === null) {
            throw new RuntimeException('Personal QA requires the isolated fault relay.');
        }
        $this->faultRelay->assertRecovered();
        $this->interruptionRecovered = true;
    }

    public function interruptionCount(): int
    {
        return $this->faultRelay?->cutCount() ?? 0;
    }

    public function interruptionObserved(): bool
    {
        return $this->faultRelay?->wasCut() ?? false;
    }

    public function interruptionRecovered(): bool
    {
        return $this->interruptionRecovered;
    }

    public function restoreTransport(): void
    {
        if ($this->faultRelay === null && $this->originalConnection === null) {
            return;
        }
        try {
            if (isset($this->api) && $this->originalConnection !== null) {
                $this->api->updateSettings($this->originalConnection);
                $this->refreshQaTransport($this->originalConnection);
                fwrite(STDERR, "QA original transport restored.\n");
                $this->originalConnection = null;
            }
        } finally {
            $this->faultRelay?->close();
        }
    }

    public function delete(int $chat, array $ids): void
    {
        $this->api->channels->deleteMessages(channel: $chat, id: $ids, floodWaitLimit: 5);
    }

    private function writeConfig(array $configuration): void
    {
        $path = $this->root.'/'.self::CONFIG;
        $temporary = tempnam($this->root, 'config-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot write private QA configuration.');
        }
        try {
            chmod($temporary, 0600);
            if (file_put_contents($temporary, json_encode($configuration, JSON_THROW_ON_ERROR)) === false || ! rename($temporary, $path)) {
                throw new RuntimeException('Cannot save QA configuration.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
