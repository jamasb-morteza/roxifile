<?php

namespace App\Domains\Telegram\Actions;

use Amp\CancelledException;
use Amp\Http\Client\TimeoutException as HttpTimeoutException;
use Amp\TimeoutException;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Services\TelegramProxyProbeTransport;
use Throwable;

class ProbeTelegramProxy
{
    public function __construct(private readonly TelegramProxyProbeTransport $transport) {}

    /** @return array{mtproto: array{ok: bool, latency_ms: int, http_status: int|null, error: string|null}, https: array{ok: bool, latency_ms: int, http_status: int|null, error: string|null}} */
    public function handle(?TelegramProxy $proxy): array
    {
        $config = $proxy?->proxyConfig();

        return [
            'mtproto' => $this->measure(function () use ($config): ?int {
                $this->transport->mtproto($config);

                return null;
            }),
            'https' => $this->measure(fn (): int => $this->transport->https($config)),
        ];
    }

    /**
     * @param  callable(): (int|null)  $check
     * @return array{ok: bool, latency_ms: int, http_status: int|null, error: string|null}
     */
    private function measure(callable $check): array
    {
        $started = hrtime(true);
        $status = null;
        $error = null;
        try {
            $status = $check();
            if ($status === 407) {
                $error = 'Proxy authentication required or rejected.';
            }
        } catch (Throwable $exception) {
            // Do not expose raw exceptions: they may contain proxy credentials.
            $error = 'Connection failed or proxy rejected the tunnel.';
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof CancelledException || $cause instanceof TimeoutException || $cause instanceof HttpTimeoutException) {
                    $error = 'Connection timed out.';

                    break;
                }
            }
        }

        return [
            'ok' => $error === null,
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'http_status' => $status,
            'error' => $error,
        ];
    }
}
