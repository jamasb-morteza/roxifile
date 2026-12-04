<?php

namespace Tests\Feature\Telegram;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\RecordTransferMetrics;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerSettings;
use App\Domains\Telegram\Models\TelegramWorkerStatus;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class TransferMetricsHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/settings/connections/transfer-metrics';

    public function test_history_requires_admin_and_recent_password_confirmation(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->getJson(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->getJson(self::URL)->assertStatus(423);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->getJson(self::URL.'?minutes=999999')->assertUnprocessable();
        $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('points', [])->assertJsonPath('alerts', null);
    }

    public function test_minute_history_computes_rates_percentile_bounds_and_never_treats_restart_or_gap_as_zero(): void
    {
        $this->travelTo(now()->startOfMinute());
        $health = app(WorkerHealth::class);
        $measure = app(TransferMeasurement::class);
        $scheduler = app(WorkerTransferScheduler::class);
        $record = app(RecordTransferMetrics::class);
        $release = $scheduler->acquire($scheduler::DOWNLOAD, 1);
        $health->heartbeat(true, true);
        $record->handle();
        $record->handle();
        $this->assertDatabaseCount('telegram_transfer_metrics', 1);

        $this->travel(60)->seconds();
        $measure->bytes('upload', 61440);
        $measure->bytes('download', 122880);
        foreach ([1, 2, 5, 11, 55] as $age) {
            $measure->selected($age, true);
        }
        $measure->selected(null, false);
        $health->heartbeat(true, true);
        $record->handle();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->getJson(self::URL.'?minutes=360')->assertOk()
            ->assertJsonPath('points.0.rates.upload', null)
            ->assertJsonPath('points.1.rates.upload', 1024)
            ->assertJsonPath('points.1.rates.download', 2048)
            ->assertJsonPath('points.1.retry_per_minute', 5)
            ->assertJsonPath('points.1.selected_age_seconds.p50', 5)
            ->assertJsonPath('points.1.selected_age_seconds.p95', 60)
            ->assertJsonPath('points.1.selected_age_seconds.p99', 60)
            ->assertJsonPath('points.1.selected_age_count', 5)
            ->assertJsonMissingPath('points.1.generation')->assertJsonMissingPath('points.1.measurement');

        $this->travel(60)->seconds();
        $health->register(true);
        $health->heartbeat(true, true);
        $record->handle();
        $this->travel(120)->seconds();
        $health->heartbeat(true, true);
        $record->handle();
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('points.2.rates.upload', null)
            ->assertJsonPath('points.3.rates.download', null);
        $release();
    }

    public function test_alerts_need_three_consecutive_samples_and_clear_on_recovery(): void
    {
        $this->travelTo(now()->startOfMinute());
        $record = app(RecordTransferMetrics::class);
        $health = app(WorkerHealth::class);
        $health->heartbeat(true, true);
        $record->handle();
        for ($i = 0; $i < 3; $i++) {
            $this->travel(60)->seconds();
            $record->handle();
        }
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('alerts', ['offline'])
            ->assertJsonPath('points.2.alerts', [])->assertJsonPath('points.3.online', false)
            ->assertJsonPath('points.3.utilization', null);

        $this->travel(60)->seconds();
        $health->heartbeat(true, true);
        $record->handle();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('alerts', []);
        $this->travel(180)->seconds();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('alerts', null);
    }

    public function test_sustained_capacity_starvation_and_retry_spike_are_detected_from_fresh_samples(): void
    {
        $this->travelTo(now()->startOfMinute());
        $record = app(RecordTransferMetrics::class);
        $health = app(WorkerHealth::class);
        $measure = app(TransferMeasurement::class);
        for ($i = 0; $i < 4; $i++) {
            $health->heartbeat(true, true);
            $row = TelegramWorkerStatus::findOrFail(1);
            $snapshot = $row->transfer_snapshot;
            $snapshot['budget'] = 12;
            $snapshot['used'] = 11;
            $snapshot['queue_depth'] = ['ready' => 8, 'delayed' => 0, 'reserved' => 1];
            $snapshot['fairness']['sample_fresh'] = true;
            $snapshot['fairness']['starvation_risk'] = true;
            $row->forceFill(['transfer_snapshot' => $snapshot])->save();
            $record->handle();
            $this->travel(60)->seconds();
            for ($n = 0; $n < 5; $n++) {
                $measure->selected(120, true);
            }
        }
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->getJson(self::URL)->assertOk()->assertJsonPath('alerts', ['pressure', 'starvation', 'retry_spike']);
    }

    public function test_missing_signal_is_not_logged_as_recovery_and_histogram_overflow_is_unknown(): void
    {
        $this->travelTo(now()->startOfMinute());
        $measure = app(TransferMeasurement::class);
        $measure->selected(90000, false);
        $this->assertSame(['p50' => null, 'p95' => null, 'p99' => null], $measure->snapshot()['selected_age_seconds']);
        $this->assertSame(1, $measure->snapshot()['age_overflow_count']);
        $record = app(RecordTransferMetrics::class);
        $health = app(WorkerHealth::class);
        for ($i = 0; $i < 3; $i++) {
            $health->heartbeat(true, true);
            $row = TelegramWorkerStatus::findOrFail(1);
            $snapshot = $row->transfer_snapshot;
            $snapshot['used'] = 11;
            $snapshot['budget'] = 12;
            $snapshot['queue_depth'] = ['ready' => 10, 'delayed' => 0, 'reserved' => 1];
            $row->forceFill(['transfer_snapshot' => $snapshot])->save();
            $record->handle();
            $this->travel(60)->seconds();
        }
        Log::spy();
        // Queue depth is unavailable in the test transport, not zero.
        $health->heartbeat(true, true);
        $record->handle();
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->getJson(self::URL)->assertOk()->assertJsonPath('alerts', [])
            ->assertJsonFragment(['unknown' => ['pressure', 'starvation']]);
        Log::shouldNotHaveReceived('info', ['Telegram transfer monitoring alert cleared.', ['kind' => 'pressure']]);
        $this->travel(60)->seconds();
        $health->heartbeat(true, true);
        $row = TelegramWorkerStatus::findOrFail(1);
        $snapshot = $row->transfer_snapshot;
        $snapshot['queue_depth'] = ['ready' => 0, 'delayed' => 0, 'reserved' => 0];
        $row->forceFill(['transfer_snapshot' => $snapshot])->save();
        $record->handle();
        Log::shouldHaveReceived('info')->once()
            ->with('Telegram transfer monitoring alert cleared.', ['kind' => 'pressure']);
    }

    public function test_route_history_retains_only_safe_summary_and_no_ipc_observations(): void
    {
        $this->travelTo(now()->startOfMinute());
        $policy = app(AdaptiveWorkerCapacity::class);
        TelegramWorkerSettings::query()->forceCreate(['id' => 1, 'resource_mode' => 'adaptive']);
        $policy->setMode('adaptive');
        $proxy = TelegramProxy::factory()->create(['host' => 'private-route.test', 'username' => 'private-fixture', 'password' => 'fixture-secret']);
        $account = TelegramAccount::factory()->bot()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => 'bot', 'telegram_account_id' => $account->id, 'user_id' => $account->user_id, 'telegram_proxy_id' => $proxy->id,
        ]);
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($connection);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        app(WorkerHealth::class)->heartbeat(true, true);
        app(RecordTransferMetrics::class)->handle();

        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->getJson(self::URL)->assertOk()
            ->assertJsonPath('points.0.route_health.routes.0.state', 'open')
            ->assertJsonPath('points.0.route_health.routes.0.route', substr($scope['route'], 0, 12))
            ->assertJsonMissingPath('points.0.route_health.personal_observations')
            ->assertDontSee('private-route.test')->assertDontSee('fixture-secret');
    }

    public function test_retention_prunes_only_expired_samples_in_bounded_batches(): void
    {
        $this->freezeTime();
        config(['telegram.worker.metrics_retention_days' => 7]);
        DB::table('telegram_transfer_metrics')->insert([
            ['bucket' => now()->subDays(8)->timestamp, 'metrics' => '{}'],
            ['bucket' => now()->subDays(6)->timestamp, 'metrics' => '{}'],
        ]);
        $this->artisan('telegram:transfer-metrics', ['--prune' => true])->assertSuccessful();
        $this->assertDatabaseCount('telegram_transfer_metrics', 1);
        $this->assertDatabaseHas('telegram_transfer_metrics', ['bucket' => now()->subDays(6)->timestamp]);
    }
}
