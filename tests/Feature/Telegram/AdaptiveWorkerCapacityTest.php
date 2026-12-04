<?php

namespace Tests\Feature\Telegram;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdaptiveWorkerCapacityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/settings/connections/resource-mode';

    public function test_admin_can_save_policy_without_overwriting_proxy_and_worker_applies_at_heartbeat(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->putJson(self::URL, ['mode' => 'adaptive'])->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->putJson(self::URL, ['mode' => 'adaptive'])->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('mode', 'manual');
        $settings = TelegramWorkerSettings::query()->forceCreate(['id' => 1, 'proxy_type' => 'socks5', 'proxy_host' => '127.0.0.1', 'proxy_port' => 2080, 'proxy_password' => 'fixture-only']);
        $this->putJson(self::URL, ['mode' => 'unlimited'])->assertUnprocessable();
        $this->putJson(self::URL, ['mode' => 'adaptive'])->assertOk()->assertJsonPath('mode', 'adaptive')->assertJsonMissingPath('proxy_password');
        $this->assertSame('fixture-only', $settings->fresh()->proxy_password);
        $this->assertSame(2080, $settings->fresh()->proxy_port);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('mode', 'adaptive');
        app(WorkerHealth::class)->heartbeat(true, true);
        $this->getJson('/telegram/worker-status')->assertOk()->assertJsonPath('transfer_monitor.adaptive.mode', 'adaptive')
            ->assertJsonPath('transfer_monitor.budget', 8);
        $this->putJson(self::URL, ['mode' => 'manual'])->assertOk();
        app(WorkerHealth::class)->heartbeat(true, true);
        $this->getJson('/telegram/worker-status')->assertOk()->assertJsonPath('transfer_monitor.adaptive.state', 'manual')
            ->assertJsonPath('transfer_monitor.budget', 12);
    }

    public function test_network_breaker_preserves_existing_upload_queue_drain_and_playback_then_recovers_gradually(): void
    {
        $this->freezeTime();
        config(['telegram.worker.transfer_budget' => 12, 'resumable-upload.parallel_parts' => 8]);
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $scheduler = app(WorkerTransferScheduler::class);
        $upload = $scheduler->acquire($scheduler::UPLOAD, 1);
        $download = $scheduler->acquire($scheduler::DOWNLOAD, 1);
        $this->assertInstanceOf(\Closure::class, $upload);
        $this->assertInstanceOf(\Closure::class, $download);
        $policy->failure('unauthorized');
        $this->assertSame(8, $policy->budget());
        $policy->failure('network');
        $this->assertSame(6, $policy->budget());
        $policy->failure('timeout');
        $policy->failure('network');
        $this->assertSame('open', $policy->state());
        $this->assertSame(5, $policy->budget());
        $this->assertSame(503, $scheduler->acquire($scheduler::DOWNLOAD, 2));
        $this->assertSame(503, $scheduler->acquire($scheduler::UPLOAD, 2));
        $this->assertNull($scheduler->acquireTus());
        $this->assertSame(1, $scheduler->coordinatorLimit(4));
        $queue = $scheduler->acquireQueue();
        $music = $scheduler->acquire($scheduler::MUSIC, 2);
        $this->assertInstanceOf(\Closure::class, $queue);
        $this->assertInstanceOf(\Closure::class, $music);
        $this->assertSame(1, $scheduler->usage()['upload']);
        $policy->success(); // In-flight completions during cooldown do not recover.
        $this->travel(29)->seconds();
        $this->assertSame('open', $policy->state());
        foreach ([$upload, $download, $queue, $music] as $release) {
            $release();
        }
        $this->travel(1)->seconds();
        $this->assertSame('recovering', $policy->state());
        $probe = $scheduler->acquireTus();
        $this->assertSame(1, $probe['width']);
        $this->assertSame(503, $scheduler->acquire($scheduler::DOWNLOAD, 2));
        $probe['release']();
        $policy->success();
        $policy->observe(0, 10, 0.1);
        $this->assertSame('recovering', $policy->state());
        $policy->success();
        $policy->observe(0, 10, 0.1);
        $this->assertSame('closed', $policy->state());
        $this->assertSame(6, $policy->budget());
        $policy->success();
        $policy->success();
        $policy->observe(6, 10, 0.1);
        $this->assertSame(6, $policy->budget());
        $this->travel(15)->seconds();
        $policy->observe(6, 10, 0.1);
        $this->assertSame(7, $policy->budget());
    }

    public function test_memory_hysteresis_music_width_and_manual_fallback_keep_hard_limits(): void
    {
        $this->freezeTime();
        config(['telegram.worker.transfer_budget' => 12, 'resumable-upload.parallel_parts' => 8]);
        $policy = app(AdaptiveWorkerCapacity::class);
        $scheduler = app(WorkerTransferScheduler::class);
        $policy->setMode('adaptive');
        $music = $scheduler->acquire($scheduler::MUSIC, 1);
        $parts = $scheduler->acquireTus();
        $this->assertSame(1, $parts['width']);
        $parts['release']();
        $music();
        $policy->observe(8, 10, 0.9);
        $this->assertTrue($policy->snapshot()['memory_pressure']);
        $this->assertSame(6, $policy->budget());
        $policy->observe(6, 10, 0.8);
        $this->assertTrue($policy->snapshot()['memory_pressure']);
        $policy->observe(6, 10, 0.7);
        $this->assertFalse($policy->snapshot()['memory_pressure']);
        $policy->failure('flood_wait');
        $this->assertSame('closed', $policy->state());
        $this->assertSame(5, $policy->budget());
        $policy->setMode('manual');
        $this->assertSame(12, $policy->budget());
        $parts = $scheduler->acquireTus();
        $this->assertSame(8, $parts['width']);
        $parts['release']();
        $this->assertTrue($scheduler->isIdle());
    }

    public function test_protected_music_does_not_strand_control_queue_at_reduced_budget(): void
    {
        $this->freezeTime();
        $policy = app(AdaptiveWorkerCapacity::class);
        $scheduler = app(WorkerTransferScheduler::class);
        $policy->setMode('adaptive');
        foreach (['network', 'timeout', 'network'] as $kind) {
            $policy->failure($kind);
        }
        $first = $scheduler->acquire($scheduler::MUSIC, 1);
        $second = $scheduler->acquire($scheduler::MUSIC, 2);
        $queue = $scheduler->acquireQueue();
        $this->assertInstanceOf(\Closure::class, $first);
        $this->assertInstanceOf(\Closure::class, $second);
        $this->assertInstanceOf(\Closure::class, $queue);
        $this->assertSame(0, $scheduler->snapshot()['adaptive']['tus_width_limit']);
        $this->travel(30)->seconds();
        $probe = $scheduler->acquireTus();
        $this->assertSame(1, $probe['width']);
        $probe['release']();
        foreach ([$first, $second, $queue] as $release) {
            $release();
        }
        $this->assertTrue($scheduler->isIdle());
    }

    public function test_recovery_failure_reopens_bulk_circuit_but_old_faults_do_not_accumulate(): void
    {
        $this->freezeTime();
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $policy->failure('network');
        $this->travel(31)->seconds();
        $policy->failure('network');
        $policy->failure('timeout');
        $this->assertSame('closed', $policy->state());
        $policy->failure('network');
        $this->assertSame('open', $policy->state());
        $this->travel(30)->seconds();
        $this->assertSame('recovering', $policy->state());
        $policy->failure('timeout');
        $this->assertSame('open', $policy->state());
        $this->assertSame(30, $policy->snapshot()['cooldown_seconds']);
    }
}
