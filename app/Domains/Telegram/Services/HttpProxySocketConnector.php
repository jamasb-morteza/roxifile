<?php

namespace App\Domains\Telegram\Services;

use Amp\Cancellation;
use Amp\Socket\ConnectContext;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;

class HttpProxySocketConnector implements SocketConnector
{
    public function __construct(
        private readonly string $proxyAddress,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
    ) {}

    public function connect(string|SocketAddress $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
    {
        $target = parse_url((string) $uri);
        if (! is_array($target) || ! isset($target['host'])) {
            throw new \RuntimeException('The Telegram HTTP proxy target is invalid.');
        }

        $socket = \Amp\Socket\socketConnector()->connect(
            $this->proxyAddress,
            ($context ?? new ConnectContext)->withoutTlsContext(),
            $cancellation,
        );
        $authority = $target['host'].':'.($target['port'] ?? 443);
        $headers = "CONNECT {$authority} HTTP/1.1\r\nHost: {$authority}\r\n";
        if ($this->username !== null && $this->password !== null) {
            $headers .= 'Proxy-Authorization: Basic '.base64_encode($this->username.':'.$this->password)."\r\n";
        }
        $socket->write($headers."\r\n");

        $response = '';
        while (! str_ends_with($response, "\r\n\r\n")) {
            $chunk = $socket->read($cancellation, 1);
            if ($chunk === null || strlen($response) > 8192) {
                $socket->close();
                throw new \RuntimeException('The Telegram HTTP proxy returned an invalid response.');
            }
            $response .= $chunk;
        }

        if (preg_match('~^HTTP/\d(?:\.\d)? 200\b~', $response) !== 1) {
            $socket->close();
            throw new \RuntimeException('The Telegram HTTP proxy refused the connection.');
        }

        return $socket;
    }
}
