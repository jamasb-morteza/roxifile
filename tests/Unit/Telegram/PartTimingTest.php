<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\PartTiming;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

final class PartTimingTest extends TestCase
{
    public function test_disabled_timing_does_not_log(): void
    {
        Log::shouldReceive('info')->never();
        $timing = new PartTiming(false);
        $this->assertSame('opaque', $timing->measure('payload_rpc_ipc', fn () => 'opaque'));
        $timing->report('personal_transport', true);
    }

    public function test_enabled_timing_logs_only_numeric_phase_data_without_operation_values(): void
    {
        Log::shouldReceive('info')->once()->with('Native part timing', \Mockery::on(function (array $context): bool {
            return array_keys($context) === ['scope', 'successful', 'total_ms', 'phases_ms', 'samples_ms']
                && $context['scope'] === 'personal_transport'
                && $context['successful'] === false
                && is_float($context['total_ms'])
                && array_keys($context['phases_ms']) === ['payload_rpc_ipc']
                && is_float($context['phases_ms']['payload_rpc_ipc'])
                && $context['samples_ms']['payload_rpc_ipc']['count'] === 1
                && is_float($context['samples_ms']['payload_rpc_ipc']['p95_ms']);
        }));
        $timing = new PartTiming(true);
        try {
            $timing->measureSample('payload_rpc_ipc', fn () => throw new RuntimeException('opaque secret'));
            $this->fail('Original exception should propagate.');
        } catch (RuntimeException $error) {
            $this->assertSame('opaque secret', $error->getMessage());
        }
        $timing->report('personal_transport', false);
    }

    public function test_sampled_rpc_latency_reports_nearest_rank_p95_without_values_or_identifiers(): void
    {
        Log::shouldReceive('info')->once()->with('Native part timing', \Mockery::on(function (array $context): bool {
            $sample = $context['samples_ms']['part_rpc_ipc'] ?? [];

            return ($sample['count'] ?? null) === 4
                && ($sample['min_ms'] ?? null) <= ($sample['p50_ms'] ?? 0)
                && ($sample['p50_ms'] ?? null) <= ($sample['p95_ms'] ?? 0)
                && ($sample['p95_ms'] ?? null) === ($sample['max_ms'] ?? null)
                && count($sample['values_ms'] ?? []) === 4
                && array_keys($context) === ['scope', 'successful', 'total_ms', 'phases_ms', 'samples_ms'];
        }));
        $timing = new PartTiming(true);
        foreach ([1, 2, 3, 4] as $value) {
            $timing->measureSample('part_rpc_ipc', static fn () => usleep($value * 1000));
        }
        $timing->report('personal_window_transport', true);
    }

    public function test_logging_failure_does_not_change_operation_result(): void
    {
        Log::shouldReceive('info')->once()->andThrow(new RuntimeException('logger unavailable'));
        $timing = new PartTiming(true);
        $this->assertTrue($timing->measure('payload_rpc_ipc', fn () => true));
        $timing->report('personal_transport', true);
    }
}
