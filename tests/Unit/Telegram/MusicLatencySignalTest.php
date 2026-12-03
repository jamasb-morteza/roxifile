<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\MusicLatencySignal;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use PHPUnit\Framework\TestCase;

final class MusicLatencySignalTest extends TestCase
{
    private int $now = 1_000_000_000;

    private function signal(): MusicLatencySignal
    {
        return new MusicLatencySignal(fn (): int => $this->now);
    }

    private function advance(float $seconds): void
    {
        $this->now += (int) ($seconds * 1e9);
    }

    private function sample(MusicLatencySignal $signal, float $seconds = 1.0, bool $idle = false, int $startEpoch = 0, int $endEpoch = 0, bool $success = true): void
    {
        $id = $signal->begin($idle, $startEpoch);
        $this->advance($seconds);
        $signal->firstByte($id);
        $signal->finish($id, $success, $endEpoch);
    }

    public function test_unknown_stale_and_upload_contaminated_baseline_fail_closed(): void
    {
        $signal = $this->signal();
        $this->assertSame(1, $signal->cap());
        $this->sample($signal, idle: true, endEpoch: 1);
        $this->sample($signal, idle: false);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal, idle: true);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal, idle: true);
        $this->assertSame(2, $signal->cap());
        $this->advance(31);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal);
        $this->sample($signal);
        $this->assertSame(2, $signal->cap());
        $this->advance(121);
        $this->sample($signal);
        $this->sample($signal);
        $this->assertSame(1, $signal->cap());
    }

    public function test_pending_slow_first_byte_failed_and_empty_producers_limit_width(): void
    {
        $signal = $this->signal();
        $this->sample($signal, idle: true);
        $this->sample($signal, idle: true);
        $id = $signal->begin(false, 0);
        $this->advance(1.6);
        $this->assertSame(1, $signal->cap());
        $signal->firstByte($id);
        $signal->finish($id, true, 0);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal);
        $this->assertSame(2, $signal->cap());
        $this->sample($signal, success: false);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal);
        $this->sample($signal);
        $this->assertSame(2, $signal->cap());
        $signal->finish($signal->begin(false, 0), true, 0);
        $this->assertSame(1, $signal->cap());
    }

    public function test_pending_measurements_bounded_and_stale_long_stream_does_not_refresh_health(): void
    {
        $signal = $this->signal();
        $this->sample($signal, idle: true);
        $this->sample($signal, idle: true);
        $ids = [];
        for ($i = 0; $i < 33; $i++) {
            $ids[] = $signal->begin(false, 0);
        }
        $this->assertSame(0, end($ids));
        $this->assertSame(1, $signal->cap());
        foreach ($ids as $id) {
            $signal->finish($id, false, 0);
        }
        $this->sample($signal);
        $this->sample($signal);
        $id = $signal->begin(false, 0);
        $this->advance(0.5);
        $signal->firstByte($id);
        $this->advance(31);
        $signal->finish($id, true, 0);
        $this->assertSame(1, $signal->cap());
    }

    public function test_route_and_verified_restart_discard_evidence_without_affecting_activity(): void
    {
        $activity = new PersonalSessionActivity;
        $first = $activity->musicLatency();
        $other = new PersonalSessionActivity;
        $this->assertNotSame($first, $other->musicLatency());
        $activity->adaptiveWindow('a', 4, true);
        $this->assertSame($first, $activity->musicLatency());
        $activity->adaptiveWindow('b', 4, true);
        $second = $activity->musicLatency();
        $this->assertNotSame($first, $second);
        $activity->requestReconnect();
        $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
        $this->assertNotSame($second, $activity->musicLatency());
        $this->assertSame(1, $activity->musicWidthCap());
    }

    public function test_old_concurrent_completions_cannot_override_newer_failure(): void
    {
        $signal = $this->signal();
        $this->sample($signal, idle: true);
        $this->sample($signal, idle: true);
        $older = $signal->begin(false, 0);
        $second = $signal->begin(false, 0);
        $this->advance(0.5);
        $signal->firstByte($older);
        $signal->firstByte($second);
        $this->advance(0.5);
        $signal->finish($signal->begin(false, 0), false, 0);
        $signal->finish($older, true, 0);
        $signal->finish($second, true, 0);
        $this->assertSame(1, $signal->cap());
        $this->sample($signal);
        $this->sample($signal);
        $this->assertSame(2, $signal->cap());
    }

    public function test_verified_reconnect_keeps_conservative_width_in_both_versions(): void
    {
        foreach ([false, true] as $v2) {
            $activity = new PersonalSessionActivity;
            $policy = $activity->adaptiveWindow('a', 4, $v2);
            $policy->observe(4, 4, 0, false, 1.0, 1.0, false, false);
            $this->assertSame(2, $policy->admit(4, false));
            $activity->requestReconnect();
            $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
            $this->assertSame($policy, $activity->adaptiveWindow('a', 4, $v2));
            $this->assertSame(2, $policy->admit(4, false));
            $this->assertSame(1, $activity->musicWidthCap());
        }
    }

    public function test_numeric_diagnostics_report_actual_sample_and_cap(): void
    {
        $signal = $this->signal();
        $this->sample($signal, idle: true);
        $id = $signal->begin(true, 1);
        $this->advance(1.0);
        $signal->firstByte($id);
        $this->assertSame(['first_byte_ms' => 1000.0, 'idle_candidate' => true, 'native_overlap' => false], $signal->sampleDiagnostics($id, 1));
        $signal->finish($id, true, 1);
        $this->assertSame(['baseline_ms' => 1000.0, 'budget_ms' => 1500.0, 'healthy_samples' => 2,
            'pending_samples' => 0, 'overflow_samples' => 0, 'music_cap' => 2], $signal->diagnostics());
    }

    public function test_native_activity_marks_baseline_ineligible_and_tracks_epoch(): void
    {
        $activity = new PersonalSessionActivity;
        $this->assertTrue($activity->musicBaselineEligible());
        $release = $activity->retainNativeCall();
        $this->assertSame(1, $activity->nativeEpoch());
        $this->assertFalse($activity->musicBaselineEligible());
        $release();
        $release();
        $this->assertFalse($activity->musicBaselineEligible());
        $this->assertSame(1, $activity->nativeEpoch());
    }
}
