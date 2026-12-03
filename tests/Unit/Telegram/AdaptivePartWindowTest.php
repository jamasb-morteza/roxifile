<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\AdaptivePartWindow;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use PHPUnit\Framework\TestCase;

final class AdaptivePartWindowTest extends TestCase
{
    private function sample(AdaptivePartWindow $policy, int $width, float $seconds = 1.0, float $rpc = 1.0, bool $success = true, bool $music = false): void
    {
        $policy->observe($width, $width, $width * 524288, true, $seconds, $rpc, $success, $music);
    }

    public function test_bounded_admission_and_music_hysteresis(): void
    {
        $policy = new AdaptivePartWindow(8);
        $this->assertSame(4, $policy->admit(8, false));
        $this->assertSame(2, $policy->admit(2, false));
        $this->assertSame(1, $policy->admit(4, true));
        $this->sample($policy, 1, music: true);
        $this->sample($policy, 1);
        $this->sample($policy, 1);
        $this->assertSame(1, $policy->admit(4, false));
        $this->sample($policy, 1);
        $this->assertSame(2, $policy->admit(4, false));
        $this->assertSame(1, $policy->admit(1, false));
    }

    public function test_failures_slow_rpc_and_regressed_probe_reduce_width(): void
    {
        $policy = new AdaptivePartWindow;
        $this->sample($policy, 4, success: false);
        $this->assertSame(2, $policy->admit(4, false));
        $this->sample($policy, 2, rpc: 4.1);
        $this->assertSame(1, $policy->admit(4, false));
        for ($i = 0; $i < 3; $i++) {
            $this->sample($policy, 1);
        }
        $this->assertSame(2, $policy->admit(4, false));
        $this->sample($policy, 2, seconds: 3.0);
        $this->assertSame(1, $policy->admit(4, false));
    }

    public function test_partial_samples_do_not_grow_and_configured_cap_is_respected(): void
    {
        $policy = new AdaptivePartWindow(2);
        $this->assertSame(2, $policy->admit(8, false));
        $policy->admit(2, true);
        for ($i = 0; $i < 5; $i++) {
            $policy->observe(1, 1, 12, false, 1.0, 1.0, true, false);
        }
        $this->assertSame(1, $policy->admit(8, false));
        for ($i = 0; $i < 3; $i++) {
            $this->sample($policy, 1);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->sample($policy, 2);
        }
        $this->assertSame(2, $policy->admit(8, false));
    }

    public function test_v2_healthy_music_permits_two_but_slow_music_and_failure_reduce_to_one(): void
    {
        $policy = new AdaptivePartWindow(4, true);
        $this->assertSame(2, $policy->admit(4, true, 2));
        $this->assertSame(1, $policy->admit(1, true, 2));
        $this->assertSame(1, $policy->admit(4, true, 1));
        for ($i = 0; $i < 3; $i++) {
            $policy->observe(1, 1, 524288, true, 1.0, 1.0, true, true, 2);
        }
        $this->assertSame(2, $policy->admit(4, true, 2));
        $policy->observe(2, 2, 1048576, true, 1.0, 1.0, false, true, 2);
        $this->assertSame(1, $policy->admit(4, true, 2));
        for ($i = 0; $i < 3; $i++) {
            $policy->observe(1, 1, 524288, true, 1.0, 1.0, true, true, 2);
        }
        $this->assertSame(2, $policy->admit(4, true, 2));
        $policy->observe(2, 2, 1048576, true, 1.0, 4.1, true, true, 2);
        $this->assertSame(1, $policy->admit(4, true, 2));
    }

    public function test_v2_music_goodput_regression_and_idle_growth_use_separate_evidence(): void
    {
        $policy = new AdaptivePartWindow(4, true);
        $policy->admit(4, true, 1);
        for ($i = 0; $i < 3; $i++) {
            $policy->observe(1, 1, 524288, true, 1.0, 1.0, true, true, 2);
        }
        $this->assertSame(2, $policy->admit(4, true, 2));
        $policy->observe(2, 2, 1048576, true, 3.0, 1.0, true, true, 2);
        $this->assertSame(1, $policy->admit(4, true, 2));
        $this->assertSame(1, $policy->admit(4, false));
        for ($i = 0; $i < 3; $i++) {
            $this->sample($policy, 1);
        }
        $this->assertSame(2, $policy->admit(4, false));
        for ($i = 0; $i < 3; $i++) {
            $this->sample($policy, 2);
        }
        $this->assertSame(3, $policy->admit(4, false));
        $this->assertSame(2, $policy->admit(4, true, 2));
        $this->assertSame(1, (new AdaptivePartWindow(4))->admit(4, true, 2));
    }

    public function test_v3_ignores_single_slow_ack_and_goodput_noise_but_reduces_on_repeated_slowness_or_failure(): void
    {
        $policy = new AdaptivePartWindow(4, true, true);
        $this->sample($policy, 4, rpc: 5.0);
        $this->assertSame(4, $policy->admit(4, false));
        $this->sample($policy, 4, rpc: 5.0);
        $this->assertSame(2, $policy->admit(4, false));
        for ($i = 0; $i < 3; $i++) {
            $this->sample($policy, 2);
        }
        $this->assertSame(3, $policy->admit(4, false));
        $this->sample($policy, 3, seconds: 3.0);
        $this->assertSame(3, $policy->admit(4, false));
        $this->sample($policy, 3, success: false);
        $this->assertSame(1, $policy->admit(4, false));
    }

    public function test_v3_music_cap_and_recovery_remain_conservative(): void
    {
        $activity = new PersonalSessionActivity;
        $policy = $activity->adaptiveWindow('route-a', 4, true, true);
        $this->assertSame(2, $policy->admit(4, true, 2));
        $this->assertSame(1, $policy->admit(4, true, 1));
        for ($i = 0; $i < 3; $i++) {
            $policy->observe(1, 1, 524288, true, 1, 1, true, true, 2);
        }
        $this->assertSame(2, $policy->admit(4, true, 2));
        $policy->resetAfterRecovery();
        $this->assertSame(1, $policy->admit(4, true, 1));
        $this->assertSame(1, $policy->admit(1, false));
        $this->assertNotSame($policy, $activity->adaptiveWindow('route-a', 4, true, false));
    }

    public function test_music_and_route_state_are_session_local(): void
    {
        $activity = new PersonalSessionActivity;
        $other = new PersonalSessionActivity;
        $policy = $activity->adaptiveWindow('route-a');
        $release = $activity->retainMusic();
        $second = $activity->retainMusic();
        $this->assertTrue($activity->musicPressure());
        $this->assertSame(2, $activity->musicEpoch());
        $this->assertFalse($other->musicPressure());
        $this->assertSame(1, $policy->admit(4, $activity->musicPressure()));
        $this->assertSame(4, $other->adaptiveWindow('route-a')->admit(4, false));
        $release();
        $release();
        $this->assertTrue($activity->musicPressure());
        $second();
        $this->assertTrue($activity->musicPressure(), 'Range gap cooldown.');
        $this->assertSame($policy, $activity->adaptiveWindow('route-a'));
        $this->assertNotSame($policy, $activity->adaptiveWindow('route-b'));
        $this->assertSame(1, $activity->adaptiveWindow('route-b')->admit(4, $activity->musicPressure()));
    }
}
