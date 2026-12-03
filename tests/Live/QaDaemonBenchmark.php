<?php

namespace Tests\Live;

/** Linux-only QA telemetry. Count established loopback SOCKS connections,
 * not protocol DC/socket types or proof of simultaneous payload activity.
 * No addresses, command lines or session identifiers are logged.
 */
final class QaDaemonBenchmark
{
    private ?int $pid = null;

    public function __construct(private readonly string $session, private readonly int $proxyPort) {}

    /** @return array{rss_bytes:int,proxy_tcp_connections:int}|null */
    public function sample(): ?array
    {
        if ($this->pid === null || ! $this->matches($this->pid)) {
            $this->pid = null;
            foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
                $pid = (int) basename($dir);
                if ($this->matches($pid)) {
                    $this->pid = $pid;
                    break;
                }
            }
        }
        if ($this->pid === null) {
            return null;
        }
        $root = '/proc/'.$this->pid;
        $status = @file_get_contents($root.'/status');
        $tcp = @file_get_contents($root.'/net/tcp');
        if (! is_string($status) || ! is_string($tcp) || ! preg_match('/^VmRSS:\s+(\d+) kB$/m', $status, $match)) {
            return null;
        }
        $inodes = [];
        foreach (glob($root.'/fd/*') ?: [] as $fd) {
            $target = @readlink($fd);
            if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/D', $target, $socket)) {
                $inodes[$socket[1]] = true;
            }
        }
        if ($inodes === [] || ! $this->matches($this->pid)) {
            return null;
        }

        return ['rss_bytes' => (int) $match[1] * 1024,
            'proxy_tcp_connections' => self::countProxyConnections($tcp, $inodes, $this->proxyPort)];
    }

    private function matches(int $pid): bool
    {
        $path = '/proc/'.$pid.'/cmdline';
        if (@fileowner('/proc/'.$pid) !== posix_geteuid()) {
            return false;
        }
        $command = @file_get_contents($path);

        return is_string($command) && rtrim($command, "\0") === 'MadelineProto worker '.$this->session;
    }

    /** @param array<int|string,bool> $inodes */
    public static function countProxyConnections(string $table, array $inodes, int $port): int
    {
        $remote = sprintf('0100007F:%04X', $port);
        $seen = [];
        foreach (explode("\n", $table) as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (count($fields) >= 10 && $fields[2] === $remote && $fields[3] === '01' && isset($inodes[$fields[9]])) {
                $seen[$fields[9]] = true;
            }
        }

        return count($seen);
    }
}
