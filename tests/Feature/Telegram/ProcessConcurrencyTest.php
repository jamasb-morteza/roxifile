<?php

namespace Tests\Feature\Telegram;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Contracts\TelegramStorageDriver;
use App\Domains\Telegram\Data\TelegramUploadResult;
use App\Domains\Telegram\Drivers\FakeTelegramStorageDriver;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Models\TelegramWorkerStatus;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\FairTelegramQueue;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TelegramUploadStreamBridge;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
use App\Domains\Telegram\Services\AmpTelegramHttpHandler;
use App\Domains\Telegram\Services\RoxiProvisioningService;
use App\Domains\Telegram\StorageManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class ProcessConcurrencyTest extends TestCase
{
    private ?string $schema = null;

    private ?string $barriers = null;

    /** @var list<int> */
    private array $children = [];

    private ?string $queueName = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('ROXIFILE_PROCESS_TESTS') !== '1') {
            $this->markTestSkipped('Opt-in: dedicated PostgreSQL test database and Redis are required.');
        }
        $database = getenv('ROXIFILE_TEST_PG_DATABASE') ?: 'roxifile_concurrency_test';
        if (! str_ends_with($database, '_test')) {
            $this->fail('Process tests require a dedicated database ending in _test.');
        }
        $this->schema = 'concurrency_'.strtolower(Str::random(12));
        $this->barriers = sys_get_temp_dir().'/roxifile-'.$this->schema;
        mkdir($this->barriers, 0700);
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.host' => getenv('ROXIFILE_TEST_PG_HOST') ?: '127.0.0.1',
            'database.connections.pgsql.port' => getenv('ROXIFILE_TEST_PG_PORT') ?: '55432',
            'database.connections.pgsql.database' => $database,
            'database.connections.pgsql.username' => getenv('ROXIFILE_TEST_PG_USERNAME') ?: 'postgres',
            'database.connections.pgsql.password' => getenv('ROXIFILE_TEST_PG_PASSWORD') ?: '',
            'database.connections.pgsql.search_path' => $this->schema,
            'database.redis.default.url' => null,
            'database.redis.default.host' => getenv('ROXIFILE_TEST_REDIS_HOST') ?: '127.0.0.1',
            'database.redis.default.port' => getenv('ROXIFILE_TEST_REDIS_PORT') ?: '56379',
            'database.redis.default.password' => getenv('ROXIFILE_TEST_REDIS_PASSWORD') ?: null,
            'database.redis.default.database' => 0,
            'database.redis.options.prefix' => $this->schema.':',
            'cache.default' => 'redis', 'cache.stores.redis.connection' => 'default',
            'cache.stores.redis.lock_connection' => 'default',
            'cache.prefix' => $this->schema,
            'queue.connections.redis.driver' => 'redis', 'queue.connections.redis.retry_after' => 1,
        ]);
        DB::purge('pgsql');
        Redis::purge('default');
        DB::statement('CREATE SCHEMA '.$this->schema);
        $this->artisan('migrate', ['--database' => 'pgsql', '--force' => true, '--no-interaction' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
        if ($this->schema !== null) {
            if ($this->queueName !== null) {
                Queue::connection('redis')->clear($this->queueName);
            }
            DB::purge('pgsql');
            DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
            if ($this->barriers !== null) {
                foreach (glob($this->barriers.'/*') ?: [] as $path) {
                    unlink($path);
                }
                rmdir($this->barriers);
            }
        }
        parent::tearDown();
    }

    public function test_reserved_job_redelivery_in_a_second_process_cannot_start_a_second_transfer(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        $file = File::factory()->create(['user_id' => $connection->user_id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id]);
        $path = 'telegram-upload/'.$this->schema;
        Storage::disk('local')->put($path, 'bytes');
        $operation = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id,
            'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id,
            'operation' => 'upload', 'status' => 'pending', 'metadata' => ['temp_path' => $path],
        ]);
        $driver = new FakeTelegramStorageDriver;
        $barriers = $this->barriers;
        $driver->duringUpload = function () use ($barriers): void {
            file_put_contents($barriers.'/transfers', "transfer\n", FILE_APPEND | LOCK_EX);
            file_put_contents($barriers.'/started', 'yes');
            $this->awaitFile($barriers.'/release');
        };
        $this->app->bind(StorageManager::class, fn () => new class($driver) extends StorageManager
        {
            public function __construct(private readonly FakeTelegramStorageDriver $driver) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $this->driver;
            }
        });
        $this->queueName = 'isolated-'.$this->schema;
        Queue::connection('redis')->push(new TelegramOperationJob($operation->id), '', $this->queueName);
        $first = $this->forkConsumer();
        $this->awaitFile($barriers.'/started');
        // Advance RedisQueue's reservation clock without waiting 90 real seconds.
        $this->travel(3)->seconds();
        $second = $this->forkConsumer();
        $this->assertChildSucceeded($second);
        $this->assertSame("transfer\n", file_get_contents($barriers.'/transfers'));
        file_put_contents($barriers.'/release', 'yes');
        $this->assertChildSucceeded($first);
        DB::purge('pgsql');
        $this->assertSame('completed', $operation->fresh()->status->value);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_expired_runtime_owner_cannot_refresh_or_release_the_new_owners_redis_lock(): void
    {
        $name = 'runtime-'.$this->schema;
        $first = new WorkerLock($name, 1);
        $this->assertTrue($first->acquire());
        // Redis expiration uses server time, independently of Carbon.
        usleep(1_100_000);
        $second = new WorkerLock($name, 10);
        $this->assertTrue($second->acquire());
        $this->assertFalse($first->refresh());
        $first->release();
        $this->assertFalse((new WorkerLock($name, 10))->acquire());
        $this->assertTrue($second->refresh());
        $second->release();
    }

    public function test_queue_consumer_enforces_the_limit_and_drains_before_stopping(): void
    {
        $this->queueName = 'isolated-'.$this->schema;
        config(['telegram.worker.queue' => $this->queueName, 'telegram.worker.max_concurrent_operations' => 2]);
        for ($number = 0; $number < 3; $number++) {
            Queue::connection('redis')->push(new ConcurrentQueueProbe, '', $this->queueName);
        }
        ConcurrentQueueProbe::$peak = 0;
        ConcurrentQueueProbe::$active = 0;
        $consumer = app(TelegramQueueConsumer::class);

        $consumer->tick();
        $consumer->tick();
        $this->assertFalse($consumer->isDrained());
        $consumer->stop();
        \Amp\delay(0.1);
        $consumer->tick();

        $this->assertTrue($consumer->isDrained());
        $this->assertSame(2, ConcurrentQueueProbe::$peak);
        $this->assertSame(1, Queue::connection('redis')->size($this->queueName));
    }

    public function test_scheduler_serves_tus_before_backlogged_redis_jobs_can_monopolize_the_worker(): void
    {
        $this->queueName = 'scheduler-'.$this->schema;
        config([
            'telegram.worker.queue' => $this->queueName,
            'telegram.worker.max_concurrent_operations' => 1,
            'telegram.worker.transfer_budget' => 6,
            'resumable-upload.enabled' => true,
            'resumable-upload.allow_plaintext' => true,
            'resumable-upload.forward_enabled' => true,
            'resumable-upload.parallel_parts' => 4,
        ]);
        $owner = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'user_id' => $owner->id, 'telegram_account_id' => TelegramAccount::factory()->system()->create()->id,
        ]);
        $url = $this->actingAs($owner)->call('POST', '/files/tus', [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_LENGTH' => '8',
            'HTTP_UPLOAD_METADATA' => 'connection_id '.base64_encode((string) $connection->id).',filename '.base64_encode('scheduler.bin'),
            'CONTENT_LENGTH' => '0',
        ], '')->assertCreated()->headers->get('Location');
        $this->call('PATCH', $url, [], [], [], [
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => '0',
            'CONTENT_TYPE' => 'application/offset+octet-stream', 'CONTENT_LENGTH' => '8',
        ], 'abcdefgh')->assertNoContent();

        $scheduler = app(WorkerTransferScheduler::class);
        $held = [
            $scheduler->acquire($scheduler::DOWNLOAD, $owner->id),
            $scheduler->acquire($scheduler::MUSIC, $owner->id),
        ];
        $transport = $this->mock(MadelineProtoPartTransport::class);
        $transport->shouldReceive('sendWindow')->once()->andReturnUsing(function ($connection, $run) use ($scheduler): bool {
            return $run(123456, -4, str_repeat('a', 64), function ($method, $args) use ($scheduler): bool {
                $this->assertSame(2, $scheduler->usage()['tus']);
                $this->assertSame(2, ResumableUpload::query()->sole()->telegram_lease_slots);
                $this->assertSame('abcdefgh', $args['bytes']);

                return true;
            });
        });
        for ($i = 0; $i < 3; $i++) {
            Queue::connection('redis')->push(new ConcurrentQueueProbe, '', $this->queueName);
        }
        $consumer = app(TelegramQueueConsumer::class);
        $consumer->tick();
        \Amp\delay(0.06);
        $this->assertSame(2, Queue::connection('redis')->size($this->queueName));
        $consumer->tick();
        \Amp\delay(0.06);
        $this->assertSame('parts_ready', ResumableUpload::query()->sole()->telegram_state);
        $this->assertSame(2, Queue::connection('redis')->size($this->queueName));
        $consumer->tick();
        \Amp\delay(0.06);
        $this->assertSame(1, Queue::connection('redis')->size($this->queueName));
        $consumer->stop();
        $this->assertFalse($consumer->shouldExit());
        foreach ($held as $release) {
            $release();
        }
        $this->assertTrue($consumer->shouldExit());
        $this->assertTrue($scheduler->isIdle());
    }

    public function test_fair_redis_selection_bypasses_saturated_tenant_without_consuming_attempts_and_scans_beyond_head(): void
    {
        $this->queueName = 'fair-'.$this->schema;
        $first = FileOperation::factory()->create(['operation' => 'upload']);
        $second = FileOperation::factory()->create(['operation' => 'download']);
        $queue = Queue::connection('redis');
        for ($i = 0; $i < 140; $i++) {
            $queue->push(new TelegramOperationJob($first->id), '', $this->queueName);
        }
        $queue->push(new TelegramOperationJob($second->id), '', $this->queueName);
        $key = $queue->getQueue($this->queueName);
        $raw = $queue->getConnection()->lindex($key, 0);
        $this->assertSame(['kind' => 'operation', 'id' => $first->id], json_decode($raw, true)['roxi_schedule']);
        // Emulate pre-rollout envelopes: do not rely on new hints for fairness.
        $legacy = json_decode($raw, true);
        unset($legacy['roxi_schedule']);
        $queue->getConnection()->lset($key, 0, json_encode($legacy, JSON_THROW_ON_ERROR));
        $scheduler = app(WorkerTransferScheduler::class);
        $selector = app(FairTelegramQueue::class);
        $one = $scheduler->retainQueueOwner($first->user_id);
        $two = $scheduler->retainQueueOwner($first->user_id);
        try {
            $this->assertNull($selector->pop($queue, $this->queueName, $scheduler));
            $selected = $selector->pop($queue, $this->queueName, $scheduler);
            $this->assertSame($second->user_id, $selected['owner']);
            $this->assertSame(1, $selected['job']->attempts());
            $this->assertSame(140, $queue->pendingSize($this->queueName));
            config(['telegram.worker.queue' => $this->queueName]);
            app(WorkerHealth::class)->heartbeat(true, true);
            $snapshot = TelegramWorkerStatus::findOrFail(1)->transfer_snapshot;
            $this->assertSame(['ready' => 140, 'delayed' => 0, 'reserved' => 1], $snapshot['queue_depth']);
            $this->assertSame(1, $snapshot['fairness']['selected']);
            $this->assertSame(1, $snapshot['fairness']['owner_blocked_polls']);
            $this->assertTrue($snapshot['fairness']['sample_fresh']);
            $owners = collect($snapshot['fairness']['owners'])->keyBy('owner_id');
            $this->assertSame($snapshot['fairness']['sample_size'] - 1, $owners[$first->user_id]['blocked']);
            $this->assertSame(1, $owners[$second->user_id]['ready']);
            $this->assertSame(0, $owners[$second->user_id]['blocked']);

            $this->assertSame(1, $queue->reservedSize($this->queueName));
            $this->assertSame(0, json_decode($queue->getConnection()->lindex($key, 0), true)['attempts']);
            $selected['job']->delete();
        } finally {
            $one();
            $two();
        }
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($first->user_id, $selected['owner']);
        $this->assertSame(1, $selected['job']->attempts());
        $selected['job']->delete();
        $this->assertSame(139, $queue->size($this->queueName));
    }

    public function test_fair_redis_priority_ages_bulk_work_and_preserves_delayed_and_reserved_recovery(): void
    {
        $this->queueName = 'priority-'.$this->schema;
        config(['queue.connections.redis.retry_after' => 5]);
        $owner = User::factory()->create();
        $bulk = FileOperation::factory()->create(['user_id' => $owner->id, 'operation' => 'upload']);
        $interactive = FileOperation::factory()->create(['user_id' => $owner->id, 'operation' => 'download']);
        $queue = Queue::connection('redis');
        $selector = app(FairTelegramQueue::class);
        $scheduler = app(WorkerTransferScheduler::class);
        $this->freezeTime();
        $bulkId = $queue->push(new TelegramOperationJob($bulk->id), '', $this->queueName);
        $interactiveId = $queue->push(new TelegramOperationJob($interactive->id), '', $this->queueName);
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($interactiveId, $selected['job']->getJobId());
        $selected['job']->release(60);
        $this->assertSame(1, $queue->delayedSize($this->queueName));
        $this->travel(31)->seconds();
        $newId = $queue->push(new TelegramOperationJob($interactive->id), '', $this->queueName);
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($bulkId, $selected['job']->getJobId(), 'Aged bulk must not be overtaken.');
        $this->assertSame(1, $selected['job']->attempts());
        // Simulate process loss: leave the reserved delivery to expire.
        $this->travel(6)->seconds();
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($newId, $selected['job']->getJobId());
        $selected['job']->delete();
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($bulkId, $selected['job']->getJobId());
        $this->assertSame(2, $selected['job']->attempts());
        $selected['job']->delete();
        $this->assertNull($selector->pop($queue, $this->queueName, $scheduler));
        $this->travel(25)->seconds();
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($interactiveId, $selected['job']->getJobId());
        $this->assertSame(2, $selected['job']->attempts());
        $selected['job']->delete();
        $this->assertSame(0, $queue->size($this->queueName));
        $measurement = app(TransferMeasurement::class)->snapshot();
        $this->assertSame(2, $measurement['retry_deliveries']);
        $this->assertSame(5, $measurement['selected_age_count']);
    }

    public function test_fair_redis_adaptive_circuit_defers_payloads_without_attempts_but_drains_active_bridge(): void
    {
        $this->freezeTime();
        $this->queueName = 'adaptive-'.$this->schema;
        $owner = User::factory()->create();
        $bulk = FileOperation::factory()->create(['user_id' => $owner->id, 'operation' => 'download']);
        $upload = FileOperation::factory()->create(['user_id' => $owner->id, 'operation' => 'upload']);
        $queue = Queue::connection('redis');
        $bulkId = $queue->push(new TelegramOperationJob($bulk->id), '', $this->queueName);
        $uploadId = $queue->push(new TelegramOperationJob($upload->id), '', $this->queueName);
        $scheduler = app(WorkerTransferScheduler::class);
        $selector = app(FairTelegramQueue::class);
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $bridge = app(TelegramUploadStreamBridge::class);
        $bridge->begin($upload->id, 8);
        try {
            foreach (['network', 'timeout', 'network'] as $kind) {
                $policy->failure($kind);
            }
            $selected = $selector->pop($queue, $this->queueName, $scheduler);
            $this->assertSame($uploadId, $selected['job']->getJobId());
            $selected['job']->delete();
            $this->assertNull($selector->pop($queue, $this->queueName, $scheduler));
            $this->assertSame(1, $queue->size($this->queueName));
            $this->assertSame(2, ((array) $scheduler->snapshot()['backpressure'])['queue.circuit_open']);
            $this->travel(30)->seconds();
            $selected = $selector->pop($queue, $this->queueName, $scheduler);
            $this->assertSame($bulkId, $selected['job']->getJobId());
            $this->assertSame(1, $selected['job']->attempts());
            $selected['job']->delete();
            $this->assertSame(0, $queue->size($this->queueName));
        } finally {
            $bridge->finish($upload->id);
        }
    }

    public function test_fair_redis_route_circuit_keeps_healthy_proxy_eligible_without_consuming_blocked_attempt(): void
    {
        $this->freezeTime();
        $this->queueName = 'route-health-'.$this->schema;
        $firstProxy = TelegramProxy::factory()->create(['host' => 'first.test']);
        $secondProxy = TelegramProxy::factory()->create(['host' => 'second.test']);
        $connections = [];
        foreach ([$firstProxy, $secondProxy] as $proxy) {
            $account = TelegramAccount::factory()->bot()->create();
            $connections[] = TelegramConnection::factory()->connected()->create([
                'user_id' => $account->user_id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Bot, 'telegram_proxy_id' => $proxy->id,
            ]);
        }
        $queue = Queue::connection('redis');
        $ids = [];
        foreach ($connections as $connection) {
            $operation = FileOperation::factory()->create(['user_id' => $connection->user_id,
                'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id,
                'operation' => 'download']);
            $ids[] = $queue->push(new TelegramOperationJob($operation->id), '', $this->queueName);
        }
        $policy = app(AdaptiveWorkerCapacity::class);
        $policy->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($connections[0]);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $scheduler = app(WorkerTransferScheduler::class);
        $selector = app(FairTelegramQueue::class);
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($ids[1], $selected['job']->getJobId());
        $selected['job']->delete();
        $this->assertNull($selector->pop($queue, $this->queueName, $scheduler));
        $this->assertSame('closed', $policy->state());
        $this->assertSame(1, $queue->pendingSize($this->queueName));
        $this->assertSame(0, json_decode($queue->getConnection()->lindex($queue->getQueue($this->queueName), 0), true)['attempts']);
        $this->travel(30)->seconds();
        $selected = $selector->pop($queue, $this->queueName, $scheduler);
        $this->assertSame($ids[0], $selected['job']->getJobId());
        $this->assertSame(1, $selected['job']->attempts());
        $selected['job']->delete();
        $this->assertSame(0, $queue->size($this->queueName));
    }

    public function test_fair_redis_copy_checks_source_circuit_without_blocking_staged_or_foreign_sources(): void
    {
        $this->freezeTime();
        $this->queueName = 'copy-source-'.$this->schema;
        $owner = User::factory()->create();
        $connections = [];
        foreach (['source.test', 'destination.test'] as $host) {
            $account = TelegramAccount::factory()->bot()->create(['user_id' => $owner->id]);
            $connections[] = TelegramConnection::factory()->connected()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Bot, 'telegram_proxy_id' => TelegramProxy::factory()->create(['host' => $host])->id,
            ]);
        }
        [$sourceConnection, $destination] = $connections;
        $source = File::factory()->uploaded()->create([
            'user_id' => $owner->id, 'telegram_connection_id' => $sourceConnection->id,
            'telegram_account_id' => $sourceConnection->telegram_account_id,
        ]);
        $foreign = File::factory()->uploaded()->create([
            'telegram_connection_id' => $sourceConnection->id, 'telegram_account_id' => $sourceConnection->telegram_account_id,
        ]);
        $queue = Queue::connection('redis');
        Storage::fake('local');
        Storage::disk('local')->put('telegram-upload/staged-copy', 'fixture');
        $ids = [];
        foreach ([['source_file_id' => $source->id], ['source_file_id' => $source->id, 'temp_path' => 'telegram-upload/staged-copy'],
            ['source_file_id' => $foreign->id], ['source_file_id' => $source->id, 'temp_path' => 'telegram-upload/missing-copy']] as $metadata) {
            $operation = FileOperation::factory()->create([
                'user_id' => $owner->id, 'telegram_connection_id' => $destination->id,
                'telegram_account_id' => $destination->telegram_account_id, 'operation' => 'copy', 'metadata' => $metadata,
            ]);
            $ids[] = $queue->push(new TelegramOperationJob($operation->id), '', $this->queueName);
        }
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($sourceConnection);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $selector = app(FairTelegramQueue::class);
        $scheduler = app(WorkerTransferScheduler::class);

        foreach ([$ids[1], $ids[2]] as $id) {
            $selected = $selector->pop($queue, $this->queueName, $scheduler);
            $this->assertSame($id, $selected['job']->getJobId());
            $selected['job']->delete();
        }
        $this->assertNull($selector->pop($queue, $this->queueName, $scheduler));
        $this->assertSame(2, $queue->pendingSize($this->queueName));
        $this->assertSame(0, json_decode($queue->getConnection()->lindex($queue->getQueue($this->queueName), 0), true)['attempts']);
        $this->travel(30)->seconds();
        foreach ([$ids[0], $ids[3]] as $id) {
            $selected = $selector->pop($queue, $this->queueName, $scheduler);
            $this->assertSame($id, $selected['job']->getJobId());
            $this->assertSame(1, $selected['job']->attempts());
            $selected['job']->delete();
        }
    }

    public function test_fair_redis_admits_approved_bot_fallback_after_restoring_route_state(): void
    {
        $this->freezeTime();
        $this->queueName = 'fallback-'.$this->schema;
        $primary = TelegramProxy::factory()->create(['host' => 'primary.test']);
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $account = TelegramAccount::factory()->bot()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'user_id' => $account->user_id, 'telegram_account_id' => $account->id,
            'method' => TelegramMethod::Bot, 'telegram_proxy_id' => $primary->id,
        ]);
        $operation = FileOperation::factory()->create(['user_id' => $connection->user_id,
            'telegram_connection_id' => $connection->id, 'telegram_account_id' => $account->id, 'operation' => 'download']);
        $queue = Queue::connection('redis');
        $id = $queue->push(new TelegramOperationJob($operation->id), '', $this->queueName);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $health = app(TransferRouteHealth::class);
        $scope = $health->scope($connection);
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $restored = new TransferRouteHealth;
        app()->instance(TransferRouteHealth::class, $restored);
        $this->assertFalse($restored->allows($scope));
        $this->assertSame('fallback.test', $restored->botSelection($connection)['proxy']['host']);
        $selected = app(FairTelegramQueue::class)->pop($queue, $this->queueName, app(WorkerTransferScheduler::class));
        $this->assertSame($id, $selected['job']->getJobId());
        $this->assertSame(1, $selected['job']->attempts());
        $selected['job']->delete();
        $this->assertSame(0, $queue->size($this->queueName));
    }

    public function test_fair_redis_live_bridge_priority_is_bounded_and_other_tenants_receive_a_turn(): void
    {
        $this->queueName = 'bridge-fair-'.$this->schema;
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $bulk = FileOperation::factory()->create(['user_id' => $other->id, 'operation' => 'download']);
        $upload = FileOperation::factory()->create(['user_id' => $owner->id, 'operation' => 'upload']);
        $queue = Queue::connection('redis');
        $bulkId = $queue->push(new TelegramOperationJob($bulk->id), '', $this->queueName);
        $urgentIds = [];
        for ($i = 0; $i < 3; $i++) {
            $urgentIds[] = $queue->push(new TelegramOperationJob($upload->id), '', $this->queueName);
        }
        $bridge = app(TelegramUploadStreamBridge::class);
        $bridge->begin($upload->id, 8);
        $scheduler = app(WorkerTransferScheduler::class);
        $selector = app(FairTelegramQueue::class);
        try {
            foreach ([$urgentIds[0], $urgentIds[1], $bulkId, $urgentIds[2]] as $id) {
                $selected = $selector->pop($queue, $this->queueName, $scheduler);
                $this->assertSame($id, $selected['job']->getJobId());
                $selected['job']->delete();
            }
        } finally {
            $bridge->finish($upload->id);
        }
        $this->assertSame(0, $queue->size($this->queueName));
    }

    public function test_two_invite_codes_for_the_same_target_cannot_both_connect(): void
    {
        $account = TelegramAccount::factory()->create(['method' => 'roxi', 'is_system' => true]);
        $service = app(RoxiProvisioningService::class);
        $codes = [];
        for ($number = 0; $number < 2; $number++) {
            $connection = TelegramConnection::factory()->create([
                'telegram_account_id' => $account->id, 'method' => 'invite', 'status' => 'pending', 'target_user_id' => 555,
            ]);
            $codes[] = $service->issueCode($connection);
        }
        $pids = [];
        foreach ($codes as $code) {
            DB::purge('pgsql');
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $this->awaitFile($this->barriers.'/invite-go');
                    $service->handleIncomingCode($code, 555, ['chat_id' => 555, 'chat_type' => 'private', 'chat_title' => 'Target', 'chat_username' => null]);
                    exit(0);
                } catch (Throwable $error) {
                    file_put_contents($this->barriers.'/error-'.getmypid(), $error->getMessage());
                    exit(1);
                }
            }
            if ($pid < 0) {
                $this->fail('Could not fork invite confirmation.');
            }
            $this->children[] = $pid;
            $pids[] = $pid;
        }
        file_put_contents($this->barriers.'/invite-go', 'yes');
        foreach ($pids as $pid) {
            $this->assertChildSucceeded($pid);
        }
        DB::purge('pgsql');
        $this->assertSame(1, TelegramConnection::query()->where('telegram_account_id', $account->id)->where('status', 'connected')->count());
        $this->assertSame(1, TelegramConnection::query()->where('telegram_account_id', $account->id)->where('status', 'error')->count());
    }

    public function test_bot_http_transport_yields_so_heartbeats_can_run_during_network_waits(): void
    {
        $server = \Amp\Socket\listen('127.0.0.1:0');
        $received = '';
        $serving = \Amp\async(function () use ($server, &$received): void {
            $socket = $server->accept();
            $headers = '';
            while (! str_contains($headers, "\r\n\r\n")) {
                $headers .= $socket->read();
            }
            [$head, $received] = explode("\r\n\r\n", $headers, 2);
            preg_match('/Content-Length: (\d+)/i', $head, $match);
            while (strlen($received) < (int) ($match[1] ?? 0)) {
                $received .= $socket->read();
            }
            \Amp\delay(0.05);
            $socket->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
            $socket->close();
        });
        $heartbeatRan = false;
        $heartbeat = \Amp\async(function () use (&$heartbeatRan): void {
            \Amp\delay(0.01);
            $heartbeatRan = true;
        });

        $handler = app(AmpTelegramHttpHandler::class);
        $url = 'http://'.$server->getAddress();
        Http::allowStrayRequests([$url]);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'streamed multipart bytes');
        rewind($stream);
        $response = Http::timeout(1)->setHandler($handler)
            ->attach('document', $stream, 'probe.txt')->post($url, ['chat_id' => 555]);

        $this->assertTrue($heartbeatRan, 'The network request must yield to the worker event loop.');
        $this->assertSame(200, $response->status());
        $this->assertSame('{}', $response->body());
        $this->assertStringContainsString('streamed multipart bytes', $received);
        $this->assertStringContainsString('name="chat_id"', $received);
        $serving->await();
        $heartbeat->await();
        $server->close();
    }

    public function test_http_upload_crosses_the_real_redis_queue_and_returns_the_same_bytes_after_background_download(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        $driver = new class($this->barriers) extends FakeTelegramStorageDriver
        {
            public function __construct(private readonly string $directory) {}

            public function upload(FileOperation $operation, File $file, string $tempPath, callable $onProgress): TelegramUploadResult
            {
                $result = parent::upload($operation, $file, $tempPath, $onProgress);
                file_put_contents($this->directory.'/remote-'.$result->telegramMessageId, file_get_contents($tempPath));

                return $result;
            }

            public function download(File $file, string $destinationPath): void
            {
                file_put_contents($destinationPath, file_get_contents($this->directory.'/remote-'.$file->telegram_message_id));
            }
        };
        $this->app->bind(StorageManager::class, fn () => new class($driver) extends StorageManager
        {
            public function __construct(private readonly FakeTelegramStorageDriver $driver) {}

            public function for(TelegramConnection $connection): TelegramStorageDriver
            {
                return $this->driver;
            }
        });
        $this->queueName = 'telegram';
        $bytes = 'HTTP through real Redis bytes';
        $upload = $this->actingAs($connection->user)->postJson('/files/upload', [
            'connection_id' => $connection->id,
            'file' => UploadedFile::fake()->createWithContent('queued.txt', $bytes),
        ])->assertAccepted()->assertJsonPath('status', 'pending');
        $this->assertChildSucceeded($this->forkConsumer($upload->json('operation_id')));
        DB::purge('pgsql');
        $fileId = $upload->json('file_id');
        $prepared = $this->postJson('/files/'.$fileId.'/prepare-download')->assertAccepted()->assertJsonPath('status', 'pending');
        $url = '/files/'.$fileId.'/download?operation_id='.$prepared->json('operation_id');
        $this->getJson($url)->assertConflict();
        $this->assertChildSucceeded($this->forkConsumer($prepared->json('operation_id')));
        DB::purge('pgsql');
        $response = $this->get($url)->assertOk();
        $this->assertSame($bytes, $response->streamedContent());
        $this->assertSame(hash('sha256', $bytes), File::query()->findOrFail($fileId)->checksum);
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $download = FileOperation::query()->findOrFail($prepared->json('operation_id'));
        Storage::disk('local')->delete($download->metadata['downloaded_path']);
    }

    public function test_parallel_http_uploads_cannot_oversubscribe_the_same_users_quota(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        File::factory()->uploaded()->create(['user_id' => $connection->user_id, 'size' => 90]);
        config(['telegram.storage.max_user_bytes' => 100]);
        $this->actingAs($connection->user);
        $this->queueName = 'telegram';
        $pids = [];
        for ($number = 0; $number < 2; $number++) {
            DB::purge('pgsql');
            Redis::purge('default');
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $this->awaitFile($this->barriers.'/quota-go');
                    $response = $this->postJson('/files/upload', [
                        'connection_id' => $connection->id,
                        'file' => UploadedFile::fake()->createWithContent('quota.txt', '123456'),
                    ]);
                    file_put_contents($this->barriers.'/quota-'.$number, (string) $response->status());
                    exit(0);
                } catch (Throwable $error) {
                    file_put_contents($this->barriers.'/error-'.getmypid(), $error->getMessage());
                    exit(1);
                }
            }
            if ($pid < 0) {
                $this->fail('Could not fork the quota request.');
            }
            $this->children[] = $pid;
            $pids[] = $pid;
        }
        file_put_contents($this->barriers.'/quota-go', 'yes');
        foreach ($pids as $pid) {
            $this->assertChildSucceeded($pid);
        }
        $statuses = [file_get_contents($this->barriers.'/quota-0'), file_get_contents($this->barriers.'/quota-1')];
        sort($statuses);
        $this->assertSame(['202', '422'], $statuses);
        DB::purge('pgsql');
        $this->assertSame(2, File::query()->where('user_id', $connection->user_id)->count());
        foreach (FileOperation::query()->cursor() as $operation) {
            Storage::disk('local')->delete($operation->metadata['temp_path']);
        }
    }

    public function test_bot_only_worker_renews_ownership_during_a_job_and_drains_after_sigterm(): void
    {
        $this->queueName = 'worker-'.$this->schema;
        $lockName = 'lock-'.$this->schema;
        config(['telegram.app_id' => null, 'telegram.api_hash' => null,
            'telegram.worker.queue' => $this->queueName, 'telegram.worker.lock' => $lockName,
            'telegram.worker.lock_ttl_seconds' => 2, 'telegram.worker.heartbeat_interval_seconds' => 1]);
        Queue::connection('redis')->push(new LongWorkerProbe($this->barriers), '', $this->queueName);
        DB::purge('pgsql');
        Redis::purge('default');
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $this->artisan('telegram:worker')->assertSuccessful();
                exit(0);
            } catch (Throwable $error) {
                file_put_contents($this->barriers.'/error-'.getmypid(), $error->getMessage());
                exit(1);
            }
        }
        if ($pid < 0) {
            $this->fail('Could not fork the worker lifecycle probe.');
        }
        $this->children[] = $pid;
        $this->awaitFile($this->barriers.'/worker-started');
        usleep(2_100_000);
        $intruder = new WorkerLock($lockName, 2);
        $acquired = $intruder->acquire();
        posix_kill($pid, SIGTERM);
        $this->assertChildSucceeded($pid);
        $intruder->release();

        $this->assertFalse($acquired, 'A yielding in-flight job must not let the runtime lock expire.');
        $this->assertFileExists($this->barriers.'/worker-finished');
        DB::purge('pgsql');
        $this->assertFalse(TelegramWorkerStatus::query()->findOrFail(1)->isRunning());
    }

    private function forkConsumer(?int $untilOperationId = null): int
    {
        DB::purge('pgsql');
        Redis::purge('default');
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Could not fork the isolated queue consumer.');
        }
        if ($pid === 0) {
            try {
                for ($delivery = 0; $delivery < 50; $delivery++) {
                    $job = Queue::connection('redis')->pop($this->queueName);
                    if ($job === null) {
                        throw new \RuntimeException('The isolated queue had no delivery.');
                    }
                    $job->fire();
                    if ($untilOperationId === null || FileOperation::query()->findOrFail($untilOperationId)->status->value === 'completed') {
                        exit(0);
                    }
                }
                throw new \RuntimeException('The isolated operation did not complete within the delivery limit.');
            } catch (Throwable $error) {
                file_put_contents($this->barriers.'/error-'.getmypid(), $error->getMessage());
                exit(1);
            }
        }
        $this->children[] = $pid;

        return $pid;
    }

    private function assertChildSucceeded(int $pid): void
    {
        $deadline = microtime(true) + 10;
        do {
            $finished = pcntl_waitpid($pid, $status, WNOHANG);
            if ($finished === $pid) {
                $this->children = array_values(array_diff($this->children, [$pid]));
                $errorFile = $this->barriers.'/error-'.$pid;
                $this->assertSame(0, pcntl_wexitstatus($status), is_file($errorFile) ? file_get_contents($errorFile) : 'Queue consumer failed.');

                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        $this->fail('Isolated queue consumer timed out.');
    }

    private function awaitFile(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException('Timed out waiting for the isolated transfer barrier.');
            }
            usleep(10_000);
        }
    }
}

class ConcurrentQueueProbe implements ShouldQueue
{
    public static int $active = 0;

    public static int $peak = 0;

    public function handle(): void
    {
        self::$active++;
        self::$peak = max(self::$peak, self::$active);
        \Amp\delay(0.02);
        self::$active--;
    }
}

class LongWorkerProbe implements ShouldQueue
{
    public function __construct(public readonly string $directory) {}

    public function handle(): void
    {
        file_put_contents($this->directory.'/worker-started', 'yes');
        \Amp\delay(2.3);
        file_put_contents($this->directory.'/worker-finished', 'yes');
    }
}
