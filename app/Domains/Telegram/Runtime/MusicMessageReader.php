<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use danog\DialogId\DialogId;

class MusicMessageReader
{
    public function track(array $message, int $chat, callable $peerId): ?array
    {
        if (! isset($message['peer_id'], $message['id']) || $peerId($message['peer_id']) !== $chat) {
            return null;
        }
        $document = $message['media']['document'] ?? [];
        $mime = $document['mime_type'] ?? '';
        $size = (int) ($document['size'] ?? 0);
        if (! str_starts_with($mime, 'audio/') || $size < 1 || $size > TelegramDownloadStreamToken::MAX_FILE_BYTES) {
            return null;
        }
        $audio = null;
        $name = null;
        foreach ($document['attributes'] ?? [] as $attribute) {
            if (($attribute['_'] ?? '') === 'documentAttributeAudio') {
                $audio = $attribute;
            }
            if (($attribute['_'] ?? '') === 'documentAttributeFilename') {
                $name = $attribute['file_name'] ?? null;
            }
        }
        if ($audio['voice'] ?? false) {
            return null;
        }

        return [
            'telegram_message_id' => (int) $message['id'],
            'published_at' => isset($message['date']) && (int) $message['date'] > 0 ? (int) $message['date'] : null,
            'name' => mb_substr($name ?: ($audio['title'] ?? 'Track '.$message['id']), 0, 255),
            'mime_type' => mb_substr($mime, 0, 255),
            'size' => $size,
            'details' => ['title' => $audio['title'] ?? null, 'artist' => $audio['performer'] ?? null, 'duration' => $audio['duration'] ?? null],
        ];
    }

    public function search(int $chat, int $offset, int $minimum, callable $rpc, callable $peerId): array
    {
        // Search indexes are not exhaustive. Walk the actual dialog history, including pages without music.
        $result = $rpc('messages.getHistory', [
            'peer' => $chat, 'offset_id' => $offset, 'offset_date' => 0,
            'add_offset' => 0, 'limit' => 100, 'max_id' => 0, 'min_id' => 0, 'hash' => [],
        ]);
        if (! isset($result['messages']) || ! is_array($result['messages'])) {
            throw new \RuntimeException('Telegram history response was incomplete.');
        }
        $tracks = [];
        $ids = [];
        $reachedMinimum = false;
        foreach ($result['messages'] as $message) {
            $id = (int) ($message['id'] ?? 0);
            if ($id <= 0 || ($offset > 0 && $id >= $offset)) {
                continue;
            }
            if ($id <= $minimum) {
                $reachedMinimum = true;

                continue;
            }
            $ids[] = $id;
            $track = $this->track($message, $chat, $peerId);
            if ($track !== null) {
                $tracks[] = $track;
            }
        }
        if ($result['messages'] !== [] && $ids === [] && ! $reachedMinimum) {
            throw new \RuntimeException('Telegram history cursor did not advance.');
        }

        return [
            'tracks' => $tracks,
            'next_offset' => $ids === [] ? 0 : min($ids),
            'latest' => $ids === [] ? 0 : max($ids),
            'complete' => $result['messages'] === [] || $reachedMinimum,
        ];
    }

    public function stream(int $chat, int $messageId, Request $request, callable $rpc, callable $peerId, callable $download): Response
    {
        $channel = DialogId::isSupergroupOrChannel($chat);
        $result = $rpc($channel ? 'channels.getMessages' : 'messages.getMessages', $channel ? ['channel' => $chat, 'id' => [$messageId]] : ['id' => [$messageId]]);
        foreach ($result['messages'] ?? [] as $message) {
            $track = $this->track($message, $chat, $peerId);
            if ($track !== null && $track['telegram_message_id'] === $messageId) {
                return $download($message['media'], $request, $track['size'], $track['mime_type'], $track['name']);
            }
        }

        return new Response(404);
    }
}
