<?php

namespace Tests\Live;

use App\Domains\Telegram\Runtime\RoxiRuntime;
use RuntimeException;

/** Bounded concurrent transport double; never creates or uses a Telegram client. */
final class QaStressRuntime extends RoxiRuntime
{
    private array $uploads = [];

    private array $messages = [];

    private array $uploadAttempts = [];

    private array $downloadAttempts = [];

    private array $publications = [];

    private array $randomIds = [];

    private int $active = 0;

    private int $peak = 0;

    private int $nextId = 1000;

    public function __construct(private readonly array $chats, private readonly string $root)
    {
        if (ProductionLikeIsolation::root() !== $root || getenv('ROXI_QA_TRANSPORT') !== 'synthetic'
            || getenv('ROXI_QA_STRESS') !== '1' || count($chats) !== 8) {
            throw new RuntimeException('Stress transport requires the synthetic isolated launcher.');
        }
    }

    public function isRunning(): bool
    {
        return true;
    }

    private function enter(): void
    {
        $this->peak = max($this->peak, ++$this->active);
        if ($this->active > 4) {
            throw new RuntimeException('Stress concurrency budget exceeded.');
        }
    }

    public function uploadFromCallable(callable $read, int $size, string $mime, string $name, callable $cb, bool $seekable): array
    {
        if ($size !== 131072 || $mime !== 'application/octet-stream' || ! preg_match('/^(normal|retry|crash|uncertain)-[a-f0-9]{32}$/D', $name)) {
            throw new RuntimeException('Unexpected bounded stress fixture.');
        }
        $this->enter();
        try {
            $bytes = $read(0, 65536, null);
            if (str_starts_with($name, 'crash-') && ! is_file($this->root.'/crash-observed')) {
                // Parent kills this exact QA worker before publication.
                touch($this->root.'/crash-ready');
                \Amp\delay(60);
                throw new RuntimeException('Crash injection did not terminate worker.');
            }
            $attempt = $this->uploadAttempts[$name] = ($this->uploadAttempts[$name] ?? 0) + 1;
            \Amp\delay(0.25);
            $bytes .= $read(strlen($bytes), 65536, null);
            if (strlen($bytes) !== $size || substr($bytes, 0, 8) !== 'ROXIF001') {
                throw new RuntimeException('Stress source truncated.');
            }
            if (str_starts_with($name, 'retry-') && $attempt === 1) {
                throw new RuntimeException('Network connection reset before message publication.');
            }
            $id = ++$this->nextId;
            $this->uploads[$id] = ['bytes' => $bytes, 'name' => $name, 'mime' => $mime];
            $cb(100.0);

            return ['_' => 'inputFile', 'id' => $id, 'name' => $name, 'parts' => 1, 'md5_checksum' => md5($bytes)];
        } finally {
            $this->active--;
        }
    }

    public function methodCallAsyncRead(string $method, array $arguments): array
    {
        $chat = $arguments['peer'] ?? null;
        $id = $arguments['media']['file']['id'] ?? null;
        $randomId = $arguments['random_id'] ?? null;
        if ($method !== 'messages.sendMedia' || ! in_array($chat, $this->chats, true)
            || ! isset($this->uploads[$id]) || ! is_int($randomId)) {
            throw new RuntimeException('Unexpected synthetic send.');
        }
        $upload = $this->uploads[$id];
        $name = $upload['name'];
        if (isset($this->randomIds[$randomId]) || isset($this->publications[$name])) {
            throw new RuntimeException('Duplicate synthetic publication detected.');
        }
        $this->randomIds[$randomId] = true;
        $this->publications[$name] = 1;
        $messageId = ++$this->nextId;
        $message = ['_' => 'message', 'id' => $messageId, 'peer_id' => $chat,
            'media' => ['_' => 'messageMediaDocument', 'document' => ['_' => 'document', 'id' => $id,
                'size' => strlen($upload['bytes']), 'mime_type' => $upload['mime'],
                'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $name]]]]];
        $this->messages[$chat][$messageId] = $message;
        if (str_starts_with($name, 'uncertain-')) {
            throw new RuntimeException('Network connection reset after message publication.');
        }

        return ['_' => 'updateShortSentMessage', 'id' => $messageId];
    }

    public function getMessages(int $chatId, array $messageIds): array
    {
        if (! in_array($chatId, $this->chats, true)) {
            throw new RuntimeException('Unexpected synthetic chat.');
        }

        return ['messages' => array_map(fn (int $id): array => $this->messages[$chatId][$id] ?? ['_' => 'messageEmpty', 'id' => $id], $messageIds)];
    }

    public function downloadToFile(array $media, string $path): void
    {
        $upload = $this->uploads[$media['document']['id']] ?? null;
        if ($upload === null || realpath(dirname($path)) !== $this->root.'/storage/app/private/telegram-download' || file_exists($path)) {
            throw new RuntimeException('Unexpected synthetic download.');
        }
        $this->enter();
        try {
            $name = $upload['name'];
            $attempt = $this->downloadAttempts[$name] = ($this->downloadAttempts[$name] ?? 0) + 1;
            \Amp\delay(0.25);
            if (str_starts_with($name, 'retry-') && $attempt === 1) {
                file_put_contents($path, substr($upload['bytes'], 0, 64));
                throw new RuntimeException('Network connection reset during download.');
            }
            file_put_contents($path, $upload['bytes']);
        } finally {
            $this->active--;
        }
    }

    public function summary(): array
    {
        return ['peakConcurrentPayloads' => $this->peak, 'uploads' => $this->uploadAttempts,
            'downloads' => $this->downloadAttempts, 'publications' => $this->publications];
    }
}
