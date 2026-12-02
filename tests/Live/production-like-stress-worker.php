<?php

use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\OperationLease;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Revolt\EventLoop;
use Tests\Live\ProductionLikeIsolation;
use Tests\Live\QaStressRuntime;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
if (getenv('ROXI_QA_STRESS') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'synthetic') {
    throw new RuntimeException('Synthetic stress mode required.');
}
$lock = new WorkerLock('qa-stress-worker', 30);
if (! $lock->acquire()) {
    throw new RuntimeException('QA worker lock held.');
}
$health = app(WorkerHealth::class);
try {
    if (! in_array('--resume', $argv, true)) {
        $identities = [];
        $credentials = [];
        $account = TelegramAccount::factory()->system()->create();
        foreach (range(0, 7) as $index) {
            $password = bin2hex(random_bytes(24));
            $user = User::factory()->create(['email' => "stress-$index@qa.invalid", 'password' => Hash::make($password)]);
            $connection = TelegramConnection::factory()->group()->create(['user_id' => $user->id, 'telegram_account_id' => $account->id, 'method' => 'invite',
                'chat_id' => -1000000000101 - $index, 'chat_username' => null, 'chat_type' => 'channel']);
            $identities[] = ['userId' => $user->id, 'connectionId' => $connection->id];
            $credentials[] = ['email' => $user->email, 'password' => $password];
        }
        file_put_contents($root.'/ready.tmp', json_encode(compact('identities', 'credentials'), JSON_THROW_ON_ERROR));
        rename($root.'/ready.tmp', $root.'/ready.json');
    }
    $runtime = new QaStressRuntime(TelegramConnection::query()->pluck('chat_id')->map(fn ($id) => (int) $id)->all(), $root);
    $app->instance(RoxiRuntime::class, $runtime);
    $health->register(true);
    $health->heartbeat(true, true);
    $consumer = app(TelegramQueueConsumer::class);
    $lease = app(OperationLease::class);
    $duplicated = [];
    $tick = EventLoop::repeat(0.05, static function () use ($consumer, &$duplicated): void {
        $consumer->tick();
        // Inject real duplicate queue deliveries while the original jobs own
        // their leases. Completed/uncertain operations are not re-published.
        foreach (FileOperation::query()->whereIn('status', ['uploading', 'downloading'])->whereNotNull('lease_token')->pluck('id') as $id) {
            if (! isset($duplicated[$id])) {
                $duplicated[$id] = true;
                TelegramOperationJob::dispatch($id);
                TelegramOperationJob::dispatch($id);
            }
        }
    });
    $heartbeat = EventLoop::repeat(3, static function () use ($health, $lease, $lock): void {
        if (! $lock->refresh() || ! $lease->refresh()) {
            throw new RuntimeException('Stress worker lost lease.');
        }
        $health->heartbeat(true, true);
    });
    if (in_array('--resume', $argv, true)) {
        touch($root.'/worker-resumed');
    }
    while (! is_file($root.'/stop')) {
        \Amp\delay(0.2);
    }
    $deadline = microtime(true) + 30;
    while ((! $consumer->isDrained() || Queue::connection('redis')->size('telegram') !== 0) && microtime(true) < $deadline) {
        \Amp\delay(0.2);
    }
    $consumer->stop();
    EventLoop::cancel($tick);
    EventLoop::cancel($heartbeat);
    if (! $consumer->isDrained() || Queue::connection('redis')->size('telegram') !== 0) {
        throw new RuntimeException('Stress queue failed to drain.');
    }
    file_put_contents($root.'/stress-summary.json', json_encode([...$runtime->summary(), 'duplicateDeliveries' => count($duplicated) * 2], JSON_THROW_ON_ERROR));
} finally {
    $health->markStopped();
    $lock->release();
}
