<?php

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Contracts\PersonalTelegramSessionClient;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\MadelineProtoFactory;
use App\Domains\Telegram\Runtime\MadelineProtoIpcTransfer;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoPersonalTelegramSessionClient;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TrackedPersonalMusicStream;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\Database\Memory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use Tests\Live\ProductionLikeIsolation;
use Tests\Live\QaConcurrentMusicRange;
use Tests\Live\QaLivePublicationJournal;
use Tests\Live\QaMtprotoSession;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
$publication = getenv('ROXI_QA_TUS_LIVE_PUBLICATION') === '1';
if (getenv('ROXI_QA_TUS_LIVE_RECOVERY') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live'
    || (getenv('ROXI_QA_TUS_PUBLICATION') === '1') !== $publication) {
    throw new RuntimeException('Explicit isolated live part recovery required.');
}
$lock = new WorkerLock('qa-tus-recovery', 5);
if (! $lock->acquire()) {
    exit(3);
}
RoxiEventHandler::$lock = $lock;
$heartbeat = EventLoop::repeat(1, static function () use ($lock): void {
    if (! $lock->refresh()) {
        throw new RuntimeException('Fixture ownership lost.');
    }
});
$resume = in_array('--resume', $argv, true);
$dirty = getenv('ROXI_QA_TUS_DIRTY_RECOVERY') === '1';
$music = getenv('ROXI_QA_TUS_CONCURRENT_MUSIC') === '1';
$automatic = getenv('ROXI_QA_TUS_AUTO_DIRTY_RECOVERY') === '1';
try {
    $state = getenv('ROXI_QA_SESSION_ROOT');
    QaMtprotoSession::assertPrivateDirectory($state);
    $name = $state.'/session';
    $upload = ResumableUpload::query()->sole();
    $journal = new QaLivePublicationJournal($state);
    if ($publication && $resume) {
        $journal->load($upload);
    } elseif (file_exists($state.'/pending.json')) {
        throw new RuntimeException('Prior QA cleanup unresolved.');
    }
    $connection = TelegramConnection::query()->findOrFail($upload->telegram_connection_id);
    $handoff = getenv('ROXI_QA_TUS_PROXY_HANDOFF') === '1';
    $qaGuard = null;
    if ($handoff) {
        $qaGuard = new QaMtprotoSession($state);
        $ports = json_decode(file_get_contents($root.'/handoff-relays.json'), true, flags: JSON_THROW_ON_ERROR);
        $fallback = TelegramProxy::factory()->create(['host' => '127.0.0.1', 'port' => $ports['fallback']]);
        $primary = TelegramProxy::factory()->create(['host' => '127.0.0.1', 'port' => $ports['primary'], 'fallback_proxy_id' => $fallback->id]);
        $connection->update(['telegram_proxy_id' => $primary->id]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        TelegramWorkerSettings::query()->forceCreate(['id' => 1, 'resource_mode' => 'adaptive']);
    }

    $factory = new class($name, (int) $connection->chat_id, $handoff) extends MadelineProtoFactory
    {
        private ?QaMtprotoSession $qa = null;

        public function __construct(private readonly string $allowed, private readonly int $self, private readonly bool $handoff) {}

        public function makePersonal(array $config, string $session): API
        {
            if ($session !== $this->allowed || file_get_contents($session.'.roxi-activity') !== "active\n") {
                throw new RuntimeException('Expected fenced QA session.');
            }
            if ($this->handoff) {
                if (! PersonalSessionFence::daemonStopped($session)) {
                    throw new RuntimeException('Handoff factory requires stopped daemon.');
                }
                $api = new API($session, $this->buildPersonal($config, $session));
                $self = $api->getSelf();
                $qa = json_decode(file_get_contents(dirname($session).'/config.json'), true, flags: JSON_THROW_ON_ERROR);
                if (! $api->isIpc() || $api->getSessionName() !== $session || $api->getAuthorization() !== API::LOGGED_IN
                    || ($self['id'] ?? null) !== $this->self || ($self['bot'] ?? false) || empty($self['username'])
                    || hash_equals($qa['protected_username_hash'], hash('sha256', strtolower($self['username'])))) {
                    throw new RuntimeException('Unexpected dedicated QA IPC identity.');
                }

                return $api;
            }
            // No connection or RPC before the real fence has acquired ownership.
            $qa = new QaMtprotoSession(dirname($session));
            $qa->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
            $api = $qa->personalApi();
            if ($api->getSessionName() !== $session || (int) $api->getSelf()['id'] !== $this->self) {
                throw new RuntimeException('QA identity or physical session mismatch.');
            }
            $this->qa = $qa;

            return $api;
        }

        public function buildPersonal(array $config, string $session): Settings
        {
            if ($session !== $this->allowed) {
                throw new RuntimeException('Unexpected QA session.');
            }
            $qa = json_decode(file_get_contents(dirname($session).'/config.json'), true, flags: JSON_THROW_ON_ERROR);
            if ($qa['account_id'] !== $this->self || ! hash_equals($qa['protected_username_hash'], getenv('ROXI_QA_PROTECTED_USERNAME_HASH'))) {
                throw new RuntimeException('Unexpected QA identity.');
            }

            if ($this->handoff) {
                $ports = json_decode(file_get_contents(ProductionLikeIsolation::root().'/handoff-relays.json'), true, flags: JSON_THROW_ON_ERROR);
                $proxy = $config['proxy_config'] ?? [];
                if (($proxy['type'] ?? null) !== 'socks5' || ($proxy['host'] ?? null) !== '127.0.0.1'
                    || ! in_array($proxy['port'] ?? null, $ports, true)) {
                    throw new RuntimeException('Unapproved handoff relay.');
                }
                $settings = (new Settings)->setConnection(QaMtprotoSession::networkSettings($proxy['port']));
                $settings->getAppInfo()->setApiId($qa['app_id'])->setApiHash($qa['api_hash'])->setShowPrompt(false)->setDeviceModel('RoxiFile isolated handoff QA');
                $settings->setDb(new Memory);
                $settings->getLogger()->setType(Logger::FILE_LOGGER)->setExtra(dirname($session).'/madeline-qa.log')->setLevel(Logger::NOTICE);
                $settings->getRpc()->setFloodTimeout(5)->setRpcDropTimeout(120);
                $settings->getFiles()->setUploadParallelChunks(1)->setDownloadParallelChunks(1);

                return $settings;
            }

            return (new Settings)->setConnection(QaMtprotoSession::networkSettings($qa['proxy_port']));
        }

        public function stopDirtyPersonal(array $config, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, callable $assertOwnership): void
        {
            parent::stopDirtyPersonal($config, $session, $expectedSelf, $deadline, $assertOwnership);
            touch(ProductionLikeIsolation::root().'/automatic-dirty-recovered');
        }

        public function assertPersonalStopped(string $session): void
        {
            parent::assertPersonalStopped($session);
            if ($this->handoff) {
                touch(ProductionLikeIsolation::root().'/verified-handoff-stop');
            }
        }

        public function verifyPersonalHandoff(API $api, array $config, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
        {
            parent::verifyPersonalHandoff($api, $config, $session, $expectedSelf, $deadline, $activity, $assertOwnership);
            if ($this->handoff) {
                touch(ProductionLikeIsolation::root().'/verified-handoff-start');
            }
        }

        public function qa(): QaMtprotoSession
        {
            return $this->qa ?? throw new RuntimeException('QA session has not been opened.');
        }
    };
    $client = new MadelineProtoPersonalTelegramSessionClient($factory);
    $manager = new class($client, $connection->account, $name) extends PersonalTelegramRuntimeManager
    {
        public function __construct(PersonalTelegramSessionClient $client, private readonly TelegramAccount $allowed, private readonly string $name)
        {
            parent::__construct($client);
        }

        public function sessionNameFor(TelegramAccount $account): string
        {
            if ($account->getKey() !== $this->allowed->getKey() || $account->user_id !== $this->allowed->user_id
                || $account->is_system || $account->user_id === null) {
                throw new RuntimeException('Unexpected QA account.');
            }

            return $this->name;
        }
    };
    $app->instance(PersonalTelegramSessionClient::class, $client);
    $app->instance(PersonalTelegramRuntimeManager::class, $manager);
    $transport = new class(app(RoxiRuntime::class), $manager, $root, $name, $resume, $dirty, $publication, $journal) extends MadelineProtoPartTransport
    {
        private ?array $lastAck = null;

        public function __construct(RoxiRuntime $runtime, PersonalTelegramRuntimeManager $personal, private readonly string $root,
            private readonly string $name, private readonly bool $resume, private readonly bool $dirty, private readonly bool $publication, private readonly QaLivePublicationJournal $journal)
        {
            parent::__construct($runtime, $personal);
        }

        public function publication(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
        {
            if (! $this->publication) {
                throw new RuntimeException('Unexpected live publication.');
            }

            return parent::publication($connection, function ($self, $dc, $route, $rpc) use ($operation, $deadline) {
                return $operation($self, $dc, $route, function ($method, $args, $target) use ($rpc, $deadline) {
                    if ($this->resume && in_array($method, ['messages.uploadMedia', 'messages.sendMedia'], true)) {
                        throw new RuntimeException('Refusing to resend uncertain publication.');
                    }
                    if ($method === 'messages.sendMedia') {
                        $row = ResumableUpload::query()->sole();
                        try {
                            $this->journal->prepare($row, $args);
                        } catch (Throwable $exception) {
                            touch($this->root.'/publication-journal-rejected');
                            throw $exception;
                        }
                    }
                    $log = fopen($this->root.'/publication-calls.jsonl', 'ab');
                    $entry = json_encode(['method' => $method, 'pid' => getmypid(), 'at' => microtime(true)], JSON_THROW_ON_ERROR).PHP_EOL;
                    if ($log === false || fwrite($log, $entry) !== strlen($entry) || ! fflush($log) || ! fsync($log)) {
                        throw new RuntimeException('Publication call journal failed.');
                    }
                    fclose($log);
                    if ($method !== 'messages.sendMedia') {
                        return $rpc($method, $args, $target);
                    }
                    $response = $rpc($method, $args, $target);
                    $this->journal->capture($row, $response);
                    if (file_get_contents($this->name.'.roxi-activity') !== "active\n" || PersonalSessionFence::daemonStopped($this->name)) {
                        throw new RuntimeException('Expected dirty live IPC marker.');
                    }
                    touch($this->root.'/remote-published-before-ack');
                    \Amp\delay(9, cancellation: $deadline);
                    throw new RuntimeException('Publication crash injection missed.');
                });
            }, $deadline);
        }

        public function sendWindow(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
        {
            if (getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') !== '1' || ! $this->dirty || $this->publication) {
                throw new RuntimeException('Unexpected parallel live recovery window.');
            }

            return parent::sendWindow($connection, function ($self, $dc, $route, $rpc, $activity = null) use ($operation, $deadline) {
                $adaptive = getenv('ROXI_QA_TUS_ADAPTIVE_RECOVERY') === '1';
                if ($adaptive && (! $activity instanceof PersonalSessionActivity
                    || ! config('resumable-upload.music_aware_adaptive_enabled')
                    || ! config('resumable-upload.music_latency_adaptive_enabled')
                    || ! config('resumable-upload.music_resilient_adaptive_enabled'))) {
                    throw new RuntimeException('Expected actual V3 admission on a tracked personal session.');
                }
                $pressure = $activity?->musicPressure() ?? false;
                $cap = $activity?->musicWidthCap() ?? 1;

                return $operation($self, $dc, $route, function ($method, $args, $target) use ($rpc, $deadline, $adaptive, $pressure, $cap) {
                    $index = $args['file_part'];
                    $started = hrtime(true);
                    if ($adaptive && ! $this->resume && $index === 1) {
                        $row = ResumableUpload::query()->sole();
                        $admitted = DB::table('resumable_upload_parts')->where('upload_id', $row->id)
                            ->where('generation', $row->telegram_generation)->count();
                        if ($admitted < 1 || $admitted > 2 || ($pressure && $admitted > $cap)
                            || (getenv('ROXI_QA_TUS_CONCURRENT_MUSIC') === '1' && ! $pressure)) {
                            throw new RuntimeException('Invalid adaptive music admission.');
                        }
                        file_put_contents($this->root.'/adaptive-admission.json', json_encode([
                            'policy_version' => 3, 'admitted' => $admitted, 'music_pressure' => $pressure, 'cap' => $cap,
                        ], JSON_THROW_ON_ERROR), LOCK_EX);
                    }
                    if (! $this->resume && $index > 0 && getenv('ROXI_QA_TUS_CONCURRENT_MUSIC') === '1') {
                        touch($this->root.'/music-part-'.$index.'-dispatched');
                    }
                    $result = $rpc($method, $args, $target);
                    if ($result !== true) {
                        return false;
                    }
                    $record = ['id' => (string) $args['file_id'], 'part' => $index,
                        'digest' => hash('sha256', $args['bytes']), 'pid' => getmypid(),
                        'started_ns' => $started, 'accepted_ns' => hrtime(true)];
                    $line = json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL;
                    $file = fopen($this->root.'/remote-calls.jsonl', 'ab');
                    if ($file === false || ! flock($file, LOCK_EX) || fwrite($file, $line) !== strlen($line)
                        || ! fflush($file) || ! fsync($file)) {
                        throw new RuntimeException('Parallel QA ACK journal failed.');
                    }
                    fclose($file);
                    if (! $this->resume && $index === 1) {
                        // Hold the real ACK of part 1 before returning it to
                        // the coordinator; part 2 must commit independently.
                        do {
                            $deadline->throwIfRequested();
                            $row = ResumableUpload::query()->sole();
                            $laterAck = DB::table('resumable_upload_parts')
                                ->where('upload_id', $row->id)->where('generation', $row->telegram_generation)
                                ->where('part_index', 2)->where('acknowledged', true)->exists();
                            $musicMeasured = getenv('ROXI_QA_TUS_CONCURRENT_MUSIC') !== '1'
                                || is_file($this->root.'/music-range-mixed.json');
                            $browserMeasured = getenv('ROXI_QA_TUS_BROWSER_MUSIC') !== '1'
                                || is_file($this->root.'/browser-mixed-playing');
                            $single = $adaptive && (json_decode(file_get_contents($this->root.'/adaptive-admission.json'), true, flags: JSON_THROW_ON_ERROR)['admitted'] === 1);
                            if (($laterAck || $single) && $musicMeasured && $browserMeasured) {
                                break;
                            }
                            \Amp\delay(0.02, cancellation: $deadline);
                        } while (true);
                        $this->crashBarrier($record, $deadline, "active\n");
                    }

                    return true;
                }, $activity);
            }, $deadline);
        }

        public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
        {
            $this->lastAck = null;
            $ok = parent::send($connection, $prepare, $deadline);
            if ($ok && ! $this->dirty && $this->lastAck !== null) {
                // In clean mode the session activity has already returned.
                $this->crashBarrier($this->lastAck, $deadline, "clean\n");
            }

            return $ok;
        }

        public function sendViaApi(API $api, callable $prepare, MadelineProtoTransferDeadline $deadline, ?int $expectedSelf,
            bool $publication = false, ?PersonalSessionActivity $activity = null, ?TelegramConnection $connection = null): bool
        {
            if ($api->getSessionName() !== $this->name || $activity === null || ! $activity->isFenced()) {
                throw new RuntimeException('Expected real fenced IPC session.');
            }
            if ($publication) {
                return parent::sendViaApi($api, $prepare, $deadline, $expectedSelf, true, $activity, $connection);
            }
            $record = null;
            $ok = parent::sendViaApi($api, function (...$args) use ($prepare, &$record) {
                $request = $prepare(...$args);
                $part = $request['args'];
                $record = ['id' => (string) $part['file_id'], 'part' => $part['file_part'], 'digest' => hash('sha256', $part['bytes']), 'pid' => getmypid()];

                return $request;
            }, $deadline, $expectedSelf, false, $activity, $connection);
            if (! $ok || $record === null) {
                return false;
            }
            $file = fopen($this->root.'/remote-calls.jsonl', 'ab');
            if ($file === false || fwrite($file, json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL) === false || ! fflush($file) || ! fsync($file)) {
                throw new RuntimeException('QA ACK journal failed.');
            }
            fclose($file);
            $this->lastAck = $record;
            if ($this->dirty) {
                // Kill before the outer activity release; the durable marker
                // remains active even though the fixture observed a remote ACK.
                $this->crashBarrier($record, $deadline, "active\n");
            }

            return true;
        }

        private function crashBarrier(array $record, MadelineProtoTransferDeadline $deadline, string $expected): void
        {
            if (getenv('ROXI_QA_TUS_PROXY_HANDOFF') === '1' || $this->publication || $record['part'] !== 1 || $this->resume) {
                return;
            }
            if (file_get_contents($this->name.'.roxi-activity') !== $expected
                || PersonalSessionFence::daemonStopped($this->name)) {
                throw new RuntimeException('Expected active vendor lock and matching session marker.');
            }
            touch($this->root.'/remote-accepted-before-ack');
            \Amp\delay(9, cancellation: $deadline);
            throw new RuntimeException('Crash injection missed.');
        }
    };
    $app->instance(MadelineProtoPartTransport::class, $transport);
    $app->forgetInstance(TelegramQueueConsumer::class);
    $consumer = app(TelegramQueueConsumer::class);
    $tick = EventLoop::repeat(0.05, static function () use ($consumer, $root, $dirty, $resume, $automatic): void {
        if (getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') === '1' && ! $resume
            && is_file($root.'/parallel-window-held') && ! is_file($root.'/parallel-window-ready')) {
            return;
        }
        if ($dirty && ! $automatic && $resume && is_file($root.'/dirty-worker-paused') && ! is_file($root.'/dirty-daemon-stopped')) {
            return;
        }
        $consumer->tick();
    });
    $browserServer = null;
    if (getenv('ROXI_QA_TUS_BROWSER_MUSIC') === '1') {
        $port = filter_var(getenv($resume ? 'ROXI_QA_MUSIC_REPLACEMENT_PORT' : 'ROXI_QA_MUSIC_PORT'), FILTER_VALIDATE_INT);
        $token = getenv('ROXI_QA_MUSIC_TOKEN');
        if (! $port || ! is_string($token) || strlen($token) !== 48) {
            throw new RuntimeException('Invalid isolated browser bridge.');
        }
        $browserServer = SocketHttpServer::createForDirectAccess(new NullLogger, enableCompression: false);
        $browserServer->expose('127.0.0.1:'.$port);
        $browserServer->start(new ClosureRequestHandler(
            static function (Request $request) use ($manager, $connection, $root, $token): Response {
                if ($request->getUri()->getPath() !== '/'.$token || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
                    return new Response(404);
                }
                if (! is_file($root.'/qa-audio-media.serialized')) {
                    return new Response(503);
                }
                try {
                    $media = unserialize(file_get_contents($root.'/qa-audio-media.serialized'), ['allowed_classes' => false]);
                    $size = filesize($root.'/qa-audio.wav');
                    $response = $manager->musicOperation($connection->account, static fn (API $api, PersonalSessionActivity $activity) => TrackedPersonalMusicStream::response($api, $media, $request, $size, 'audio/wav', 'qa-audio.wav', $activity));
                    $response->setHeader('cache-control', 'no-store');
                    file_put_contents($root.'/browser-range.jsonl', json_encode(['status' => $response->getStatus(), 'range' => $request->getHeader('range'), 'pid' => getmypid()], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);

                    return $response;
                } catch (Throwable) {
                    return new Response(503);
                }
            }
        ), new DefaultErrorHandler);
    }
    $musicFuture = null;
    $mixedMusicFuture = null;
    $musicResponse = null;
    $musicActivity = null;
    touch($root.($resume ? '/recovery-worker-ready' : '/initial-worker-ready'));
    while (! is_file($root.'/stop') && ! $consumer->shouldExit()) {
        if ($music && ! $resume && is_file($root.'/start-music') && $musicFuture === null && $consumer->isDrained()) {
            $musicFuture = \Amp\async(function () use ($manager, $connection, $root, &$musicResponse, &$musicActivity): void {
                $media = $manager->musicOperation($connection->account, fn (API $api) => QaConcurrentMusicRange::prepare($api, $root));
                if (getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') === '1') {
                    QaConcurrentMusicRange::measure($manager, $connection->account, $media, $root, 'baseline');
                }
                $size = filesize($root.'/qa-audio.wav');
                $musicResponse = QaConcurrentMusicRange::open($manager, $connection->account, $media, $size, 44, $size - 1, $musicActivity);
                $first = $musicResponse->getBody()->read(new MadelineProtoTransferDeadline(90));
                if ($first === null || $first === '' || $first !== substr(file_get_contents($root.'/qa-audio.wav'), 44, strlen($first))) {
                    throw new RuntimeException('Invalid initial audio bytes.');
                }
                // Do not drain the >1MiB range yet: the real producer retains activity.
                touch($root.'/music-active');
                while (! is_file($root.'/drain-music')) {
                    \Amp\delay(0.1);
                }
                $rest = QaConcurrentMusicRange::read($musicResponse, $size - 44 - strlen($first));
                if (! hash_equals(hash('sha256', substr(file_get_contents($root.'/qa-audio.wav'), 44)), hash('sha256', $first.$rest))) {
                    throw new RuntimeException('Concurrent audio SHA-256 mismatch.');
                }
                touch($root.'/music-drained');
            });
        }
        if ($music && ! $resume && getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') === '1'
            && $mixedMusicFuture === null && is_file($root.'/music-part-1-dispatched')
            && (getenv('ROXI_QA_TUS_ADAPTIVE_RECOVERY') === '1' || is_file($root.'/music-part-2-dispatched'))) {
            $mixedMusicFuture = \Amp\async(function () use ($manager, $connection, $root): void {
                $media = unserialize(file_get_contents($root.'/qa-audio-media.serialized'), ['allowed_classes' => false]);
                QaConcurrentMusicRange::measure($manager, $connection->account, $media, $root, 'mixed');
            });
        }
        if ($mixedMusicFuture !== null && $mixedMusicFuture->isComplete()) {
            $mixedMusicFuture->await();
        }
        if ($musicFuture !== null && $musicFuture->isComplete()) {
            $musicFuture->await();
        }
        if ($music && ! $resume && is_file($root.'/check-music-defer') && ! is_file($root.'/music-deferred')) {
            if ($musicActivity === null) {
                throw new RuntimeException('No active music session.');
            }
            $musicActivity->requestReconnect();
            if (! $musicActivity->awaitingDrain() || $musicActivity->reconnectIfIdle(static fn () => throw new RuntimeException('Restart during stream.'))) {
                throw new RuntimeException('Music did not defer restart.');
            }
            // Clear synthetic reconnect request so actual upload can run concurrently.
            $musicActivity->recovered();
            touch($root.'/music-deferred');
        }

        if ($dirty && ! $automatic && $resume && ! is_file($root.'/dirty-worker-paused') && $consumer->isDrained()) {
            $row = ResumableUpload::query()->sole();
            if ($row->telegram_error === 'session_busy') {
                if ($row->telegram_state !== 'retrying' || file_get_contents($name.'.roxi-activity') !== "active\n"
                    || PersonalSessionFence::daemonStopped($name)) {
                    throw new RuntimeException('Dirty session was not fenced by the real vendor lock.');
                }
                touch($root.'/dirty-worker-paused');
            }
        }
        if ($publication && $resume && is_file($root.'/verify-publication') && ! is_file($root.'/verified-publication') && $consumer->isDrained()) {
            $row = ResumableUpload::query()->sole();
            $manager->partOperation($connection->account, function (API $api, PersonalSessionActivity $activity) use ($factory, $journal, $row, $root): bool {
                $journal->verifyAndDelete($factory->qa(), $row, $root.'/remote-result');

                return true;
            });
            touch($root.'/verified-publication');
        }
        if ($handoff && is_file($root.'/open-primary-circuit') && ! is_file($root.'/primary-circuit-open') && $consumer->isDrained()) {
            $row = ResumableUpload::query()->sole();
            if ($row->telegram_acked_bytes !== 524288 || ! is_file($root.'/primary-cut.json')) {
                throw new RuntimeException('Expected real first ACK and TCP cut.');
            }
            $health = app(TransferRouteHealth::class);
            $scope = $health->scope($connection->fresh());
            // Explicit QA injection isolates the real handoff from the
            // unrelated timing of the three-error detection threshold.
            foreach (['network', 'timeout', 'network'] as $fault) {
                $health->failure($scope, $fault);
            }
            if ($health->allows($scope)) {
                throw new RuntimeException('Primary circuit did not open.');
            }
            touch($root.'/primary-circuit-open');
        }
        if (is_file($root.'/verify-remote') && ! is_file($root.'/verified-remote') && $consumer->isDrained()) {
            $row = ResumableUpload::query()->sole();
            if ($row->telegram_state !== 'parts_ready' || file_get_contents($name.'.roxi-activity') !== "clean\n") {
                throw new RuntimeException('Missing completed checkpoint or clean session handoff.');
            }
            $bytes = file_get_contents($root.'/storage/app/private/tus-spool/'.$row->id.'/payload');
            $qa = $handoff ? null : $factory->qa();
            $manager->partOperation($connection->account, function (API $api, PersonalSessionActivity $activity) use ($transport, $row, $bytes, $qa, $root, $connection): bool {
                return $transport->sendViaApi($api, function ($self, $dc, $route, $rpc) use ($row, $bytes, $qa, $root, $api): bool {
                    $media = $rpc('messages.uploadMedia', ['peer' => ['_' => 'inputPeerSelf'], 'media' => [
                        '_' => 'inputMediaUploadedDocument', 'file' => ['_' => 'inputFile', 'id' => $row->telegram_file_id, 'parts' => count($row->telegram_part_digests), 'name' => 'qa-recovered.bin', 'md5_checksum' => md5($bytes)],
                        'mime_type' => 'application/octet-stream', 'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => 'qa-recovered.bin']],
                    ]], abs($dc));
                    if ($qa === null) {
                        MadelineProtoIpcTransfer::forApi($api)->download($media, $root.'/remote-result', new MadelineProtoTransferDeadline(90));
                    } else {
                        $qa->download($media, $root.'/remote-result');
                    }

                    return true;
                }, new MadelineProtoTransferDeadline(180), (int) $connection->chat_id, true, $activity);
            });
            if ($music) {
                $media = unserialize(file_get_contents($root.'/qa-audio-media.serialized'), ['allowed_classes' => false]);
                $size = filesize($root.'/qa-audio.wav');
                $activity = null;
                $response = QaConcurrentMusicRange::open($manager, $connection->account, $media, $size, 44, 65579, $activity);
                $range = QaConcurrentMusicRange::read($response, 65536);
                if (! hash_equals(hash('sha256', substr(file_get_contents($root.'/qa-audio.wav'), 44, 65536)), hash('sha256', $range))) {
                    throw new RuntimeException('Recovered audio range differs.');
                }
                if (getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') === '1') {
                    QaConcurrentMusicRange::measure($manager, $connection->account, $media, $root, 'recovered');
                }
                touch($root.'/music-recovered');
            }
            touch($root.'/verified-remote');
        }
        \Amp\delay(0.1);
    }
    if ($handoff) {
        // Stop only the verified dedicated daemon; no remote message was sent.
        $manager->partOperation($connection->account, function (API $api) use ($name): bool {
            $ipc = Client::giveInstanceBySession($name);
            if (! $ipc instanceof Client) {
                throw new RuntimeException('Expected dedicated IPC client.');
            }
            $configuration = json_decode(file_get_contents(dirname($name).'/config.json'), true, flags: JSON_THROW_ON_ERROR);
            $settings = QaMtprotoSession::networkSettings($configuration['proxy_port']);
            $deadline = new MadelineProtoTransferDeadline(30);
            \Amp\async(fn () => $ipc->__call('updateSettings', [$settings]))->await($deadline);
            if ($api->getSettings()->getConnection()->getProxies() !== $settings->getProxies()) {
                throw new RuntimeException('Dedicated QA route restoration mismatch.');
            }
            \Amp\async(fn () => $ipc->__call('serialize', []))->await($deadline);
            $ipc->stopIpcServer();
            while (! PersonalSessionFence::daemonStopped($name)) {
                \Amp\delay(.25, cancellation: $deadline);
            }

            return true;
        }, allowTemporaryReconnect: false);
    }
    $browserServer?->stop();
    $consumer->stop();
    EventLoop::cancel($tick);
    if (! $consumer->isDrained()) {
        throw new RuntimeException('Fixture worker not drained.');
    }
    if ($consumer->recoveryRequested()) {
        if (getenv('ROXI_QA_TUS_STUCK_RECOVERY') !== '1' || $resume
            || ! RoxiEventHandler::$stopRequested || file_get_contents($name.'.roxi-activity') !== "active\n"
            || PersonalSessionFence::daemonStopped($name)) {
            throw new RuntimeException('Unexpected controlled recovery exit.');
        }
        $row = ResumableUpload::query()->sole();
        if ($row->telegram_lease_token === null || $row->telegram_lease_expires_at->lte(now())) {
            throw new RuntimeException('Recovery exit lost durable reservation.');
        }
        touch($root.'/controlled-recovery-exit');
    }

} finally {
    EventLoop::cancel($heartbeat);
    $lock->release();
}

if ($consumer->recoveryRequested()) {
    exit(1);
}
