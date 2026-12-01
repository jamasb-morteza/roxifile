<?php

namespace App\Domains\Telegram\Runtime;

/** Personal storage owns documents in the authenticated user's Saved Messages only. */
final class PersonalTelegramMessageLookup
{
    /** @param array<string, mixed> $result
     * @return array<string, mixed>|null
     */
    public static function find(array $result, int $messageId, int $accountId): ?array
    {
        foreach ($result['messages'] ?? [] as $message) {
            if (! is_array($message) || ($message['id'] ?? null) !== $messageId || ($message['_'] ?? null) !== 'message') {
                continue;
            }

            $peer = $message['peer_id'] ?? null;
            if (is_array($peer)) {
                $peer = ($peer['_'] ?? null) === 'peerUser' ? ($peer['user_id'] ?? null) : null;
            }

            if ($peer === $accountId && ($message['media']['_'] ?? null) === 'messageMediaDocument'
                && ($message['media']['document']['_'] ?? null) === 'document') {
                return $message;
            }
        }

        return null;
    }
}
