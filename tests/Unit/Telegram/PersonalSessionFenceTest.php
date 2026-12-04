<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Runtime\RuntimeNotAvailable;
use danog\MadelineProto\Settings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PersonalSessionFenceTest extends TestCase
{
    private string $root;

    /** @var list<array{resource, array<int, resource>}> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/rf-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as [$process, $pipes]) {
            $this->stop($process, $pipes, true);
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
        parent::tearDown();
    }

    private function session(string $label = 'first'): string
    {
        return $this->root.'/'.hash('sha256', $label);
    }

    /** @return array{resource, array<int, resource>} */
    private function child(string $code, string $session, bool $separateBarrier = false): array
    {
        $script = 'require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; '.$code;
        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        if ($separateBarrier) {
            // Vendor logs may write directly to stdout, bypassing PHP buffers.
            $descriptors[1] = ['file', $this->root.'/recovery-client.log', 'w'];
            $descriptors[3] = ['pipe', 'w'];
        }
        $process = proc_open([PHP_BINARY, '-r', $script, $session], $descriptors, $pipes);
        $this->assertIsResource($process);
        $this->processes[] = [$process, $pipes];
        $barrier = $pipes[$separateBarrier ? 3 : 1];
        stream_set_timeout($barrier, 8);
        $this->assertSame("ready\n", fgets($barrier), 'Child did not reach its barrier.');

        return [$process, $pipes];
    }

    /** @param resource $process
     * @param  array<int, resource>  $pipes
     */
    private function stop($process, array $pipes, bool $kill = false): void
    {
        if (! is_resource($process)) {
            return;
        }
        if ($kill) {
            proc_terminate($process, 9);
        } else {
            fwrite($pipes[0], "exit\n");
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }

    /** @return array{resource, array<int, resource>} */
    private function daemon(string $session): array
    {
        if (! is_dir($session)) {
            mkdir($session, 0700);
        }

        return $this->child('
            $lock = fopen($argv[1]."/lock", "c+e");
            if (!flock($lock, LOCK_EX | LOCK_NB)) exit(2);
            echo "ready\n"; fflush(STDOUT);
            fgets(STDIN);
        ', $session);
    }

    private function assertBusy(PersonalSessionFence $fence): void
    {
        try {
            $fence->begin();
            $this->fail('Another worker or an unconfirmed daemon was admitted.');
        } catch (PersonalSessionBusy) {
            $this->assertTrue(true);
        }
    }

    public function test_proxy_handoff_requires_already_owned_idle_fence_and_blocks_new_activity(): void
    {
        $session = $this->session();
        $activity = new PersonalSessionActivity(new PersonalSessionFence($session));
        $this->assertFalse($activity->handoffIfIdle(fn () => $this->fail('Unowned session changed.')));
        $first = $activity->enter();
        $native = $activity->retainNativeCall();
        $first();
        $this->assertFalse($activity->handoffIfIdle(fn () => $this->fail('Outstanding future ignored.')));
        $native();
        [$daemon, $pipes] = $this->daemon($session);
        $this->assertTrue($activity->handoffIfIdle(function () use ($session, $activity, $daemon, $pipes): void {
            $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
            $this->assertBusy(new PersonalSessionFence($session));
            try {
                $activity->enter();
                $this->fail('Another operation entered during handoff.');
            } catch (PersonalSessionBusy) {
                $this->assertTrue(true);
            }
            $this->assertFalse(PersonalSessionFence::daemonStopped($session));
            $this->stop($daemon, $pipes);
            $this->assertTrue(PersonalSessionFence::daemonStopped($session));
        }));
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        $this->assertFalse($activity->handoffIfIdle(fn () => $this->fail('Handoff cooldown ignored.')));
        $activity->enter()();
    }

    public function test_uncertain_handoff_keeps_dirty_marker_and_quarantines_only_that_session(): void
    {
        $session = $this->session();
        $activity = new PersonalSessionActivity(new PersonalSessionFence($session));
        $activity->enter()();
        try {
            $activity->handoffIfIdle(static fn () => throw new RuntimeException('Fixture identity mismatch.'));
            $this->fail('Handoff failure swallowed.');
        } catch (RuntimeException $error) {
            $this->assertSame('Fixture identity mismatch.', $error->getMessage());
        }
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $this->assertFalse($activity->handoffIfIdle(fn () => $this->fail('Second unsafe handoff.')));
        (new PersonalSessionActivity(new PersonalSessionFence($this->session('unaffected'))))->enter()();
        $this->expectException(RuntimeNotAvailable::class);
        $activity->enter();
    }

    public function test_unknown_legacy_outcome_inhibits_handoff_even_with_no_active_futures(): void
    {
        $session = $this->session();
        $activity = new PersonalSessionActivity(new PersonalSessionFence($session));
        $release = $activity->enter();
        $activity->inhibitReconnect();
        $release();
        $this->assertFalse($activity->handoffIfIdle(fn () => $this->fail('Unknown publication outcome ignored.')));
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
    }

    public function test_worker_sigkill_retains_uncertain_marker_until_old_daemon_releases_its_lock(): void
    {
        $session = $this->session();
        [$worker, $workerPipes] = $this->child('
            $activity = new App\Domains\Telegram\Runtime\PersonalSessionActivity(new App\Domains\Telegram\Runtime\PersonalSessionFence($argv[1]));
            $release = $activity->enter();
            $future = $activity->retain();
            $release();
            echo "ready\n"; fflush(STDOUT);
            fgets(STDIN);
            $future();
        ', $session);
        [$daemon, $daemonPipes] = $this->daemon($session);
        $next = new PersonalSessionFence($session);
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $this->assertBusy($next);
        $this->stop($worker, $workerPipes, true);
        $this->assertBusy($next);
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));

        // Recovery of another account is independent.
        $other = new PersonalSessionFence($this->session('second'));
        $other->begin();
        $other->finish(false);
        $this->stop($daemon, $daemonPipes, true);
        $next->begin();
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $next->finish(false);
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        $this->assertSame(0600, fileperms($session.'.roxi-activity') & 0777);
    }

    public function test_clean_worker_handoff_does_not_restart_the_still_running_daemon(): void
    {
        $session = $this->session();
        [$worker, $pipes] = $this->child('
            $fence = new App\Domains\Telegram\Runtime\PersonalSessionFence($argv[1]);
            $fence->begin();
            $fence->finish(false);
            echo "ready\n"; fflush(STDOUT);
            fgets(STDIN);
        ', $session);
        [$daemon, $daemonPipes] = $this->daemon($session);
        $next = new PersonalSessionFence($session);
        $this->assertBusy($next);
        $this->stop($worker, $pipes);
        $next->begin();
        $next->finish(false);
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        $this->assertTrue(proc_get_status($daemon)['running']);
        $this->stop($daemon, $daemonPipes);
    }

    public function test_first_adoption_of_untracked_live_daemon_is_blocked(): void
    {
        $session = $this->session();
        [$daemon, $pipes] = $this->daemon($session);
        $fence = new PersonalSessionFence($session);
        $this->assertBusy($fence);
        $this->assertFileDoesNotExist($session.'.roxi-activity');
        $this->stop($daemon, $pipes);
        $fence->begin();
        $fence->finish(false);
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
    }

    public function test_unknown_outcome_survives_even_a_graceful_worker_exit(): void
    {
        $session = $this->session();
        [$worker, $pipes] = $this->child('
            $activity = new App\Domains\Telegram\Runtime\PersonalSessionActivity(new App\Domains\Telegram\Runtime\PersonalSessionFence($argv[1]));
            $release = $activity->enter();
            $activity->inhibitReconnect();
            $release();
            echo "ready\n"; fflush(STDOUT);
            fgets(STDIN);
        ', $session);
        [$daemon, $daemonPipes] = $this->daemon($session);
        $this->stop($worker, $pipes);
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $next = new PersonalSessionFence($session);
        $this->assertBusy($next);
        $this->stop($daemon, $daemonPipes);
        $next->begin();
        $next->finish(false);
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
    }

    public function test_marker_symlink_is_rejected_without_touching_target(): void
    {
        $session = $this->session();
        $target = $this->root.'/unrelated';
        file_put_contents($target, "clean\n");
        chmod($target, 0600);
        symlink($target, $session.'.roxi-activity');
        try {
            (new PersonalSessionFence($session))->begin();
            $this->fail('Unsafe marker accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Unsafe personal session fence file.', $error->getMessage());
        }
        $this->assertSame("clean\n", file_get_contents($target));
        $this->assertTrue(is_link($session.'.roxi-activity'));
    }

    public function test_damaged_marker_and_hardlinked_lock_are_rejected(): void
    {
        $session = $this->session();
        file_put_contents($session.'.roxi-activity', "garbage\n");
        chmod($session.'.roxi-activity', 0600);
        try {
            (new PersonalSessionFence($session))->begin();
            $this->fail('Damaged marker accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Invalid personal session activity marker.', $error->getMessage());
        }
        $other = $this->session('second');
        link($session.'.roxi-owner.lock', $other.'.roxi-owner.lock');
        $this->expectExceptionMessage('Unsafe personal session fence file.');
        (new PersonalSessionFence($other))->begin();
    }

    public function test_adoption_is_discoverable_even_when_only_owner_lock_exists(): void
    {
        $session = $this->session();
        $this->assertFalse(PersonalSessionFence::exists($session));
        [$daemon, $pipes] = $this->daemon($session);
        $fence = new PersonalSessionFence($session);
        $this->assertBusy($fence);
        $this->assertFileDoesNotExist($session.'.roxi-activity');
        $this->assertTrue(PersonalSessionFence::exists($session));
        $this->stop($daemon, $pipes);
        $fence->begin();
        $this->assertTrue((new PersonalSessionActivity($fence))->isFenced());
        $fence->finish(false);
        $this->assertTrue(PersonalSessionFence::exists($session));
    }

    public function test_dirty_recovery_requires_exclusive_owner_and_confirmed_daemon_exit(): void
    {
        $session = $this->session();
        [$worker, $pipes] = $this->child('
            (new App\Domains\Telegram\Runtime\PersonalSessionFence($argv[1]))->begin();
            echo "ready\n"; fflush(STDOUT); fgets(STDIN);
        ', $session);
        [$daemon, $daemonPipes] = $this->daemon($session);
        $next = new PersonalSessionFence($session);
        try {
            $next->recoverDirty(fn () => $this->fail('Live owner bypassed.'));
            $this->fail('Live owner admitted.');
        } catch (PersonalSessionBusy) {
            $this->assertTrue(true);
        }
        $this->stop($worker, $pipes, true);
        $activity = new PersonalSessionActivity($next);
        $this->assertTrue($activity->recoverDirty(function () use ($session, $activity, $daemon, $daemonPipes): void {
            $this->assertBusy(new PersonalSessionFence($session));
            try {
                $activity->enter();
                $this->fail('Activity entered during recovery.');
            } catch (PersonalSessionBusy) {
                $this->assertTrue(true);
            }
            $this->stop($daemon, $daemonPipes);
        }));
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $activity->enter()();
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        $this->assertFalse($activity->recoverDirty(fn () => $this->fail('Second shutdown.')));
    }

    public function test_drain_quarantine_rejects_mixed_unfenced_calls_and_keeps_dirty_handoff(): void
    {
        $session = $this->session();
        $activity = new PersonalSessionActivity(new PersonalSessionFence($session));
        $deadline = new MadelineProtoTransferDeadline(30);
        $release = $activity->retainNativeCall();
        $settle = $deadline->retainIpcCall($activity);
        $unfenced = $deadline->retainIpcCall();
        $this->assertFalse($deadline->canQuarantinePendingIpcCalls());
        $this->assertFalse($deadline->quarantinePendingIpcCalls());
        $unfenced();
        $this->assertTrue($deadline->canQuarantinePendingIpcCalls());
        $wire = unserialize(serialize($deadline));
        $this->assertFalse($wire->canQuarantinePendingIpcCalls());
        $this->assertTrue($deadline->quarantinePendingIpcCalls());
        $release();
        $settle();
        $this->assertFalse($deadline->hasPendingIpcCalls());
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $this->expectException(RuntimeNotAvailable::class);
        $activity->enter();
    }

    public function test_quarantined_owner_handoff_requires_verified_raw_ipc_shutdown(): void
    {
        $session = $this->session();
        [$worker, $workerPipes] = $this->child('
            $activity = new App\Domains\Telegram\Runtime\PersonalSessionActivity(new App\Domains\Telegram\Runtime\PersonalSessionFence($argv[1]));
            $deadline = new App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline(30);
            $release = $activity->retainNativeCall();
            $settle = $deadline->retainIpcCall($activity);
            if (!$deadline->quarantinePendingIpcCalls()) exit(2);
            $release(); $settle();
            echo "ready\n"; fflush(STDOUT); fgets(STDIN);
        ', $session);
        mkdir($session, 0700);
        [$daemon, $daemonPipes] = $this->child('
            $lock = fopen($argv[1]."/lock", "c+e");
            if (!flock($lock, LOCK_EX | LOCK_NB)) exit(2);
            $server = stream_socket_server("unix://".$argv[1]."/ipc");
            if (!$server) exit(3);
            echo "ready\n"; fflush(STDOUT);
            for ($attempt=0; $attempt<2; $attempt++) {
                $connection = stream_socket_accept($server, 8);
                if (!$connection) exit(4);
                $read = new Amp\ByteStream\ReadableResourceStream($connection);
                $write = new Amp\ByteStream\WritableResourceStream($connection);
                $ipc = new Amp\Ipc\Sync\ChannelledSocket($read, $write);
                $responses = ["getSelf"=>["id"=>123456, "bot"=>false],
                    "getSettings"=>new danog\MadelineProto\Settings,
                    "getAuthorization"=>danog\MadelineProto\API::LOGGED_IN];
                $id=0;
                foreach ($responses as $method=>$reply) {
                    if ($ipc->receive() !== [$method, []]) exit(5);
                    $ipc->send([$id++, $reply]);
                }
                try { $command = $ipc->receive(); } catch (Throwable $e) { $command = null; }
                $read->close(); $write->close();
                if ($attempt === 0) {
                    if ($command !== null) exit(6);
                    file_put_contents($argv[1]."/denied", "yes");
                } else {
                    if ($command !== danog\MadelineProto\Ipc\Server::SHUTDOWN) exit(7);
                    file_put_contents($argv[1]."/shutdown", "verified");
                    Amp\delay(0.25);
                }
            }
            fclose($server); fclose($lock);
        ', $session);
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $this->assertBusy(new PersonalSessionFence($session));
        $this->stop($worker, $workerPipes);
        // The vendor initializes process-global error handlers when decoding
        // Settings. Run the actual recovery client in a separate PHP process
        // (as in production), rather than changing PHPUnit's global handlers.
        [$replacement, $pipes] = $this->child('
            $barrier = fopen("php://fd/3", "w");
            $session = $argv[1];
            $next = new App\Domains\Telegram\Runtime\PersonalSessionFence($session);
            $recovery = new App\Domains\Telegram\Runtime\DirtyPersonalIpcRecovery;
            $owned = static fn () => null;
            $route = static fn (danog\MadelineProto\Settings $settings): bool => true;
            try {
                $next->recoverDirty(fn () => $recovery->stop($session, 654321,
                    new App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline(3), $owned, $route));
                exit(10);
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== "Dirty IPC identity or route mismatch.") throw $error;
            }
            if (App\Domains\Telegram\Runtime\PersonalSessionFence::daemonStopped($session)
                || file_exists($session."/shutdown")) exit(11);
            $limit = hrtime(true) + 1_000_000_000;
            do {
                clearstatcache(true, $session."/denied");
                if (is_file($session."/denied")) break;
                if (hrtime(true) >= $limit) exit(14);
                usleep(1000);
            } while (true);
            fwrite($barrier, "ready\n"); fflush($barrier);
            fgets(STDIN);
            if (!$next->recoverDirty(fn () => $recovery->stop($session, 123456,
                new App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline(5), $owned, $route))) exit(12);
            if (!App\Domains\Telegram\Runtime\PersonalSessionFence::daemonStopped($session)
                || file_get_contents($session.".roxi-activity") !== "active\n") exit(13);
            $next->begin(); $next->finish(false);
            fwrite($barrier, "verified\n"); fflush($barrier); fgets(STDIN);
        ', $session, true);
        $this->assertSame('yes', file_get_contents($session.'/denied'));
        $this->assertFalse(PersonalSessionFence::daemonStopped($session));
        $this->assertFileDoesNotExist($session.'/shutdown');
        fwrite($pipes[0], "recover\n");
        $this->assertSame("verified\n", fgets($pipes[3]));
        $this->assertSame('verified', file_get_contents($session.'/shutdown'));
        $this->assertTrue(PersonalSessionFence::daemonStopped($session));
        $this->assertSame("clean\n", file_get_contents($session.'.roxi-activity'));
        $this->stop($replacement, $pipes);
        $this->stop($daemon, $daemonPipes, true);
    }

    public function test_untracked_daemon_cannot_be_automatically_stopped(): void
    {
        $session = $this->session();
        $this->daemon($session);
        $this->expectException(PersonalSessionBusy::class);
        (new PersonalSessionFence($session))->recoverDirty(fn () => $this->fail('Untracked shutdown.'));
    }

    public function test_failed_shutdown_postcondition_quarantines_and_preserves_marker(): void
    {
        $session = $this->session();
        file_put_contents($session.'.roxi-activity', "active\n");
        chmod($session.'.roxi-activity', 0600);
        $this->daemon($session);
        $activity = new PersonalSessionActivity(new PersonalSessionFence($session));
        try {
            $activity->recoverDirty(static fn () => null);
            $this->fail('Daemon still owns vendor lock.');
        } catch (PersonalSessionBusy) {
            $this->assertTrue(true);
        }
        try {
            $activity->recoverDirty(fn () => $this->fail('Quarantine bypass.'));
            $this->fail('Quarantine not enforced.');
        } catch (PersonalSessionBusy) {
            $this->assertTrue(true);
        }
        $this->assertSame("active\n", file_get_contents($session.'.roxi-activity'));
        $this->expectException(RuntimeNotAvailable::class);
        $activity->enter();
    }
}
