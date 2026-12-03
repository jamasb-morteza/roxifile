<?php

namespace Tests\Unit\Telegram;

use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionBusy;
use App\Domains\Telegram\Runtime\RuntimeNotAvailable;
use App\Domains\Telegram\Runtime\TrackedPersonalMusicStream;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

final class PersonalSessionActivityTest extends TestCase
{
    public function test_restart_waits_for_all_activity_in_the_same_session_but_not_other_sessions(): void
    {
        $activity = new PersonalSessionActivity;
        $other = new PersonalSessionActivity;
        $release = $activity->enter();
        $second = $activity->enter();
        $activity->requestReconnect();
        $other->requestReconnect();
        $this->assertTrue($other->reconnectIfIdle(static fn () => null));
        $this->assertTrue($activity->awaitingDrain());
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Restart while active.')));
        $release();
        $release();
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Second activity still active.')));
        $second();
        $this->assertFalse($activity->awaitingDrain());
        $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
        $activity->requestReconnect();
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Restart cooldown bypass.')));
    }

    public function test_exclusive_reconnect_rejects_new_activity_until_all_its_futures_finish(): void
    {
        $activity = new PersonalSessionActivity;
        $activity->requestReconnect();
        $detached = null;
        $this->assertTrue($activity->reconnectIfIdle(function () use ($activity, &$detached): void {
            $detached = $activity->retain();
            try {
                $activity->enter();
                $this->fail('New activity during restart.');
            } catch (PersonalSessionBusy) {
                $this->assertTrue(true);
            }
        }));
        try {
            $activity->enter();
            $this->fail('Restart future still running.');
        } catch (PersonalSessionBusy) {
            $this->assertTrue(true);
        }
        $detached();
        $activity->enter()();
    }

    public function test_failed_verification_quarantines_only_that_session(): void
    {
        $activity = new PersonalSessionActivity;
        $activity->requestReconnect();
        try {
            $activity->reconnectIfIdle(static fn () => throw new RuntimeException('Identity mismatch'));
            $this->fail('Verification failure swallowed.');
        } catch (RuntimeException $error) {
            $this->assertSame('Identity mismatch', $error->getMessage());
        }
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Unsafe second restart.')));
        (new PersonalSessionActivity)->enter()();
        $this->expectException(RuntimeNotAvailable::class);
        $activity->enter();
    }

    public function test_uncertain_legacy_activity_inhibits_restart_without_blocking_normal_use(): void
    {
        $activity = new PersonalSessionActivity;
        $activity->inhibitReconnect();
        $activity->requestReconnect();
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Unknown RPC outcome.')));
        $activity->enter()();
    }

    public function test_response_disposal_does_not_release_music_activity_before_producer_completion(): void
    {
        $activity = new PersonalSessionActivity;
        $producer = new DeferredFuture;
        $started = new DeferredFuture;
        $response = TrackedPersonalMusicStream::produce(206, ['Content-Length' => '3', 'Content-Range' => 'bytes 0-2/10'], $activity,
            static function (WritableStream $sink) use ($producer, $started): void {
                $sink->write('abc');
                $started->complete();
                $producer->getFuture()->await();
            });
        $started->getFuture()->await(new TimeoutCancellation(1));
        $activity->requestReconnect();
        $this->assertSame(206, $response->getStatus());
        $this->assertSame('bytes 0-2/10', $response->getHeader('content-range'));
        $this->assertSame('abc', $response->getBody()->read());
        $this->assertTrue($activity->musicPressure());
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Stream producer active.')));
        $response->getBody()->close();
        unset($response);
        delay(0.01);
        $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Browser closed but RPC active.')));
        $this->assertTrue($activity->musicPressure());
        $producer->complete();
        delay(0.01);
        $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
    }

    public function test_music_producer_releases_activity_after_success_and_preserves_range_body(): void
    {
        $activity = new PersonalSessionActivity;
        $response = TrackedPersonalMusicStream::produce(206, ['Content-Length' => '3'], $activity,
            static fn (WritableStream $sink) => $sink->write('abc'));
        $this->assertSame('3', $response->getHeader('content-length'));
        $this->assertSame('abc', $response->getBody()->read());
        $this->assertNull($response->getBody()->read());
        $activity->requestReconnect();
        $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
    }

    public function test_measured_music_pipe_preserves_bytes_and_only_nonempty_first_write_trains_health(): void
    {
        $activity = new PersonalSessionActivity;
        for ($i = 0; $i < 2; $i++) {
            $response = TrackedPersonalMusicStream::produce(206, ['Content-Length' => '3'], $activity,
                static function (WritableStream $sink): void {
                    $sink->write('');
                    $sink->write('ab');
                    $sink->write('c');
                }, true);
            $result = '';
            while (($chunk = $response->getBody()->read()) !== null) {
                $result .= $chunk;
            }
            $this->assertSame('abc', $result);
        }
        $this->assertSame(2, $activity->musicWidthCap());
        $response = TrackedPersonalMusicStream::produce(206, ['Content-Length' => '0'], $activity,
            static fn (WritableStream $sink) => $sink->write(''), true);
        while ($response->getBody()->read() !== null) {
            // Empty writes are not first-byte evidence.
        }
        $this->assertSame(1, $activity->musicWidthCap());
    }

    public function test_detached_native_rpc_keeps_session_busy_after_local_timeout(): void
    {
        $activity = new PersonalSessionActivity;
        $remote = new DeferredFuture;
        $started = new DeferredFuture;
        $deadline = new MadelineProtoTransferDeadline(0.01);
        $call = async(function () use ($activity, $remote, $started, $deadline): void {
            try {
                MadelineProtoPartTransport::awaitIpcCall(static function () use ($remote, $started): mixed {
                    $started->complete();

                    return $remote->getFuture()->await();
                }, $deadline, $activity);
                $this->fail('Expected timeout.');
            } catch (CancelledException $error) {
                $this->assertInstanceOf(TimeoutException::class, $error->getPrevious());
            }
        });
        $started->getFuture()->await(new TimeoutCancellation(1));
        // Amp deadlines are unreferenced; simulate the worker's referenced loop.
        $watcher = EventLoop::repeat(0.1, static fn () => null);
        try {
            $call->await(new TimeoutCancellation(6));
            $this->assertTrue($deadline->hasPendingIpcCalls());
            $this->assertTrue($activity->hasNativeCalls());
            $wire = unserialize(serialize($deadline));
            $this->assertFalse($wire->hasPendingIpcCalls(), 'Caller-only drain state crossed IPC.');
            $this->assertTrue($wire->isRequested());
            $this->assertFalse($deadline->awaitIpcDrain(0.01));
            $activity->requestReconnect();
            $this->assertTrue($activity->awaitingDrain());
            $this->assertFalse($activity->reconnectIfIdle(fn () => $this->fail('Detached IPC call still active.')));
        } finally {
            $remote->complete(true);
            EventLoop::cancel($watcher);
        }
        $this->assertTrue($deadline->awaitIpcDrain(1));
        $this->assertFalse($activity->hasNativeCalls());
        $this->assertTrue($deadline->isRequested());
        $this->assertTrue($activity->reconnectIfIdle(static fn () => null));
    }
}
