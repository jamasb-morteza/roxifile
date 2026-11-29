<?php

namespace Tests\Unit\Telegram;

use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\TlsState;
use Amp\TimeoutCancellation;
use App\Domains\Telegram\Services\HttpProxySocketConnector;
use App\Domains\Telegram\Services\PlainSocketConnector;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\Socket\listen;

class ProxySocketTlsTest extends TestCase
{
    public function test_plain_connector_preserves_target_tls_configuration_without_handshaking(): void
    {
        $server = listen('127.0.0.1:0');
        try {
            $socket = (new PlainSocketConnector)->connect('tcp://'.$server->getAddress()->toString(), (new ConnectContext)->withTlsContext(new ClientTlsContext('api.telegram.org')), new TimeoutCancellation(2));
            try {
                $this->assertTrue($socket->isTlsConfigurationAvailable());
                $this->assertSame(TlsState::Disabled, $socket->getTlsState());
            } finally {
                $socket->close();
            }
        } finally {
            $server->close();
        }
    }

    public function test_http_connect_preserves_target_tls_configuration_after_tunnel(): void
    {
        $server = listen('127.0.0.1:0');
        $peer = async(function () use ($server): void {
            $socket = $server->accept(new TimeoutCancellation(2));
            $this->assertNotNull($socket);
            try {
                $request = '';
                while (! str_contains($request, "\r\n\r\n")) {
                    $chunk = $socket->read(new TimeoutCancellation(2));
                    $this->assertNotNull($chunk);
                    $request .= $chunk;
                }
                $this->assertStringContainsString('CONNECT api.telegram.org:443 HTTP/1.1', $request);
                $socket->write("HTTP/1.1 200 Connection Established\r\n\r\n");
            } finally {
                $socket->close();
            }
        });
        try {
            $socket = (new HttpProxySocketConnector('tcp://'.$server->getAddress()->toString()))->connect('tcp://api.telegram.org:443', (new ConnectContext)->withTlsContext(new ClientTlsContext('api.telegram.org')), new TimeoutCancellation(2));
            try {
                $this->assertTrue($socket->isTlsConfigurationAvailable());
                $this->assertSame(TlsState::Disabled, $socket->getTlsState());
            } finally {
                $socket->close();
            }
            $peer->await();
        } finally {
            $server->close();
        }
    }
}
