<?php

namespace Tests\Live;

use RuntimeException;

/** Run-scoped fault relay. Never stops or reconfigures the upstream SOCKS5 service. */
final class QaTcpFaultRelay
{
    private $process;

    private string $state;

    public readonly int $port;

    public function __construct(int $upstream, private readonly string $direction)
    {
        $root = getenv('ROXI_SHARING_QA_ROOT');
        if (getenv('ROXI_QA_INTERRUPT_DIRECTION') !== $direction || ! in_array($direction, ['download', 'upload'], true) || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || ! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
            || realpath($root) !== $root || getcwd() !== $root || (fileperms($root) & 0777) !== 0700
            || $upstream < 1 || $upstream > 65535) {
            throw new RuntimeException('Live isolated interruption launcher required.');
        }
        $this->state = $root.'/tcp-fault';
        if (! mkdir($this->state, 0700)) {
            throw new RuntimeException('Could not create private relay state.');
        }
        $this->process = proc_open(['python3', $root.'/tests/Live/qa-tcp-fault-relay.py', (string) $upstream, $direction], [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->state.'/output.log', 'w'], 2 => ['file', $this->state.'/error.log', 'w'],
        ], $pipes, $root);
        if (! is_resource($this->process)) {
            throw new RuntimeException('Could not start QA fault relay.');
        }
        try {
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if (is_file($this->state.'/port')) {
                    $port = (int) file_get_contents($this->state.'/port');
                    if ($port > 0 && $port <= 65535 && $port !== $upstream) {
                        $this->port = $port;

                        return;
                    }
                    break;
                }
                if (! proc_get_status($this->process)['running']) {
                    break;
                }
                usleep(100_000);
            }
            throw new RuntimeException('QA fault relay did not start.');
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function assertTraffic(): void
    {
        if ($this->count('connections') < 1 || $this->count('forwarded-up') < 1 || $this->count('forwarded-down') < 1) {
            throw new RuntimeException('No real bidirectional QA relay traffic observed before transfer.');
        }
        fwrite(STDERR, "QA relay bidirectional traffic verified.\n");
    }

    public function arm(): void
    {
        $this->assertTraffic();
        if (($this->count('cut-count') > 0 && (getenv('ROXI_QA_REPEATED') !== '1' || $this->count('cut-count') >= 2))
            || is_file($this->state.'/armed') || ! touch($this->state.'/armed')) {
            throw new RuntimeException('Could not arm one-shot QA fault relay.');
        }
    }

    public function cutCount(): int
    {
        return $this->count('cut-count');
    }

    public function wasCut(): bool
    {
        return $this->count('cut') >= 65536 && $this->count('cut-connections') >= 1;
    }

    public function awaitBlackoutEnd(): void
    {
        if (! $this->wasCut()) {
            throw new RuntimeException('Cannot recover an unobserved interruption.');
        }
        // Give the one-shot relay's two-second blackout time to expire.
        \Amp\delay(2.2);
    }

    public function assertRecovered(): void
    {
        $cut = $this->count('cut');
        $recovered = $this->count('recovered');
        if ($cut < 65536 || $recovered < 65536 || $this->count('cut-connections') < 1
            || $this->count('connections') <= $this->count('cut-connections')) {
            throw new RuntimeException('Live TCP interruption/recovery was not observed.');
        }
        fwrite(STDERR, "QA TCP cut observed after $cut $this->direction bytes; recovered $recovered $this->direction bytes over a new connection.\n");
    }

    private function count(string $name): int
    {
        $path = $this->state.'/'.$name;

        return is_file($path) ? (int) file_get_contents($path) : 0;
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }
}
