<?php

namespace Tests\Feature\Telegram;

use App\Domains\Files\Models\FileOperation;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OperationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_requeues_abandoned_work_but_preserves_live_owners_and_unknown_uploads(): void
    {
        $this->freezeTime();
        $pending = FileOperation::factory()->create(['status' => 'pending', 'updated_at' => now()->subMinutes(5)]);
        $unknown = FileOperation::factory()->create([
            'operation' => 'upload', 'status' => 'uploading', 'updated_at' => now()->subMinutes(5),
            'metadata' => ['send_started_at' => now()->subMinutes(5)->toIso8601String()],
        ]);
        $live = FileOperation::factory()->create(['status' => 'pending', 'updated_at' => now()->subMinutes(5)]);
        $live->forceFill(['lease_token' => 'live-owner', 'lease_expires_at' => now()->addMinutes(2)])->save();
        Queue::fake([TelegramOperationJob::class]);

        $this->artisan('telegram:recover-operations')->assertSuccessful();

        Queue::assertPushed(TelegramOperationJob::class, fn ($job): bool => $job->operationId === $pending->id);
        Queue::assertNotPushed(TelegramOperationJob::class, fn ($job): bool => in_array($job->operationId, [$live->id, $unknown->id], true));
        $this->assertSame('needs_review', $unknown->fresh()->status->value);
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        Queue::assertPushed(TelegramOperationJob::class, 1);
    }

    public function test_queue_outage_does_not_prevent_retirement_of_later_uncertain_operations(): void
    {
        $this->freezeTime();
        $pending = FileOperation::factory()->create(['status' => 'pending', 'updated_at' => now()->subMinutes(5)]);
        $unknown = FileOperation::factory()->create([
            'operation' => 'upload', 'status' => 'uploading', 'updated_at' => now()->subMinutes(5),
            'metadata' => ['send_started_at' => now()->subMinutes(5)->toIso8601String()],
        ]);
        $last = FileOperation::factory()->create(['status' => 'pending', 'updated_at' => now()->subMinutes(5)]);
        $queue = \Mockery::mock(\Illuminate\Contracts\Queue\Queue::class);
        $queue->shouldReceive('push')->twice()->andThrow(new \RuntimeException('Synthetic queue unavailable'));
        Queue::shouldReceive('connection')->with('redis')->twice()->andReturn($queue);
        $this->artisan('telegram:recover-operations')->assertFailed();
        $this->assertSame('needs_review', $unknown->fresh()->status->value);
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->assertSame('pending', $last->fresh()->status->value);
    }

    public function test_recovery_fences_abandoned_retirement_and_exhausted_probe_without_queueing_delete(): void
    {
        $this->freezeTime();
        $proof = ['remote_delete_started_at' => now()->subMinutes(5)->toIso8601String(), 'copy_id' => 1, 'target_id' => 2];
        $unknown = FileOperation::factory()->create(['operation' => 'delete', 'status' => 'processing', 'updated_at' => now()->subMinutes(5), 'metadata' => ['storage_retirement' => $proof]]);
        $exhausted = FileOperation::factory()->create(['operation' => 'delete', 'status' => 'processing', 'updated_at' => now()->subMinutes(5), 'metadata' => ['storage_retirement' => $proof + ['review_requested' => true, 'review_attempts' => 3, 'review_limit' => 3]]]);
        $due = FileOperation::factory()->create(['operation' => 'delete', 'status' => 'retrying', 'updated_at' => now()->subMinutes(5), 'available_at' => now()->subMinute(), 'metadata' => ['storage_retirement' => $proof + ['review_requested' => true, 'review_attempts' => 1, 'review_limit' => 3]]]);
        $future = FileOperation::factory()->create(['operation' => 'delete', 'status' => 'retrying', 'updated_at' => now()->subMinutes(5), 'available_at' => now()->addMinute(), 'metadata' => ['storage_retirement' => $proof + ['review_requested' => true, 'review_attempts' => 1, 'review_limit' => 3]]]);
        Queue::fake([TelegramOperationJob::class]);
        $this->artisan('telegram:recover-operations')->assertSuccessful();
        foreach ([$unknown, $exhausted] as $operation) {
            $this->assertSame('needs_review', $operation->fresh()->status->value);
            $this->assertSame('inconclusive', $operation->fresh()->metadata['storage_retirement']['observation']);
            $this->assertArrayNotHasKey('review_requested', $operation->fresh()->metadata['storage_retirement']);
        }
        $this->assertSame('pending', $due->fresh()->status->value);
        $this->assertTrue($due->fresh()->metadata['storage_retirement']['review_requested']);
        $this->assertSame('retrying', $future->fresh()->status->value);
        Queue::assertPushed(TelegramOperationJob::class, 1);
        Queue::assertPushed(TelegramOperationJob::class, fn ($job) => $job->operationId === $due->id);
    }
}
