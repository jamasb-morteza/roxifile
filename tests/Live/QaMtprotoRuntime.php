<?php

namespace Tests\Live;

use Amp\ByteStream\Pipe;
use Amp\Cancellation;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\NullCancellation;
use App\Domains\Telegram\Runtime\PersonalTelegramMessageLookup;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use danog\MadelineProto\MTProtoTools\ResponseInfo;
use RuntimeException;

/** Allowlisted, run-scoped adapter used by the real RoxiTelegramStorageDriver. */
final class QaMtprotoRuntime extends RoxiRuntime
{
    public const MAX_FIXTURE_BYTES = 4 * 1024 * 1024;

    public const WORKSPACE_BYTES = "RoxiFile workspace QA synthetic fixture.\n";

    public const WORKSPACE_NAME = 'roxifile-workspace-qa.txt';

    public const PLAYLIST_NAME = 'roxifile-playlist-qa.wav';

    public static function playlistBytes(): string
    {
        return 'RIFF'.pack('V', 8036).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', 8000).str_repeat("\x80", 8000);
    }

    public static function playlistFixture(int $size, string $mime, string $name): bool
    {
        return getenv('ROXI_QA_PLAYLIST') === '1' && getenv('ROXI_QA_REAL_SERVICES') === '1'
            && getenv('APP_ENV') === 'testing' && $size === strlen(self::playlistBytes())
            && in_array($mime, ['audio/wav', 'audio/x-wav'], true) && $name === self::PLAYLIST_NAME;
    }

    public static function workspaceFixture(int $size, string $mime, string $name): bool
    {
        return getenv('ROXI_QA_WORKSPACE') === '1' && getenv('ROXI_QA_REAL_SERVICES') === '1'
            && getenv('APP_ENV') === 'testing' && $size === strlen(self::WORKSPACE_BYTES)
            && $mime === 'text/plain' && $name === self::WORKSPACE_NAME;
    }

    private array $messages = [];

    /** QA-only lost-response fault: confirmed deleted IDs may be queried, never deleted again. */
    private array $retiredMessages = [];

    public bool $loseNextDeleteResponse = false;

    public bool $loseNextRetirementProbeResponse = false;

    public int $retirementProbes = 0;

    public int $deleteCalls = 0;

    private ?array $upload = null;

    private ?array $pending = null;

    private ?array $media = null;

    private array $digests = [];

    private int $injectedFailures = 0;

    /** @var list<string> */
    public array $streamSettlements = [];

    public function __construct(
        private readonly QaMtprotoClient $transport,
        private readonly array $chats,
        private readonly string $journal,
        private readonly string $downloadRoot,
        private readonly bool $injectFirstSenderDownloadFailure = false,
    ) {
        if (count($chats) !== 2 || count(array_unique($chats)) !== 2 || file_exists($journal) || is_link($journal)) {
            throw new RuntimeException('QA destinations or unfinished journal require review.');
        }
    }

    public function isRunning(): bool
    {
        return true;
    }

    public function uploadFromCallable(callable $read, int $size, string $mime, string $name, callable $cb, bool $seekable): array
    {
        $workspace = self::workspaceFixture($size, $mime, $name);
        $playlist = self::playlistFixture($size, $mime, $name);
        if ($this->upload !== null || $this->pending !== null || count($this->messages) >= 2
            || (! $workspace && ! $playlist && ($size < 80 || $size > self::MAX_FIXTURE_BYTES || $mime !== 'application/octet-stream'
                || ! preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $name))) || $seekable) {
            throw new RuntimeException('QA permits only bounded, explicitly authorized fixture uploads.');
        }
        // Validate the actual stream bytes before giving anything to Telegram.
        $bytes = '';
        while (strlen($bytes) < $size) {
            $chunk = $read(strlen($bytes), min(65536, $size - strlen($bytes)), null);
            if (! is_string($chunk) || $chunk === '' || strlen($chunk) > $size - strlen($bytes)) {
                throw new RuntimeException('Invalid QA fixture stream.');
            }
            $bytes .= $chunk;
        }
        if ($playlist ? $bytes !== self::playlistBytes() : ($workspace ? $bytes !== self::WORKSPACE_BYTES : substr($bytes, 0, 8) !== 'ROXIF001')) {
            throw new RuntimeException('QA fixture bytes did not match the permitted format.');
        }
        $file = $this->transport->upload(static fn (int $offset, int $length): string => substr($bytes, $offset, $length), $size, $mime, $name, $cb);
        $this->upload = ['file' => $file, 'name' => $name, 'size' => $size, 'mime' => $mime, 'sha256' => hash('sha256', $bytes)];

        return $file;
    }

    public function methodCallAsyncRead(string $method, array $arguments): array
    {
        $chat = $arguments['peer'] ?? null;
        if ($method === 'messages.editMessage' && getenv('ROXI_QA_WORKSPACE') === '1') {
            $id = $arguments['id'] ?? null;
            if (! is_int($chat) || ! is_int($id)) {
                throw new RuntimeException('Invalid workspace QA metadata target.');
            }
            $record = $this->requireRecord($chat, [$id]);
            if (! self::workspaceFixture($record['size'], $record['mime'], $record['name'])
                || ($arguments['entities'] ?? null) !== [] || ($arguments['no_webpage'] ?? null) !== true
                || ! is_string($arguments['message'] ?? null)
                || ! str_contains($arguments['message'], 'QA restricted/'.self::WORKSPACE_NAME)) {
                throw new RuntimeException('Unexpected workspace QA metadata projection.');
            }
            $this->getMessages($chat, [$id]);
            // Never transmit local application URLs or arbitrary projected data.
            $caption = 'RoxiFile QA fixed fixture moved';
            $this->transport->edit($chat, $id, $caption);
            $result = $this->transport->messages($chat, [$id]);
            foreach ($result['messages'] ?? [] as $message) {
                if (($message['id'] ?? null) === $id && $this->matches($chat, $message, $record)
                    && ($message['message'] ?? null) === $caption) {
                    return ['_' => 'updates', 'updates' => []];
                }
            }
            throw new RuntimeException('Workspace QA metadata change was not confirmed.');
        }
        $media = $arguments['media'] ?? [];
        $upload = $this->upload;
        if ($method !== 'messages.sendMedia' || ! in_array($chat, $this->chats, true) || $upload === null
            || isset($this->messages[$chat]) || $this->pending !== null
            || ($media['_'] ?? null) !== 'inputMediaUploadedDocument'
            || ($media['file'] ?? null) !== $upload['file'] || ($media['mime_type'] ?? null) !== $upload['mime']
            || ($media['attributes'] ?? null) !== [['_' => 'documentAttributeFilename', 'file_name' => $upload['name']]]
            || ! is_int($arguments['random_id'] ?? null)) {
            throw new RuntimeException('Unexpected QA Telegram method or destination.');
        }
        $this->upload = null;
        unset($upload['file']);
        $this->pending = ['chat' => $chat, ...$upload];
        $this->persist();
        // Keep the original driver random_id, but never transmit app URLs or captions.
        $result = $this->transport->send([
            'peer' => $chat, 'media' => $media, 'random_id' => $arguments['random_id'],
            'message' => 'RoxiFile QA '.$upload['name'], 'entities' => [],
        ]);
        $messageId = null;
        if (($result['_'] ?? '') === 'updateShortSentMessage') {
            $messageId = $result['id'] ?? null;
        } else {
            foreach ($result['updates'] ?? [] as $update) {
                if (($update['_'] ?? '') !== 'updateNewChannelMessage') {
                    continue;
                }
                $message = $update['message'] ?? [];
                if ($this->matches($chat, $message, $upload)) {
                    $messageId = $message['id'] ?? null;
                    break;
                }
            }
        }
        if (! is_int($messageId) || $messageId <= 0) {
            throw new RuntimeException('QA send outcome unknown; manual review required.');
        }
        $this->messages[$chat] = ['id' => $messageId, ...$upload];
        $this->pending = null;
        $this->persist();

        // Return only the acknowledged message to the production driver.
        return ['_' => 'updateShortSentMessage', 'id' => $messageId];
    }

    public function getMessages(int $chatId, array $messageIds): array
    {
        if (isset($this->retiredMessages[$chatId]) && $messageIds === [$this->retiredMessages[$chatId]]) {
            $this->retirementProbes++;
            $result = $this->transport->messages($chatId, $messageIds);
            if (! PersonalTelegramMessageLookup::explicitEmpty($result, $messageIds[0])) {
                throw new RuntimeException('QA retired message absence was not confirmed.');
            }
            if ($this->loseNextRetirementProbeResponse) {
                $this->loseNextRetirementProbeResponse = false;
                throw new RuntimeException('QA injected lost read-only probe response.');
            }

            return $result;
        }
        $record = $this->requireRecord($chatId, $messageIds);
        $this->media = null;
        $result = $this->transport->messages($chatId, $messageIds);
        foreach ($result['messages'] ?? [] as $message) {
            if (($message['id'] ?? null) === $record['id'] && $this->matches($chatId, $message, $record)) {
                $this->media = ['chat' => $chatId, 'media' => $message['media']];

                return ['messages' => [$message]];
            }
        }
        throw new RuntimeException('QA message identity or metadata mismatch.');
    }

    public function downloadToFile(array $media, string $path): void
    {
        $permitted = $this->media;
        $this->media = null;
        $parent = realpath(dirname($path));
        $copyStaging = getenv('ROXI_QA_COPY') === '1' && getenv('ROXI_QA_REAL_SERVICES') === '1'
            && getenv('APP_ENV') === 'testing'
            && $parent === dirname($this->downloadRoot).'/telegram-upload'
            && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', basename($path)) === 1;
        if ($permitted === null || $permitted['media'] !== $media
            || ($parent !== $this->downloadRoot && ! $copyStaging) || file_exists($path) || is_link($path)) {
            throw new RuntimeException('Unexpected QA download or staging path.');
        }
        $this->transport->download($media, $path);
        $record = $this->messages[$permitted['chat']];
        // A deterministic fault in the local staging path, AFTER a real
        // transport download. Never modify the remote document.
        if ($this->injectFirstSenderDownloadFailure && $permitted['chat'] === $this->chats['sender'] && $this->injectedFailures === 0) {
            if (hash_file('sha256', $path) !== $record['sha256'] || filesize($path) !== $record['size']) {
                throw new RuntimeException('QA transport failed before fault injection.');
            }
            $stream = fopen($path, 'r+b');
            if ($stream === false) {
                throw new RuntimeException('QA fault injection could not open staging.');
            }
            try {
                if (fseek($stream, 64) !== 0 || strlen($byte = fread($stream, 1)) !== 1 || fseek($stream, 64) !== 0
                    || fwrite($stream, chr(ord($byte) ^ 1)) !== 1) {
                    throw new RuntimeException('QA fault injection could not modify staging.');
                }
            } finally {
                fclose($stream);
            }
            $this->injectedFailures++;
        }
        $digest = hash_file('sha256', $path);
        if ($digest !== $record['sha256'] || filesize($path) !== $record['size']) {
            throw new RuntimeException('QA Telegram bytes did not match the original fixture.');
        }
        $this->digests[$permitted['chat']] = $digest;
    }

    public function downloadToResponse(
        array $media, Request $request, int $size, string $mime, string $name,
        ?Cancellation $cancellation = null,
    ): Response {
        $permitted = $this->media;
        $this->media = null;
        if (getenv('ROXI_QA_DIRECT_STREAM') !== '1' || ! $this->transport instanceof QaMtprotoSession
            || $permitted === null || $permitted['media'] !== $media) {
            throw new RuntimeException('Unexpected direct streaming QA media.');
        }
        $record = $this->messages[$permitted['chat']];
        if ($record['size'] !== $size || $record['mime'] !== $mime || $record['name'] !== $name) {
            throw new RuntimeException('QA stream metadata mismatch.');
        }
        $info = ResponseInfo::parseHeaders(
            $request->getMethod(), array_map(static fn (array $header) => $header[0], $request->getHeaders()),
            ['size' => $size, 'mime' => $mime, 'name' => $name],
        );
        $body = '';
        if ($info->shouldServe()) {
            [$start, $end] = $info->getServeRange();
            if (getenv('ROXI_QA_BRIDGE_CANCEL') === '1') {
                $pipe = new Pipe(512 * 1024);
                $source = $pipe->getSource();
                $sink = $pipe->getSink();
                $response = new Response($info->getCode(), $info->getHeaders(), $source);
                $response->onDispose($source->close(...));
                $cancel = $cancellation ?? new NullCancellation;
                \Amp\async(function () use ($media, $start, $end, $sink, $cancel): void {
                    try {
                        $this->streamSettlements[] = $this->transport->downloadRangeStream($media, $start, $end, $sink, $cancel);
                    } catch (\Throwable $error) {
                        $this->streamSettlements[] = 'failed';
                        fwrite(STDERR, 'QA live stream failed: '.$error::class."\n");
                    } finally {
                        $sink->close();
                    }
                })->ignore();

                return $response;
            }
            $body = $this->transport->downloadRange($media, $start, $end);
        }

        return new Response($info->getCode(), $info->getHeaders(), $body);
    }

    public function deleteMessages(int $chatId, array $messageIds): void
    {
        $record = $this->requireRecord($chatId, $messageIds);
        // Verify remote identity before deleting; never delete an unconfirmed ID.
        $this->getMessages($chatId, $messageIds);
        $this->deleteCalls++;
        $this->transport->delete($chatId, $messageIds);
        $result = $this->transport->messages($chatId, $messageIds);
        $confirmed = false;
        foreach ($result['messages'] ?? [] as $message) {
            if (($message['id'] ?? null) === $record['id']) {
                if (($message['_'] ?? '') !== 'messageEmpty') {
                    throw new RuntimeException('QA remote cleanup not verified.');
                }
                $confirmed = true;
            }
        }
        if (! $confirmed) {
            throw new RuntimeException('QA remote deletion was not explicitly confirmed.');
        }
        unset($this->messages[$chatId]);
        $this->media = null;
        $this->persist();
        if ($this->loseNextDeleteResponse) {
            $this->loseNextDeleteResponse = false;
            $this->retiredMessages[$chatId] = $record['id'];
            throw new RuntimeException('QA injected lost delete response after confirmed remote deletion.');
        }
    }

    public function injectedFailures(): int
    {
        return $this->injectedFailures;
    }

    public function downloadedDigest(int $chatId): ?string
    {
        return $this->digests[$chatId] ?? null;
    }

    /** Always attempt cleanup of confirmed messages. Unknown sends are never guessed. */
    public function cleanup(): void
    {
        $failed = false;
        foreach ($this->messages as $chat => $record) {
            try {
                $this->deleteMessages($chat, [$record['id']]);
            } catch (\Throwable) {
                $failed = true;
            }
        }
        if ($failed || $this->pending !== null) {
            throw new RuntimeException('Live QA cleanup incomplete; inspect the private recovery journal.');
        }
        if (is_file($this->journal)) {
            unlink($this->journal);
        }
    }

    private function requireRecord(int $chat, array $ids): array
    {
        $record = $this->messages[$chat] ?? null;
        if ($record === null || $ids !== [$record['id']]) {
            throw new RuntimeException('QA may access only messages created by this run.');
        }

        return $record;
    }

    private function matches(int $chat, array $message, array $record): bool
    {
        $peer = $message['peer_id'] ?? null;
        $peer = is_array($peer) ? ($peer['channel_id'] ?? null) : $peer;
        $document = $message['media']['document'] ?? [];
        $names = array_values(array_filter($document['attributes'] ?? [], fn (array $attribute): bool => ($attribute['_'] ?? '') === 'documentAttributeFilename'));

        return QaMtprotoSession::channelId($peer) === $chat
            && ($document['_'] ?? null) === 'document'
            && ($document['size'] ?? null) === $record['size']
            && ($document['mime_type'] ?? null) === ($record['mime'] ?? 'application/octet-stream')
            && count($names) === 1 && ($names[0]['file_name'] ?? null) === $record['name'];
    }

    private function persist(): void
    {
        $temporary = tempnam(dirname($this->journal), 'journal-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create QA recovery journal.');
        }
        try {
            chmod($temporary, 0600);
            if (file_put_contents($temporary, json_encode(['pending' => $this->pending, 'messages' => $this->messages], JSON_THROW_ON_ERROR)) === false
                || ! rename($temporary, $this->journal)) {
                throw new RuntimeException('Could not persist QA recovery journal.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
