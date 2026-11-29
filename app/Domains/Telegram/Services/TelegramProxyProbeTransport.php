<?php

namespace App\Domains\Telegram\Services;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Socket\ConnectContext;
use Amp\Socket\SocketConnector;
use Amp\Socket\Socks5SocketConnector;
use Amp\TimeoutCancellation;

class TelegramProxyProbeTransport
{
    // Production DC 2, also used during MadelineProto's initial connection.
    public const MTPROTO_TARGET = 'tcp://149.154.167.51:443';

    public const HTTPS_TARGET = 'https://api.telegram.org/';

    private const TIMEOUT = 5;

    /** @param array{type: string, host: string, port: int, username?: string, password?: string}|null $proxy */
    private function connector(?array $proxy): SocketConnector
    {
        if ($proxy === null) {
            return new PlainSocketConnector;
        }

        $host = str_contains($proxy['host'], ':') ? '['.$proxy['host'].']' : $proxy['host'];
        $address = 'tcp://'.$host.':'.$proxy['port'];

        return $proxy['type'] === 'socks5'
            ? new Socks5SocketConnector($address, $proxy['username'] ?? null, $proxy['password'] ?? null, new PlainSocketConnector)
            : new HttpProxySocketConnector($address, $proxy['username'] ?? null, $proxy['password'] ?? null);
    }

    /** @param array{type: string, host: string, port: int, username?: string, password?: string}|null $proxy */
    public function mtproto(?array $proxy): void
    {
        $socket = $this->connector($proxy)->connect(self::MTPROTO_TARGET, (new ConnectContext)->withConnectTimeout(self::TIMEOUT), new TimeoutCancellation(self::TIMEOUT));
        $socket->close();
    }

    /** @param array{type: string, host: string, port: int, username?: string, password?: string}|null $proxy */
    public function https(?array $proxy): int
    {
        $client = (new HttpClientBuilder)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($this->connector($proxy))))
            ->retry(0)->followRedirects(0)->build();
        $request = new Request(self::HTTPS_TARGET, 'HEAD');
        $request->setTcpConnectTimeout(self::TIMEOUT);
        $request->setTlsHandshakeTimeout(self::TIMEOUT);
        $request->setTransferTimeout(self::TIMEOUT);
        $response = $client->request($request, new TimeoutCancellation(self::TIMEOUT));

        return $response->getStatus();
    }
}
