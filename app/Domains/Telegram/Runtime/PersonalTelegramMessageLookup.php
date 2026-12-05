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

    /** An absent result or a message outside Saved Messages is not deletion evidence. */
    public static function retirementPresence(array $result, int $messageId, int $accountId): ?bool
    {
        if (self::find($result, $messageId, $accountId) !== null) {
            return true;
        }

        return self::explicitEmpty($result, $messageId) ? false : null;
    }

    public static function explicitEmpty(array $result, int $messageId): bool
    {
        $messages = $result['messages'] ?? null;

        return is_array($messages) && count($messages) === 1
            && is_array($messages[0] ?? null) && ($messages[0]['_'] ?? null) === 'messageEmpty'
            && ($messages[0]['id'] ?? null) === $messageId;
    }
}
