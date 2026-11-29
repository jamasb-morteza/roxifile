<?php

namespace App\Domains\Telegram\Runtime;

use danog\MadelineProto\PeerNotInDbException;

class MusicDialogList
{
    public function read(array $ids, callable $info): array
    {
        $chats = [];
        foreach ($ids as $id) {
            try {
                $peer = $info($id);
            } catch (PeerNotInDbException) {
                continue;
            }
            $type = match ($peer['type'] ?? null) {
                'user' => 'private',
                'chat' => 'group',
                'supergroup' => 'supergroup',
                'channel' => 'channel',
                default => null,
            };
            if ($type === null) {
                continue;
            }
            $entity = $peer['User'] ?? $peer['Chat'] ?? [];
            if (($entity['left'] ?? false) || ($entity['deactivated'] ?? false) || ($entity['deleted'] ?? false)
                || in_array($entity['_'] ?? '', ['chatForbidden', 'channelForbidden', 'chatEmpty', 'userEmpty'], true)) {
                continue;
            }
            $name = ($entity['self'] ?? false) ? 'Saved Messages' : ($entity['title'] ?? trim(($entity['first_name'] ?? '').' '.($entity['last_name'] ?? '')));
            $chats[(string) $id] = ['id' => (string) $id, 'name' => $name !== '' ? $name : (string) $id, 'type' => $type];
        }

        return array_values($chats);
    }
}
