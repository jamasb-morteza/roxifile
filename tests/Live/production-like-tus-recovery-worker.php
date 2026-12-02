<?php

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use danog\MadelineProto\FileRedirect;
use Illuminate\Contracts\Console\Kernel;
use Revolt\EventLoop;
use Tests\Live\ProductionLikeIsolation;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
if (getenv('ROXI_QA_TUS_RECOVERY') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'synthetic') {
    throw new RuntimeException('Explicit synthetic recovery fixture required.');
}
$lock = new WorkerLock('qa-tus-recovery', 5);
if (! $lock->acquire()) {
    exit(3);
}
$health = app(WorkerHealth::class);
$resuming = in_array('--resume', $argv, true);
try {
    // The simulated remote store persists outside the killed worker process.
    // The only substituted boundary is the temporary-part RPC.
    $transport = new class(app(RoxiRuntime::class), app(PersonalTelegramRuntimeManager::class), $root, $resuming) extends MadelineProtoPartTransport
    {
        public function __construct(RoxiRuntime $runtime, PersonalTelegramRuntimeManager $personal, private readonly string $root, private readonly bool $resume)
        {
            parent::__construct($runtime, $personal);
        }

        public function publication(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
        {
            if (getenv('ROXI_QA_TUS_PUBLICATION') !== '1') {
                throw new RuntimeException('Unexpected fixture publication.');
            }

            return $operation(123456, -4, str_repeat('a', 64), function (string $method, array $args) use ($connection, $deadline): array {
                $journal = fopen($this->root.'/publication-calls.jsonl', 'ab');
                if ($journal === false || fwrite($journal, json_encode(['method' => $method, 'pid' => getmypid()], JSON_THROW_ON_ERROR).PHP_EOL) === false
                    || ! fflush($journal) || ! fsync($journal)) {
                    throw new RuntimeException('Publication journal write failed.');
                }
                fclose($journal);
                $remote = $this->root.'/remote-publication.json';
                if ($method === 'messages.uploadMedia') {
                    $file = $args['media']['file'];
                    $bytes = '';
                    for ($i = 0; $i < $file['parts']; $i++) {
                        $bytes .= file_get_contents($this->root.'/remote-parts/'.$file['id'].'-'.$i);
                    }
                    if (! hash_equals(md5($bytes), $file['md5_checksum'])) {
                        throw new RuntimeException('Remote preflight checksum mismatch.');
                    }

                    return ['_' => 'messageMediaDocument', 'document' => ['_' => 'document', 'id' => 741,
                        'access_hash' => 123, 'file_reference' => 'qa-reference', 'size' => strlen($bytes)]];
                }
                if ($method === 'messages.sendMedia') {
                    $upload = ResumableUpload::query()->sole();
                    if ($upload->publication_started_at === null || $upload->publication_random_id !== $args['random_id']
                        || $args['media']['id']['id'] !== 741 || is_file($remote)) {
                        throw new RuntimeException('Unsafe or duplicate fixture publication.');
                    }
                    $message = ['_' => 'message', 'id' => 97, 'out' => true, 'peer_id' => $connection->chat_id,
                        'message' => $args['message'], 'media' => ['_' => 'messageMediaDocument', 'document' => [
                            '_' => 'document', 'id' => 741, 'size' => $upload->length]]];
                    $handle = fopen($remote, 'xb');
                    if ($handle === false || fwrite($handle, json_encode($message, JSON_THROW_ON_ERROR)) === false
                        || ! fflush($handle) || ! fsync($handle)) {
                        throw new RuntimeException('Remote publication write failed.');
                    }
                    fclose($handle);
                    touch($this->root.'/remote-published-before-ack');
                    \Amp\delay(8, cancellation: $deadline);
                    throw new RuntimeException('Publication crash fixture did not kill worker.');
                }
                if ($method === 'messages.search' && is_file($remote)) {
                    return ['messages' => [json_decode(file_get_contents($remote), true, flags: JSON_THROW_ON_ERROR)]];
                }

                throw new RuntimeException('Unexpected fixture publication RPC.');
            });
        }

        public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
        {
            $request = $prepare(123456, -4, str_repeat('a', 64));
            $args = $request['args'];
            $id = $args['file_id'];
            $index = $args['file_part'];
            $bytes = $args['bytes'];
            if (! is_int($id) || $id <= 0 || ! is_int($index) || $index < 0 || ! is_string($bytes) || $request['method'] !== 'upload.saveFilePart') {
                throw new RuntimeException('Invalid fixture RPC.');
            }
            $generationFixture = getenv('ROXI_QA_TUS_GENERATION') === '1';
            $dc = $request['dc'] ?? -4;
            if ($generationFixture && $index === 1 && $dc === -4) {
                touch($this->root.'/remote-redirected');
                throw new FileRedirect(-2);
            }
            $path = $this->root.'/remote-parts/'.$id.'-'.$index;
            if (is_file($path)) {
                if (! hash_equals(hash_file('sha256', $path), hash('sha256', $bytes))) {
                    throw new RuntimeException('Replay changed remote part bytes.');
                }
            } else {
                $file = fopen($path, 'xb');
                if ($file === false || fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                    throw new RuntimeException('Fixture remote write failed.');
                }
                fclose($file);
            }
            $record = ['id' => (string) $id, 'part' => $index, 'digest' => hash('sha256', $bytes), 'pid' => getmypid(), 'dc' => $dc];
            $journal = fopen($this->root.'/remote-calls.jsonl', 'ab');
            if ($journal === false || fwrite($journal, json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL) === false
                || ! fflush($journal) || ! fsync($journal)) {
                throw new RuntimeException('Fixture journal write failed.');
            }
            fclose($journal);
            if ($index === 1 && ! $this->resume && ! $generationFixture && getenv('ROXI_QA_TUS_PUBLICATION') !== '1') {
                // Parent observes acceptance and kills this isolated process
                // before the true result can return to the real coordinator.
                touch($this->root.'/remote-accepted-before-ack');
                \Amp\delay(9, cancellation: $deadline);
                throw new RuntimeException('Crash fixture did not interrupt RPC.');
            }

            return true;
        }
    };
    $app->instance(MadelineProtoPartTransport::class, $transport);
    $health->register(true);
    $health->heartbeat(true, true);
    $consumer = app(TelegramQueueConsumer::class);
    $tick = EventLoop::repeat(0.05, $consumer->tick(...));
    $heartbeat = EventLoop::repeat(1, static function () use ($lock, $consumer, $health): void {
        if (! $lock->refresh()) {
            $consumer->invalidateParts();
            throw new RuntimeException('Fixture ownership lost.');
        }
        $health->heartbeat(true, true);
    });
    touch($root.($resuming ? '/recovery-worker-ready' : '/initial-worker-ready'));
    while (! is_file($root.'/stop')) {
        \Amp\delay(0.1);
    }
    $consumer->stop();
    EventLoop::cancel($tick);
    EventLoop::cancel($heartbeat);
    $deadline = microtime(true) + 10;
    while (! $consumer->isDrained() && microtime(true) < $deadline) {
        \Amp\delay(0.1);
    }
    if (! $consumer->isDrained()) {
        throw new RuntimeException('Fixture worker failed to drain.');
    }
} finally {
    $health->markStopped();
    $lock->release();
}
