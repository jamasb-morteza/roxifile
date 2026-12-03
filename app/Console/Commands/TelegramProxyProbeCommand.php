<?php

namespace App\Console\Commands;

use App\Domains\Telegram\Actions\ProbeTelegramProxy;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Services\TelegramProxyProbeHistory;
use App\Domains\Telegram\Services\TelegramProxyResolver;
use Illuminate\Console\Command;

class TelegramProxyProbeCommand extends Command
{
    protected $signature = 'telegram:proxy-probe {--proxy= : Saved proxy ID} {--direct : No proxy} {--worker : Effective worker default} {--json : JSON output} {--quick : TCP/HTTPS only} {--history : Read recent saved snapshots without probing}';

    protected $description = 'Probe a configured Telegram route without authenticating or uploading files';

    public function handle(ProbeTelegramProxy $probe, TelegramProxyResolver $resolver, TelegramProxyProbeHistory $history): int
    {
        $id = $this->option('proxy');
        if ((int) ($id !== null) + (int) $this->option('direct') + (int) $this->option('worker') !== 1) {
            $this->error('Select exactly one of --proxy=ID, --direct or --worker.');

            return self::INVALID;
        }
        if ($id !== null && (! ctype_digit((string) $id) || (int) $id < 1)) {
            $this->error('Invalid proxy ID.');

            return self::INVALID;
        }
        $proxy = $id !== null ? TelegramProxy::query()->find((int) $id) : null;
        if ($id !== null && $proxy === null) {
            $this->error('Proxy not found.');

            return self::INVALID;
        }
        $worker = (bool) $this->option('worker');
        if ($this->option('history')) {
            $this->line(json_encode($history->recent($proxy?->id, $worker), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $config = $this->option('worker') ? $resolver->workerDefault() : $proxy?->proxyConfig();
        $observed = now();
        $started = hrtime(true);
        $result = $probe->handleConfig($config, ! $this->option('quick'));
        $result['route'] = $config === null ? 'direct' : $config['type'];
        if (! $this->option('quick')) {
            $result['history_id'] = $history->record($proxy?->id, $worker, $result['route'], 'cli', $observed,
                (int) round((hrtime(true) - $started) / 1e6), $result);
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $checks = [
                ...isset($result['proxy_tcp']) ? [['Proxy TCP', $result['proxy_tcp']['ok'] ? 'OK' : $result['proxy_tcp']['error'], $result['proxy_tcp']['latency_ms'].' ms']] : [],

                ['MTProto TCP (DC 2)', $result['mtproto']['ok'] ? 'OK' : $result['mtproto']['error'], $result['mtproto']['latency_ms'].' ms'],
                ['Bot API HTTPS', $result['https']['ok'] ? 'OK' : $result['https']['error'], $result['https']['latency_ms'].' ms'],
            ];
            $this->table(['Check', 'Status', 'Latency'], $checks);
            if (isset($result['destinations'])) {
                $this->table(['HTTPS destination', 'Host', 'Status', 'HTTP', 'Latency'],
                    array_map(fn (array $d) => [$d['label'], $d['host'], $d['ok'] ? 'OK' : $d['error'], $d['http_status'] ?? '-', $d['latency_ms'].' ms'], $result['destinations']));
                if ($result['history_id'] === null) {
                    $this->warn('Probe result could not be saved to history.');
                }
            }
            if (isset($result['dns'], $result['host_network'])) {
                $dns = $result['dns'];
                $gateway = $result['host_network']['gateway'];
                $tcp = $result['host_network']['tcp_delta'];
                $this->table(['Layer', 'Result', 'Measurement'], [
                    ['DNS over HTTPS', $dns['ok'] ? 'OK' : $dns['error'], $dns['latency_ms'].' ms; A answers: '.$dns['answer_count']],
                    ['Application-host gateway', $gateway['status'], ($gateway['received'] ?? '-').'/'.($gateway['sent'] ?? '-').' replies; '.($gateway['avg_rtt_ms'] ?? '-').' ms'],
                    ['Host TCP counters', $tcp === null ? 'unavailable' : 'observed', $tcp === null ? '-' : $tcp['retransmitted_segments'].' retransmitted / '.$tcp['out_segments'].' output segments'],
                ]);
            }
            if (isset($result['packets'])) {
                $this->table(['Sample', 'Stage', 'RTT (ms)', 'Sent (B)', 'Received (B)', 'Result'],
                    array_map(fn (array $s, int $i) => [$i + 1, $s['stage'], $s['rtt_ms'] ?? '-', $s['sent_bytes'], $s['received_bytes'], $s['error'] ?? 'OK'], $result['packets']['samples'], array_keys($result['packets']['samples'])));
            }
        }

        $destinationsOk = ! in_array(false, array_column($result['destinations'] ?? [], 'ok'), true);

        return $result['mtproto']['ok'] && $result['https']['ok'] && ($result['proxy_tcp']['ok'] ?? true) && ($result['packets']['ok'] ?? true) && ($result['dns']['ok'] ?? true) && $destinationsOk ? self::SUCCESS : self::FAILURE;
    }
}
