<?php

namespace App\Domains\Telegram\Services;

use Amp\CancelledException;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Socket\ConnectContext;
use Amp\Socket\SocketConnector;
use Amp\Socket\Socks5SocketConnector;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;

class TelegramProxyProbeTransport
{
    // Production DC 2, also used during MadelineProto's initial connection.
    public const MTPROTO_TARGET = 'tcp://149.154.167.51:443';

    public const HTTPS_TARGET = 'https://api.telegram.org/';

    // Fixed public targets only; never resolve a URL supplied by an API caller.
    public const HTTPS_DESTINATIONS = [
        'telegram_api' => ['label' => 'Telegram Bot API', 'url' => self::HTTPS_TARGET],
        'telegram_web' => ['label' => 'Telegram Web', 'url' => 'https://web.telegram.org/'],
        'google' => ['label' => 'Google', 'url' => 'https://www.google.com/generate_204'],
        'cloudflare' => ['label' => 'Cloudflare', 'url' => 'https://www.cloudflare.com/cdn-cgi/trace'],
        'cloudflare_ip' => ['label' => 'Cloudflare (IP)', 'url' => 'https://1.1.1.1/'],
    ];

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

    /** Check the configured proxy listener without negotiating a tunnel. */
    public function proxyTcp(array $proxy): void
    {
        $host = str_contains($proxy['host'], ':') ? '['.$proxy['host'].']' : $proxy['host'];
        $socket = (new PlainSocketConnector)->connect('tcp://'.$host.':'.$proxy['port'],
            (new ConnectContext)->withConnectTimeout(self::TIMEOUT), new TimeoutCancellation(self::TIMEOUT));
        $socket->close();
    }

    /** One fresh tunnel per sample; no account, auth key, message or user data. */
    public function packet(?array $proxy): array
    {
        $socket = null;
        $started = hrtime(true);
        $tunnelMs = null;
        $rttMs = null;
        $sent = 0;
        $received = 0;
        $stage = 'tunnel';
        $error = null;
        $cancellation = new TimeoutCancellation(self::TIMEOUT);
        try {
            $socket = $this->connector($proxy)->connect(self::MTPROTO_TARGET,
                (new ConnectContext)->withConnectTimeout(self::TIMEOUT), $cancellation);
            $tunnelMs = (int) round((hrtime(true) - $started) / 1e6);
            $nonce = random_bytes(16);
            $messageId = ((int) (microtime(true) * 4294967296)) & ~3;
            $request = MtprotoProbePacket::request($nonce, $messageId);
            $stage = 'send';
            $sentAt = hrtime(true);
            $socket->write($request);
            $sent = strlen($request);
            $stage = 'response';
            $response = MtprotoProbePacket::read($socket, $cancellation, $received);
            MtprotoProbePacket::verify($response, $nonce);
            $rttMs = (int) round((hrtime(true) - $sentAt) / 1e6);
            $stage = 'complete';
        } catch (\Throwable $exception) {
            // Fixed codes only, never raw transport errors or credentials.
            $error = $stage.'_failed';
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof CancelledException || $cause instanceof TimeoutException) {
                    $error = $stage.'_timeout';
                    break;
                }
            }
        } finally {
            $socket?->close();
        }

        return ['ok' => $error === null, 'stage' => $stage, 'error' => $error,
            'tunnel_ms' => $tunnelMs, 'rtt_ms' => $rttMs, 'sent_bytes' => $sent, 'received_bytes' => $received];
    }

    /** @param array{type: string, host: string, port: int, username?: string, password?: string}|null $proxy */
    public function https(?array $proxy): int
    {
        return $this->httpsDestination($proxy, 'telegram_api');
    }

    public function gateway(): array
    {
        return ProxyHostNetworkDiagnostics::gateway();
    }

    public function tcpCounters(): ?array
    {
        return ProxyHostNetworkDiagnostics::counters();
    }

    /** Fixed DNS-over-HTTPS A query through the same selected route, not the proxy's internal DNS resolver. */
    public function dns(?array $proxy): array
    {
        $started = hrtime(true);
        $status = null;
        $answers = 0;
        $error = null;
        try {
            $client = (new HttpClientBuilder)
                ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($this->connector($proxy))))
                ->retry(0)->followRedirects(0)->build();
            $request = new Request('https://1.1.1.1/dns-query?name=api.telegram.org&type=A', 'GET');
            $request->setHeader('Accept', 'application/dns-json');
            $request->setTcpConnectTimeout(self::TIMEOUT);
            $request->setTlsHandshakeTimeout(self::TIMEOUT);
            $request->setTransferTimeout(self::TIMEOUT);
            $request->setBodySizeLimit(16384);
            $cancellation = new TimeoutCancellation(self::TIMEOUT);
            $response = $client->request($request, $cancellation);
            $status = $response->getStatus();
            $body = json_decode($response->getBody()->buffer($cancellation, 16384), true, flags: JSON_THROW_ON_ERROR);
            foreach (is_array($body['Answer'] ?? null) ? $body['Answer'] : [] as $answer) {
                if (is_array($answer) && ($answer['type'] ?? null) === 1
                    && is_string($answer['data'] ?? null) && filter_var($answer['data'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $answers++;
                }
            }
            if ($status !== 200 || ($body['Status'] ?? null) !== 0 || ! empty($body['TC']) || $answers === 0) {
                $error = 'dns_no_answer';
            }
        } catch (\Throwable $exception) {
            $error = 'dns_failed';
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof CancelledException || $cause instanceof TimeoutException || $cause instanceof \Amp\Http\Client\TimeoutException) {
                    $error = 'dns_timeout';
                    break;
                }
            }
        }

        return ['ok' => $error === null, 'latency_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'http_status' => $status, 'answer_count' => $error === null ? $answers : 0, 'error' => $error];
    }

    /** Independent TLS-verified HEAD request; redirects and retries disabled. */
    public function httpsDestination(?array $proxy, string $destination): int
    {
        $target = self::HTTPS_DESTINATIONS[$destination]['url'] ?? throw new \InvalidArgumentException('Unknown probe destination.');
        $client = (new HttpClientBuilder)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($this->connector($proxy))))
            ->retry(0)->followRedirects(0)->build();
        $request = new Request($target, 'HEAD');
        $request->setTcpConnectTimeout(self::TIMEOUT);
        $request->setTlsHandshakeTimeout(self::TIMEOUT);
        $request->setTransferTimeout(self::TIMEOUT);
        $response = $client->request($request, new TimeoutCancellation(self::TIMEOUT));

        return $response->getStatus();
    }
}
