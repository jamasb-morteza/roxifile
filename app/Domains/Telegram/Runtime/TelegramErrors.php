<?php

namespace App\Domains\Telegram\Runtime;

class TelegramErrors
{
    public static function message(string $message): string
    {
        $message = preg_replace([
            '~(?:https?://)?api\.telegram\.org/[^\s]+~i',
            '~\b(?:https?|socks[45]h?|socks4a)://[^/\s?#]+@~i',
            '~\b(?:proxy-)?authorization\s*:\s*(?:bearer|basic)\s+[^\s,;]+~i',
            '~\b(?:auth_key|session|password|proxy_password|proxy_username|api_hash|token|private_key|recovery_secret)["\']?\s*[:=]\s*(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')~i',
            '~\b(?:bot)?\d{3,20}:[A-Za-z0-9_-]+~i',
            '~\b(?:ROXI|BOT)-[A-Z0-9]{4}-[A-Z0-9]{4}\b~i',
            '~/(?:var/www|home|root|tmp|storage)/[^\s]+~',
            '~\b[a-f0-9]{32,}\b~i',
            '~\b(?:auth_key|session|password|proxy_password|proxy_username|api_hash|token|private_key|recovery_secret)\s*[=:]\s*[^\s,;]+~i',
        ], '[redacted]', $message) ?? 'Telegram operation failed.';

        return mb_substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $message) ?? 'Telegram operation failed.', 0, 500);
    }
}
