<?php

namespace Tests\Feature\Telegram;

use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use App\Domains\Telegram\Runtime\AdaptiveWorkerCapacity;
use App\Domains\Telegram\Runtime\MadelineProtoFactory;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoPersonalTelegramSessionClient;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TransferRouteHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class PersonalPublicationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_publication_passes_verified_self_and_disallows_temporary_reconnect(): void
    {
        $account = TelegramAccount::factory()->create(['status' => TelegramAccountStatus::Connected]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'user_id' => $account->user_id,
            'telegram_account_id' => $account->id, 'chat_id' => 123456,
        ]);
        $deadline = new MadelineProtoTransferDeadline(30);
        $manager = Mockery::mock(PersonalTelegramRuntimeManager::class);
        $manager->shouldReceive('partOperation')->once()
            ->with(Mockery::on(fn ($actual) => $actual->is($account)), Mockery::type('callable'), 123456, $deadline, false)
            ->andReturnTrue();
        $transport = new MadelineProtoPartTransport(new RoxiRuntime, $manager);
        $this->assertTrue($transport->publication($connection, fn () => $this->fail('Unexpected RPC'), $deadline));
    }

    public function test_runtime_manager_requests_approved_handoff_only_for_temporary_parts(): void
    {
        $this->freezeTime();
        config(['resumable-upload.personal_proxy_handoff_enabled' => true]);
        app(AdaptiveWorkerCapacity::class)->setMode('adaptive');
        $primary = TelegramProxy::factory()->create();
        $fallback = TelegramProxy::factory()->create(['host' => 'fallback.test']);
        $primary->update(['fallback_proxy_id' => $fallback->id]);
        $connection = TelegramConnection::factory()->connected()->create([
            'method' => TelegramMethod::Personal, 'telegram_proxy_id' => $primary->id,
        ]);
        $account = $connection->account;
        $sessions = Mockery::mock(MadelineProtoPersonalTelegramSessionClient::class);
        $manager = new PersonalTelegramRuntimeManager($sessions);
        $session = $manager->sessionNameFor($account);
        $health = app(TransferRouteHealth::class);
        $scope = $health->personalSelection($account, ['proxy' => $primary->proxyConfig()], true)['scope'];
        foreach (['network', 'timeout', 'network'] as $fault) {
            $health->failure($scope, $fault);
        }
        $deadline = new MadelineProtoTransferDeadline(30);
        $operation = fn () => $this->fail('Unexpected real RPC');
        $sessions->shouldReceive('knownProxy')->twice()->with($session)->andReturn(['proxy' => $primary->proxyConfig()], ['proxy' => $fallback->proxyConfig()]);
        $sessions->shouldReceive('configureProxy')->once()->with($session, $fallback->proxyConfig(), true);
        $sessions->shouldReceive('configureProxy')->once()->with($session, $fallback->proxyConfig(), false);
        $sessions->shouldReceive('partOperation')->once()->with($session, $operation, 123456, $deadline, true)->andReturnTrue();
        $sessions->shouldReceive('partOperation')->once()->with($session, $operation, 123456, $deadline, false)->andReturnTrue();
        $this->assertTrue($manager->partOperation($account, $operation, 123456, $deadline, true));
        $this->assertTrue($manager->partOperation($account, $operation, 123456, $deadline, false));
    }

    public function test_pending_native_future_blocks_same_session_even_without_optional_reconnect(): void
    {
        config(['resumable-upload.auto_dirty_recovery_enabled' => false, 'resumable-upload.auto_reconnect_enabled' => false]);
        $factory = Mockery::mock(MadelineProtoFactory::class);
        $session = sys_get_temp_dir().'/roxi-drain-'.bin2hex(random_bytes(12));
        $factory->shouldReceive('makePersonal')->once()
            ->with(Mockery::type('array'), $session)->andThrow(new RuntimeException('fixture stop before API'));
        $client = new MadelineProtoPersonalTelegramSessionClient($factory);
        // Inspect the actual per-session activity without opening a vendor API.
        $activity = (new \ReflectionMethod($client, 'activity'))->invoke($client, $session);
        $release = $activity->retainNativeCall();
        try {
            foreach ([true, false] as $allowTemporaryReconnect) {
                try {
                    $client->partOperation($session, fn () => $this->fail('Unexpected RPC'), 123456,
                        new MadelineProtoTransferDeadline(30), $allowTemporaryReconnect);
                    $this->fail('Pending native future did not block admission.');
                } catch (PersonalSessionBusy) {
                    $this->assertTrue($activity->hasNativeCalls());
                }
            }
        } finally {
            $release();
        }
        $this->assertFalse($activity->hasNativeCalls());
        $this->expectExceptionMessage('fixture stop before API');
        $client->partOperation($session, fn () => $this->fail('Unexpected RPC'), 123456, new MadelineProtoTransferDeadline(30), false);
    }

    public function test_opt_in_cold_session_does_not_attach_and_update_an_existing_daemon(): void
    {
        config(['resumable-upload.personal_proxy_handoff_enabled' => true, 'resumable-upload.auto_dirty_recovery_enabled' => false, 'resumable-upload.auto_reconnect_enabled' => false]);
        $root = sys_get_temp_dir().'/roxi-cold-route-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $session = $root.'/'.hash('sha256', 'fixture');
        mkdir($session, 0700);
        file_put_contents($session.'.roxi-activity', "clean\n");
        chmod($session.'.roxi-activity', 0600);
        $daemon = fopen($session.'/lock', 'c+e');
        $this->assertTrue(flock($daemon, LOCK_EX | LOCK_NB));
        $oldLock = RoxiEventHandler::$lock;
        $oldStop = RoxiEventHandler::$stopRequested;
        $worker = Mockery::mock(WorkerLock::class);
        $worker->shouldReceive('refresh')->andReturnTrue();
        RoxiEventHandler::$lock = $worker;
        RoxiEventHandler::$stopRequested = false;
        $factory = Mockery::mock(MadelineProtoFactory::class);
        $factory->shouldReceive('makePersonal')->never();
        $client = new MadelineProtoPersonalTelegramSessionClient($factory);
        try {
            $client->partOperation($session, fn () => $this->fail('Payload before verified route.'), 123456, new MadelineProtoTransferDeadline(30));
            $this->fail('Unexpected cold IPC attachment.');
        } catch (PersonalSessionBusy) {
            $this->assertFalse(PersonalSessionFence::daemonStopped($session));
            $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        } finally {
            RoxiEventHandler::$lock = $oldLock;
            RoxiEventHandler::$stopRequested = $oldStop;
            fclose($daemon);
            foreach ([$session.'/lock', $session.'.roxi-owner.lock', $session.'.roxi-activity'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($session);
            rmdir($root);
        }
    }

    public function test_publication_can_recover_dirty_owner_without_temporary_reconnect(): void
    {
        config(['resumable-upload.auto_dirty_recovery_enabled' => true, 'resumable-upload.auto_reconnect_enabled' => true]);
        $root = sys_get_temp_dir().'/roxi-publication-fence-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $session = $root.'/'.hash('sha256', 'fixture');
        mkdir($session, 0700);
        file_put_contents($session.'.roxi-activity', "active\n");
        chmod($session.'.roxi-activity', 0600);
        $daemon = fopen($session.'/lock', 'c+e');
        $this->assertTrue(flock($daemon, LOCK_EX | LOCK_NB));
        $oldLock = RoxiEventHandler::$lock;
        $oldStop = RoxiEventHandler::$stopRequested;
        $worker = Mockery::mock(WorkerLock::class);
        $worker->shouldReceive('refresh')->andReturnTrue();
        RoxiEventHandler::$lock = $worker;
        RoxiEventHandler::$stopRequested = false;
        $factory = Mockery::mock(MadelineProtoFactory::class);
        $deadline = new MadelineProtoTransferDeadline(30);
        $factory->shouldReceive('stopDirtyPersonal')->once()
            ->with(Mockery::type('array'), $session, 123456, $deadline, Mockery::type('callable'))
            ->andReturnUsing(function ($config, $name, $self, $limit, $ownership) use ($daemon): void {
                $ownership();
                flock($daemon, LOCK_UN);
            });
        $factory->shouldReceive('restartPersonal')->never();
        // Stop before opening a real API: only the verified handoff is in scope.
        $factory->shouldReceive('makePersonal')->once()->andThrow(new RuntimeException('fixture stop before API'));
        $client = new MadelineProtoPersonalTelegramSessionClient($factory);
        try {
            $client->partOperation($session, fn () => $this->fail('Unexpected RPC'), 123456, $deadline, false);
            $this->fail('Expected fixture stop.');
        } catch (RuntimeException $error) {
            $this->assertSame('fixture stop before API', $error->getMessage());
        } finally {
            RoxiEventHandler::$lock = $oldLock;
            RoxiEventHandler::$stopRequested = $oldStop;
            fclose($daemon);
            foreach ([$session.'/lock', $session.'.roxi-owner.lock', $session.'.roxi-activity'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($session);
            rmdir($root);
        }
    }
}
