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
        if ($audio === null || ($audio['voice'] ?? false)) {
            return null;
        }

        return [
            'telegram_message_id' => (int) $message['id'],
            'name' => mb_substr($name ?: ($audio['title'] ?? 'Track '.$message['id']), 0, 255),
            'mime_type' => mb_substr($mime, 0, 255),
            'size' => $size,
            'details' => ['title' => $audio['title'] ?? null, 'artist' => $audio['performer'] ?? null, 'duration' => $audio['duration'] ?? null],
        ];
    }

    public function search(int $chat, int $offset, int $minimum, callable $rpc, callable $peerId): array
    {
        $result = $rpc('messages.search', [
            'peer' => $chat, 'q' => '', 'filter' => ['_' => 'inputMessagesFilterMusic'],
            'offset_id' => $offset, 'min_id' => $minimum, 'limit' => 100, 'hash' => [],
        ]);
        $messages = $result['messages'] ?? [];
        $tracks = [];
        $ids = [];
        foreach ($messages as $message) {
            if (isset($message['id']) && (int) $message['id'] > $minimum) {
                $ids[] = (int) $message['id'];
            }
            $track = $this->track($message, $chat, $peerId);
            if ($track !== null) {
                $tracks[] = $track;
            }
        }

        return ['tracks' => $tracks, 'next_offset' => $ids === [] ? 0 : min($ids), 'latest' => $ids === [] ? 0 : max($ids), 'complete' => $ids === [] || ($offset > 0 && min($ids) >= $offset)];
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
