<?php

use Amp\ByteStream\ReadableIterableStream;
use Amp\Cancellation;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramUploadStreamServer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Tests\Live\ProductionLikeIsolation;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
if (getenv('ROXI_QA_BRIDGE') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'synthetic'
    || ! preg_match('/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', config('telegram.worker.upload_bridge_address'))
    || config('telegram.worker.upload_bridge_url') !== 'http://'.config('telegram.worker.upload_bridge_address')) {
    throw new RuntimeException('Private synthetic bridge fixture required.');
}
$block = PreparedDownloadIntegrity::BLOCK_BYTES;
$files = [];
$identities = [];
$integrity = app(PreparedDownloadIntegrity::class);
foreach (['first', 'second', 'third'] as $index => $role) {
    $password = bin2hex(random_bytes(24));
    $user = User::factory()->create(['email' => $role.'@qa.invalid', 'password' => Hash::make($password)]);
    $connection = TelegramConnection::factory()->group()->create(['user_id' => $user->id, 'encryption_mode' => 'none']);
    $identities[$role] = ['userId' => $user->id, 'connectionId' => $connection->id,
        'credentials' => ['email' => $user->email, 'password' => $password]];
    foreach (['normal' => 3, 'slow' => 32, 'corrupt' => 3, 'short' => 3, 'bad-header' => 3] as $mode => $blocks) {
        $size = $blocks * $block - 13;
        $digests = [];
        $hash = hash_init('sha256');
        for ($i = 0; $i < $blocks; $i++) {
            $bytes = str_repeat(chr(65 + $i % 26), min($block, $size - $i * $block));
            hash_update($hash, $bytes);
            $digests[] = hash('sha256', $bytes);
        }
        $file = File::factory()->uploaded()->create(['user_id' => $user->id, 'telegram_connection_id' => $connection->id,
            'telegram_account_id' => $connection->telegram_account_id, 'telegram_chat_id' => $connection->chat_id,
            'telegram_message_id' => 100 + count($files), 'size' => $size, 'checksum' => hash_final($hash),
            'name' => $mode.'.bin', 'mime_type' => 'application/octet-stream']);
        FileOperation::factory()->create(['user_id' => $user->id, 'file_id' => $file->id, 'operation' => 'upload',
            'status' => 'completed', 'reserved_temp_bytes' => 0,
            'metadata' => ['integrity_manifest' => $integrity->fromUploadedBlocks($file, $digests)]]);
        $files[$file->telegram_message_id] = ['chat' => $connection->chat_id, 'size' => $size, 'mode' => $mode];
        $identities[$role]['files'][$mode] = ['id' => $file->id, 'size' => $size];
    }
}
$runtime = new class($files, $root, $block) extends RoxiRuntime
{
    private int $serial = 0;

    public function __construct(private array $fixtures, private string $root, private int $block) {}

    public function getMessages(int $chatId, array $messageIds): array
    {
        $id = $messageIds[0] ?? 0;
        if ($messageIds !== [$id] || ($this->fixtures[$id]['chat'] ?? null) !== $chatId) {
            throw new RuntimeException('Non-fixture access rejected.');
        }

        return ['messages' => [['_' => 'message', 'id' => $id, 'media' => ['_' => 'messageMediaDocument', 'qa_id' => $id]]]];
    }

    public function downloadToResponse(array $media, Request $request, int $size, string $mime, string $name, ?Cancellation $cancellation = null): Response
    {
        $fixture = $this->fixtures[$media['qa_id']] ?? null;
        if ($fixture === null || $fixture['size'] !== $size || $name !== $fixture['mode'].'.bin') {
            throw new RuntimeException('Unexpected fixture metadata.');
        }
        $range = $request->getHeader('range');
        [$start, $end] = $range === null ? [0, $size - 1] : array_map('intval', explode('-', substr($range, 6)));
        $headers = ['Content-Length' => (string) ($end - $start + 1), 'Content-Type' => $mime, 'Accept-Ranges' => 'bytes'];
        if ($range !== null) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }
        $status = $range === null ? 200 : 206;
        if ($request->getMethod() === 'HEAD') {
            $response = new Response($status);
            $response->setHeaders($headers);

            return $response;
        }
        $id = ++$this->serial;
        $mode = $fixture['mode'];
        $this->record($id, $mode, 'started');
        $finished = false;
        $stream = new ReadableIterableStream((function () use ($id, $mode, $start, $end, $cancellation, &$finished): Generator {
            try {
                for ($offset = $start; $offset <= $end; $offset += $this->block) {
                    $cancellation?->throwIfRequested();
                    if ($mode === 'slow') {
                        \Amp\delay(0.35, cancellation: $cancellation);
                    }
                    $index = intdiv($offset, $this->block);
                    if ($mode === 'short' && $index === 1) {
                        return;
                    }
                    $length = min($this->block, $end - $offset + 1);
                    yield str_repeat($mode === 'corrupt' && $index === 1 ? 'Z' : chr(65 + $index % 26), $length);
                }
                $finished = true;
            } finally {
                $this->record($id, $mode, $finished ? 'completed' : 'aborted');
            }
        })());
        $response = new Response($status, [], $stream);
        $response->setHeaders($headers);
        if ($mode === 'bad-header') {
            $response->setHeader('Content-Length', '1');
        }
        $response->onDispose(function () use ($stream, $id, $mode): void {
            $stream->close();
            $this->record($id, $mode, 'disposed');
        });

        return $response;
    }

    private function record(int $id, string $mode, string $event): void
    {
        file_put_contents($this->root.'/bridge-events.jsonl', json_encode(compact('id', 'mode', 'event'), JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    }
};
$app->instance(RoxiRuntime::class, $runtime);
$server = app(TelegramUploadStreamServer::class);
$server->start();
try {
    file_put_contents($root.'/ready.tmp', json_encode($identities, JSON_THROW_ON_ERROR));
    rename($root.'/ready.tmp', $root.'/ready.json');
    $deadline = microtime(true) + 150;
    while (! is_file($root.'/stop') && microtime(true) < $deadline) {
        \Amp\delay(0.1);
    }
    if (! is_file($root.'/stop')) {
        throw new RuntimeException('Bridge QA deadline expired.');
    }
    $pending = FileOperation::query()->where('operation', 'download')->sole();
    if ($pending->user_id !== $identities['third']['userId']
        || $pending->file_id !== $identities['third']['files']['normal']['id']
        || $pending->reserved_temp_bytes !== $identities['third']['files']['normal']['size']
        || $pending->status->value !== 'pending') {
        throw new RuntimeException('Reservation budget or deduplication invariant failed.');
    }
    fwrite(STDERR, 'QA verified exact single pending reservation; process peak allocated memory='.memory_get_peak_usage(true)." bytes.\n");

} finally {
    $server->stop();
}
