<?php

namespace App\Domains\Telegram\Services;

use Amp\Cancellation;
use Amp\Socket\Socket;
use RuntimeException;

/** Bounded, unauthenticated MTProto req_pq_multi / resPQ round trip.
 * This is a reachability probe, not authenticated Telegram session validation.
 */
final class MtprotoProbePacket
{
    public static function request(string $nonce, int $messageId): string
    {
        if (strlen($nonce) !== 16 || $messageId <= 0 || $messageId % 4 !== 0) {
            throw new RuntimeException('Invalid probe request.');
        }

        return "\xef\x0a".str_repeat("\0", 8).pack('PVV', $messageId, 20, 0xBE7E8EF1).$nonce;
    }

    public static function verify(string $packet, string $nonce): void
    {
        if (strlen($packet) < 64 || strlen($packet) > 4096 || substr($packet, 0, 8) !== str_repeat("\0", 8)
            || unpack('V', substr($packet, 16, 4))[1] !== strlen($packet) - 20
            || unpack('V', substr($packet, 20, 4))[1] !== 0x05162463
            || strlen($nonce) !== 16 || ! hash_equals($nonce, substr($packet, 24, 16))) {
            throw new RuntimeException('Invalid MTProto probe response.');
        }
        // resPQ contains a short, at-most-64-bit pq and a bounded vector
        // of public-key fingerprints. Validate structure, not the keys.
        $pqLength = ord($packet[56]);
        $vectorOffset = 56 + 4 * intdiv(1 + $pqLength + 3, 4);
        if ($pqLength < 1 || $pqLength > 8 || $vectorOffset + 8 > strlen($packet)
            || unpack('V', substr($packet, $vectorOffset, 4))[1] !== 0x1CB5C415) {
            throw new RuntimeException('Invalid MTProto probe response.');
        }
        $count = unpack('V', substr($packet, $vectorOffset + 4, 4))[1];
        if ($count < 1 || $count > 32 || $vectorOffset + 8 + 8 * $count !== strlen($packet)) {
            throw new RuntimeException('Invalid MTProto probe response.');
        }
    }

    public static function read(Socket $socket, Cancellation $cancellation, int &$received): string
    {
        $prefix = ord(self::readExact($socket, $cancellation, 1, $received));
        $words = $prefix === 127
            ? unpack('V', self::readExact($socket, $cancellation, 3, $received)."\0")[1]
            : $prefix;
        if ($prefix > 127 || ($prefix === 127 && $words < 127) || $words < 16 || $words > 1024) {
            throw new RuntimeException('Unexpected MTProto probe frame length.');
        }

        return self::readExact($socket, $cancellation, $words * 4, $received);
    }

    private static function readExact(Socket $socket, Cancellation $cancellation, int $length, int &$received): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = $socket->read($cancellation, $length - strlen($bytes));
            if ($chunk === null || $chunk === '') {
                throw new RuntimeException('MTProto probe connection closed.');
            }
            $received += strlen($chunk);
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
