<?php

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Contracts\PersonalTelegramSessionClient;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MadelineProtoFactory;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoPersonalTelegramSessionClient;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\WorkerLock;
use danog\MadelineProto\API;
use Illuminate\Contracts\Console\Kernel;
use Revolt\EventLoop;
use Tests\Live\ProductionLikeIsolation;
use Tests\Live\QaMtprotoSession;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
if (getenv('ROXI_QA_TUS_LIVE_RECOVERY') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live'
    || getenv('ROXI_QA_TUS_PUBLICATION') === '1') {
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
try {
    $qa = new QaMtprotoSession(getenv('ROXI_QA_SESSION_ROOT'));
    $qa->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
    $api = $qa->personalApi();
    $upload = ResumableUpload::query()->sole();
    $connection = TelegramConnection::query()->findOrFail($upload->telegram_connection_id);
    if ((int) $connection->chat_id !== (int) $api->getSelf()['id']) {
        throw new RuntimeException('QA destination mismatch.');
    }
    $name = app(PersonalTelegramRuntimeManager::class)->sessionNameFor($connection->account);
    $factory = new class($api, $name) extends MadelineProtoFactory
    {
        public function __construct(private readonly API $api, private readonly string $allowed) {}
        public function makePersonal(array $config, string $session): API
        {
            if ($session !== $this->allowed) {
                throw new RuntimeException('Unexpected QA session.');
            }
            return $this->api;
        }
    };
    $app->instance(PersonalTelegramSessionClient::class, new MadelineProtoPersonalTelegramSessionClient($factory));
    $app->forgetInstance(PersonalTelegramRuntimeManager::class);
    $transport = new class(app(RoxiRuntime::class), app(PersonalTelegramRuntimeManager::class), $root, $resume) extends MadelineProtoPartTransport
    {
        public function __construct(RoxiRuntime $runtime, PersonalTelegramRuntimeManager $personal, private readonly string $root, private readonly bool $resume)
        {
            parent::__construct($runtime, $personal);
        }
        public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
        {
            $record = null;
            $ok = parent::send($connection, function (...$args) use ($prepare, &$record) {
                $request = $prepare(...$args);
                $part = $request['args'];
                $record = ['id' => (string) $part['file_id'], 'part' => $part['file_part'], 'digest' => hash('sha256', $part['bytes']), 'pid' => getmypid()];
                return $request;
            }, $deadline);
            if (! $ok || $record === null) {
                return false;
            }
            $file = fopen($this->root.'/remote-calls.jsonl', 'ab');
            if ($file === false || fwrite($file, json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL) === false || ! fflush($file) || ! fsync($file)) {
                throw new RuntimeException('QA ACK journal failed.');
            }
            fclose($file);
            if ($record['part'] === 1 && ! $this->resume) {
                touch($this->root.'/remote-accepted-before-ack');
                \Amp\delay(9, cancellation: $deadline);
                throw new RuntimeException('Crash injection missed.');
            }
            return true;
        }
    };
    $app->instance(MadelineProtoPartTransport::class, $transport);
    $app->forgetInstance(TelegramQueueConsumer::class);
    $consumer = app(TelegramQueueConsumer::class);
    $tick = EventLoop::repeat(0.05, $consumer->tick(...));
    touch($root.($resume ? '/recovery-worker-ready' : '/initial-worker-ready'));
    while (! is_file($root.'/stop')) {
        if (is_file($root.'/verify-remote') && ! is_file($root.'/verified-remote') && $consumer->isDrained()) {
            $row = ResumableUpload::query()->sole();
            if ($row->telegram_state !== 'parts_ready' || file_get_contents($name.'.roxi-activity') !== "clean\n") {
                throw new RuntimeException('Missing completed checkpoint or clean session handoff.');
            }
            $bytes = file_get_contents($root.'/storage/app/private/tus-spool/'.$row->id.'/payload');
            $transport->sendViaApi($api, function ($self, $dc, $route, $rpc) use ($row, $bytes, $qa, $root): bool {
                $media = $rpc('messages.uploadMedia', ['peer' => ['_' => 'inputPeerSelf'], 'media' => [
                    '_' => 'inputMediaUploadedDocument', 'file' => ['_' => 'inputFile', 'id' => $row->telegram_file_id, 'parts' => count($row->telegram_part_digests), 'name' => 'qa-recovered.bin', 'md5_checksum' => md5($bytes)],
                    'mime_type' => 'application/octet-stream', 'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => 'qa-recovered.bin']],
                ]], abs($dc));
                $qa->download($media, $root.'/remote-result');
                return true;
            }, new MadelineProtoTransferDeadline(180), (int) $connection->chat_id, true);
            touch($root.'/verified-remote');
        }
        \Amp\delay(0.1);
    }
    $consumer->stop();
    EventLoop::cancel($tick);
    if (! $consumer->isDrained()) {
        throw new RuntimeException('Fixture worker not drained.');
    }
} finally {
    EventLoop::cancel($heartbeat);
    $lock->release();
}
