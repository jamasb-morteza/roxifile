<?php

namespace App\Domains\Telegram\Services;

use Amp\Cancellation;
use Amp\Socket\ConnectContext;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;

class PlainSocketConnector implements SocketConnector
{
    public function connect(string|SocketAddress $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
    {
        return \Amp\Socket\socketConnector()->connect(
            $uri,
            ($context ?? new ConnectContext)->withoutTlsContext(),
            $cancellation,
        );
    }
}
