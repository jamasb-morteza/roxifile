<?php

namespace Tests\Unit\Telegram;

use Amp\NullCancellation;
use Amp\Socket\Socket;
use App\Domains\Telegram\Services\MtprotoProbePacket;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MtprotoProbePacketTest extends TestCase
{
    private function response(string $nonce): string
    {
        $body = pack('V', 0x05162463).$nonce.str_repeat('s', 16)."\x08".str_repeat('p', 8).str_repeat("\0", 3)
            .pack('VV', 0x1CB5C415, 1).str_repeat('f', 8);

        return str_repeat("\0", 8).pack('PV', 12345, strlen($body)).$body;
    }

    public function test_request_uses_plain_abridged_req_pq_and_nonce(): void
    {
        $nonce = str_repeat('n', 16);
        $request = MtprotoProbePacket::request($nonce, 12344);
        $this->assertSame(42, strlen($request));
        $this->assertSame("\xef\x0a", substr($request, 0, 2));
        $this->assertSame(0xBE7E8EF1, unpack('V', substr($request, 22, 4))[1]);
        $this->assertSame($nonce, substr($request, 26));
    }

    public function test_fragmented_response_and_matching_nonce(): void
    {
        $nonce = str_repeat('n', 16);
        $response = $this->response($nonce);
        $bytes = chr(intdiv(strlen($response), 4)).$response;
        $socket = $this->createStub(Socket::class);
        $socket->method('read')->willReturnCallback(function ($cancellation, $length) use (&$bytes): ?string {
            $chunk = substr($bytes, 0, min(7, $length));
            $bytes = substr($bytes, strlen($chunk));

            return $chunk === '' ? null : $chunk;
        });
        $received = 0;
        $packet = MtprotoProbePacket::read($socket, new NullCancellation, $received);
        $this->assertSame($response, $packet);
        $this->assertSame(strlen($response) + 1, $received);
        MtprotoProbePacket::verify($packet, $nonce);
        $this->expectException(RuntimeException::class);
        MtprotoProbePacket::verify($packet, str_repeat('x', 16));
    }

    public function test_truncated_or_oversized_response_is_rejected(): void
    {
        $socket = $this->createStub(Socket::class);
        $socket->method('read')->willReturnOnConsecutiveCalls("\x7f", "\xff\xff\xff");
        $received = 0;
        $this->expectException(RuntimeException::class);
        MtprotoProbePacket::read($socket, new NullCancellation, $received);
    }
}
