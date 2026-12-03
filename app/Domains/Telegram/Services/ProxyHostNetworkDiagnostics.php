<?php

namespace App\Domains\Telegram\Services;

use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Throwable;

/** Application-host observations only, never proxy/VPN path attribution. */
final class ProxyHostNetworkDiagnostics
{
    /** Select a kernel-provided IPv4 default gateway by metric; no request inputs. */
    public static function defaultGateway(string $routes): ?array
    {
        $best = null;
        foreach (explode("\n", $routes) as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (count($fields) < 8 || $fields[1] !== '00000000' || $fields[7] !== '00000000'
                || ! preg_match('/^[0-9A-Fa-f]{8}$/D', $fields[2]) || $fields[2] === '00000000'
                || ! preg_match('/^[0-9A-Fa-f]{4}$/D', $fields[3]) || (hexdec($fields[3]) & 3) !== 3
                || ! ctype_digit($fields[6]) || ! preg_match('/^[a-zA-Z0-9_.:-]{1,32}$/D', $fields[0])) {
                continue;
            }
            $ip = inet_ntop(strrev(hex2bin($fields[2])));
            if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || str_starts_with($ip, '127.') || (int) explode('.', $ip)[0] >= 224) {
                continue;
            }
            $metric = (int) $fields[6];
            if ($best === null || $metric < $best['metric']) {
                $best = ['ip' => $ip, 'interface' => $fields[0], 'metric' => $metric];
            }
        }

        return $best;
    }

    /** Linux network namespace counters, not a particular proxy socket. */
    public static function parseTcpCounters(string $snmp): ?array
    {
        $lines = array_values(array_filter(explode("\n", $snmp), fn ($line) => str_starts_with($line, 'Tcp:')));
        if (count($lines) !== 2) {
            return null;
        }
        $keys = preg_split('/\s+/', trim(substr($lines[0], 4)));
        $values = preg_split('/\s+/', trim(substr($lines[1], 4)));
        if (count($keys) !== count($values)) {
            return null;
        }
        $fields = array_combine($keys, $values);
        foreach (['OutSegs', 'RetransSegs'] as $name) {
            if (! isset($fields[$name]) || ! ctype_digit($fields[$name])) {
                return null;
            }
        }

        return ['out_segments' => (int) $fields['OutSegs'], 'retransmitted_segments' => (int) $fields['RetransSegs']];
    }

    public static function counters(): ?array
    {
        $text = @file_get_contents('/proc/net/snmp');

        return is_string($text) ? self::parseTcpCounters($text) : null;
    }

    public static function delta(?array $before, ?array $after): ?array
    {
        if ($before === null || $after === null || $after['out_segments'] < $before['out_segments']
            || $after['retransmitted_segments'] < $before['retransmitted_segments']) {
            return null;
        }

        return ['out_segments' => $after['out_segments'] - $before['out_segments'],
            'retransmitted_segments' => $after['retransmitted_segments'] - $before['retransmitted_segments']];
    }

    /** ICMP to the local kernel gateway only. Never ping a caller-provided address. */
    public static function gateway(): array
    {
        $unavailable = ['status' => 'unavailable', 'interface' => null, 'sent' => null, 'received' => null, 'avg_rtt_ms' => null];
        $routes = @file_get_contents('/proc/net/route');
        $gateway = is_string($routes) ? self::defaultGateway($routes) : null;
        $ping = is_executable('/usr/bin/ping') ? '/usr/bin/ping' : (is_executable('/bin/ping') ? '/bin/ping' : null);
        if ($gateway === null || $ping === null) {
            return $unavailable;
        }
        $unavailable['interface'] = $gateway['interface'];
        $process = null;
        $cancellation = new TimeoutCancellation(4);
        try {
            $process = Process::start([$ping, '-n', '-q', '-c', '2', '-W', '1', '-w', '3', $gateway['ip']],
                environment: ['LC_ALL' => 'C', 'PATH' => '/usr/bin:/bin'], cancellation: $cancellation);
            $output = '';
            while (($chunk = $process->getStdout()->read($cancellation)) !== null) {
                $output .= $chunk;
                if (strlen($output) > 4096) {
                    return $unavailable;
                }
            }
            $exit = $process->join($cancellation);
            if (! in_array($exit, [0, 1], true)
                || ! preg_match('/(\d+) packets transmitted, (\d+) received/', $output, $counts)) {
                return $unavailable;
            }
            $avg = preg_match('~(?:rtt|round-trip).*?= [\d.]+/([\d.]+)/~', $output, $match) ? (float) $match[1] : null;

            return ['status' => (int) $counts[2] > 0 ? 'reachable' : 'no_reply',
                'interface' => $gateway['interface'], 'sent' => (int) $counts[1], 'received' => (int) $counts[2], 'avg_rtt_ms' => $avg];
        } catch (Throwable) {
            return $unavailable;
        } finally {
            if ($process?->isRunning()) {
                try {
                    $process->kill();
                } catch (Throwable) {
                    // Local diagnostic failures must not break proxy results.
                }
            }
        }
    }
}
