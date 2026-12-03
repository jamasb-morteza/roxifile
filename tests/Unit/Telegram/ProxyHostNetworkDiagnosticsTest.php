<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Services\ProxyHostNetworkDiagnostics;
use PHPUnit\Framework\TestCase;

final class ProxyHostNetworkDiagnosticsTest extends TestCase
{
    public function test_default_gateway_requires_a_valid_up_ipv4_gateway_route(): void
    {
        $routes = "eth0 00000000 0100000A 0003 0 0 100 00000000\n"
            ."eth1 00000000 0100A8C0 0003 0 0 50 00000000\n"
            ."bad 00000000 0100007F 0003 0 0 1 00000000\n"
            ."down 00000000 0200000A 0002 0 0 1 00000000\n"
            ."direct 00000000 00000000 0001 0 0 0 00000000\n";
        $this->assertSame(['ip' => '192.168.0.1', 'interface' => 'eth1', 'metric' => 50], ProxyHostNetworkDiagnostics::defaultGateway($routes));
        $this->assertNull(ProxyHostNetworkDiagnostics::defaultGateway('invalid'));
    }

    public function test_counters_are_named_and_reset_is_not_reported_as_loss(): void
    {
        $before = ProxyHostNetworkDiagnostics::parseTcpCounters("Tcp: OutSegs MaxConn RetransSegs\nTcp: 100 -1 4\n");
        $after = ProxyHostNetworkDiagnostics::parseTcpCounters("Tcp: RetransSegs OutSegs MaxConn\nTcp: 7 125 -1\n");
        $this->assertSame(['out_segments' => 25, 'retransmitted_segments' => 3], ProxyHostNetworkDiagnostics::delta($before, $after));
        $this->assertNull(ProxyHostNetworkDiagnostics::delta($after, $before));
        $this->assertNull(ProxyHostNetworkDiagnostics::parseTcpCounters("Tcp: OutSegs RetransSegs\nTcp: 100 bad\n"));
        $this->assertNull(ProxyHostNetworkDiagnostics::delta(null, $after));
    }
}
