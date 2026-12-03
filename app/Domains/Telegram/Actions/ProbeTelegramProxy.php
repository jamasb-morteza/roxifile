<?php

namespace App\Domains\Telegram\Actions;

use Amp\CancelledException;
use Amp\Http\Client\TimeoutException as HttpTimeoutException;
use Amp\TimeoutException;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Services\ProxyHostNetworkDiagnostics;
use App\Domains\Telegram\Services\TelegramProxyProbeTransport;
use Throwable;

use function Amp\async;
use function Amp\Future\await;

class ProbeTelegramProxy
{
    public function __construct(private readonly TelegramProxyProbeTransport $transport) {}

    public function handle(?TelegramProxy $proxy, bool $includePackets = false): array
    {
        return $this->handleConfig($proxy?->proxyConfig(), $includePackets);
    }

    /** The configuration is resolved server-side; never accept arbitrary request targets. */
    public function handleConfig(?array $config, bool $includePackets = false): array
    {
        $mtproto = fn () => $this->measure(function () use ($config): ?int {
            $this->transport->mtproto($config);

            return null;
        });
        $https = fn () => $this->measure(fn (): int => $this->transport->https($config));
        if (! $includePackets) {
            return ['mtproto' => $mtproto(), 'https' => $https()];
        }

        // Two independent branches, with at most three active network requests.
        // Keep HTTPS and packet observations close in time during a network stall.
        $before = $this->transport->tcpCounters();
        $gateway = async(fn () => $this->transport->gateway());
        $web = async(function () use ($config, $https): array {
            $botApi = $https();

            return ['https' => $botApi, 'destinations' => $this->destinations($config, $botApi), 'dns' => $this->transport->dns($config)];
        });
        $results = ['mtproto' => $mtproto()];
        if ($config !== null) {
            $results['proxy_tcp'] = $this->measure(function () use ($config): ?int {
                $this->transport->proxyTcp($config);

                return null;
            });
        }
        $results['packets'] = $this->packets($config);
        $results += $web->await();
        $results['host_network'] = ['gateway' => $gateway->await(),
            'tcp_delta' => ProxyHostNetworkDiagnostics::delta($before, $this->transport->tcpCounters())];

        return $results;
    }

    /** Reuse the legacy Bot API measurement. Four additional requests in two bounded batches. */
    private function destinations(?array $config, array $botApi): array
    {
        $checks = ['telegram_api' => $botApi];
        $additional = array_diff_key(TelegramProxyProbeTransport::HTTPS_DESTINATIONS, $checks);
        foreach (array_chunk($additional, 2, true) as $batch) {
            $futures = [];
            foreach ($batch as $id => $target) {
                $futures[$id] = async(fn () => $this->measure(fn (): int => $this->transport->httpsDestination($config, $id)));
            }
            $checks += await($futures);
        }

        $results = [];
        foreach (TelegramProxyProbeTransport::HTTPS_DESTINATIONS as $id => $target) {
            $results[] = ['id' => $id, 'label' => $target['label'], 'host' => parse_url($target['url'], PHP_URL_HOST), ...$checks[$id]];
        }

        return $results;
    }

    /** Failed samples are application-level probe failures, not ICMP packet loss. */
    public function packets(?array $config): array
    {
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $samples[] = $this->transport->packet($config);
        }
        $rtts = array_column(array_filter($samples, fn (array $sample): bool => $sample['ok']), 'rtt_ms');
        $successes = count($rtts);

        return ['ok' => $successes === count($samples), 'target' => 'MTProto DC 2',
            'attempts' => count($samples), 'successful' => $successes,
            'failed' => count($samples) - $successes,
            'min_rtt_ms' => $successes ? min($rtts) : null,
            'avg_rtt_ms' => $successes ? (int) round(array_sum($rtts) / $successes) : null,
            'max_rtt_ms' => $successes ? max($rtts) : null,
            'sent_bytes' => array_sum(array_column($samples, 'sent_bytes')),
            'received_bytes' => array_sum(array_column($samples, 'received_bytes')),
            'samples' => $samples];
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
