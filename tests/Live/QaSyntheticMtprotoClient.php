<?php

namespace Tests\Live;

/** Network double at the exact MTProto boundary; the Roxi driver stays real. */
final class QaSyntheticMtprotoClient implements QaMtprotoClient
{
    private array $uploads = [];

    private array $messages = [];

    private int $nextId = 900;

    public function __construct(private bool $failFirstUpload = false, private bool $failFirstDownload = false) {}

    public function upload(callable $read, int $size, string $mime, string $name, callable $progress): array
    {
        $bytes = '';
        while (strlen($bytes) < $size) {
            $chunk = $read(strlen($bytes), min(65536, $size - strlen($bytes)));
            if ($chunk === '') {
                throw new \RuntimeException('Synthetic MTProto stream truncated.');
            }
            $bytes .= $chunk;
        }
        if ($this->failFirstUpload) {
            $this->failFirstUpload = false;
            throw new \RuntimeException('Network connection reset before message publication.');
        }
        $id = ++$this->nextId;
        $this->uploads[$id] = compact('bytes', 'mime', 'name');
        $progress(100.0);

        return ['_' => 'inputFile', 'id' => $id, 'name' => $name, 'parts' => 1, 'md5_checksum' => md5($bytes)];
    }

    public function send(array $arguments): array
    {
        $uploadId = $arguments['media']['file']['id'];
        $upload = $this->uploads[$uploadId];
        $id = ++$this->nextId;
        $chat = $arguments['peer'];
        $message = [
            '_' => 'message', 'id' => $id, 'peer_id' => $chat,
            'media' => ['_' => 'messageMediaDocument', 'document' => [
                '_' => 'document', 'id' => $uploadId, 'size' => strlen($upload['bytes']), 'mime_type' => $upload['mime'],
                'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $upload['name']]],
            ]],
        ];
        $this->messages[$chat][$id] = $message;

        return ['_' => 'updates', 'updates' => [['_' => 'updateNewChannelMessage', 'message' => $message]]];
    }

    public function edit(int $chat, int $id, string $caption): void
    {
        if (! isset($this->messages[$chat][$id])) {
            throw new \RuntimeException('Unknown synthetic QA message.');
        }
        $this->messages[$chat][$id]['message'] = $caption;
    }

    public function messages(int $chat, array $ids): array
    {
        return ['_' => 'messages.channelMessages', 'messages' => array_map(fn (int $id): array => $this->messages[$chat][$id] ?? ['_' => 'messageEmpty', 'id' => $id], $ids)];
    }

    public function download(array $media, string $path): void
    {
        $bytes = $this->uploads[$media['document']['id']]['bytes'];
        if ($this->failFirstDownload) {
            $this->failFirstDownload = false;
            file_put_contents($path, substr($bytes, 0, min(64, intdiv(strlen($bytes), 2))));
            throw new \RuntimeException('Network connection reset during download.');
        }
        file_put_contents($path, $bytes);
    }

    public function delete(int $chat, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->messages[$chat][$id]);
        }
    }
}
