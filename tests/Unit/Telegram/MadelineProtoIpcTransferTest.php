<?php

namespace Tests\Unit\Telegram;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Ipc\IpcServer;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use App\Domains\Telegram\Runtime\ErrorClassifier;
use App\Domains\Telegram\Runtime\MadelineProtoIpcTransfer;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\MediaDcPinConflict;
use App\Domains\Telegram\Runtime\TelegramUploadContent;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Ipc\ExitFailure;
use danog\MadelineProto\Ipc\Wrapper;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto\SpecialMethodType;
use danog\MadelineProto\SessionPaths;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\delay;
use function Amp\Ipc\connect;

final class MadelineProtoIpcTransferTest extends TestCase
{
    public function test_deadline_serialization_keeps_original_expiry_without_serializing_subscribers(): void
    {
        $deadline = new MadelineProtoTransferDeadline(30);
        $subscription = $deadline->subscribe(static fn () => null);

        $remote = unserialize(serialize($deadline));

        $this->assertInstanceOf(MadelineProtoTransferDeadline::class, $remote);
        $this->assertSame($deadline->__serialize(), $remote->__serialize());
        $this->assertFalse($remote->isRequested());
        $deadline->unsubscribe($subscription);

        $remote->__unserialize(['expires_at' => hrtime(true) - 1]);
        $this->assertTrue($remote->isRequested());
        $this->expectException(CancelledException::class);
        $remote->throwIfRequested();
    }

    public function test_cancelled_deadline_never_consumes_upload_source(): void
    {
        $content = new TelegramUploadContent(5, function (): string {
            $this->fail('An expired transfer must not read its source.');
        }, static fn () => null);
        $deadline = new MadelineProtoTransferDeadline(30);
        $deadline->__unserialize(['expires_at' => hrtime(true) - 1]);

        $this->expectException(CancelledException::class);
        $content->read(5, $deadline);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_ipc_roundtrip_serializes_callbacks_and_enforces_deadline_in_remote_loop(): void
    {
        $root = sys_get_temp_dir().'/roxi-ipc-'.bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $session = new SessionPaths($root);
        $logger = Logger::constructorFromSettings((new LoggerSettings)->setType(Logger::CALLABLE_LOGGER)->setExtra(static fn () => null));
        $main = new IpcServer($session->getIpcPath(), IpcServer::TYPE_UNIX);
        $callbacks = new IpcServer($session->getIpcCallbackPath(), IpcServer::TYPE_UNIX);
        $client = new Client(connect($session->getIpcPath()), $session, $logger);
        $bytes = str_repeat('opaque-ciphertext', 4096);
        $cancelledRemotely = false;
        $server = async(function () use ($main, $callbacks, $bytes, &$cancelledRemotely): void {
            $socket = $main->accept();
            try {
                for ($i = 0; $i < 3; $i++) {
                    $callback = $callbacks->accept();
                    $callback->send($i);
                    [$method, $wrapper] = $socket->receive();
                    $this->assertInstanceOf(Wrapper::class, $wrapper);
                    $this->assertSame($i, $wrapper->getRemoteId());
                    $args = $wrapper->unwrap($callback);
                    if ($i === 0) {
                        $this->assertSame('uploadFromCallable', $method);
                        [$read, $size, $mime, $name, $progress, $seekable, $encrypted, $deadline] = $args;
                        $this->assertInstanceOf(MadelineProtoTransferDeadline::class, $deadline);
                        $this->assertSame($bytes, $read(0, $size, $deadline));
                        $progress(100.0, 0.0, 1.0);
                        $socket->send([$i, ['id' => 42]]);
                    } elseif ($i === 1) {
                        $this->assertSame('downloadToFile', $method);
                        $this->assertInstanceOf(MadelineProtoTransferDeadline::class, $args[3]);
                        file_put_contents($args[1], $bytes);
                        $socket->send([$i, $args[1]]);
                    } else {
                        $this->assertSame('downloadToFile', $method);
                        $this->assertInstanceOf(MadelineProtoTransferDeadline::class, $args[3]);
                        try {
                            delay(5, cancellation: $args[3]);
                            $this->fail('IPC deadline failed to cancel remote I/O.');
                        } catch (CancelledException $error) {
                            $cancelledRemotely = $error->getPrevious() instanceof TimeoutException;
                        }
                        $socket->send([$i, $args[1]]);
                    }
                    $wrapper->disconnect();
                }
            } finally {
                // Keep the main socket open until the test-side Client stops.
                // Its normal reconnect behavior must never start a real session.
            }
        });
        try {
            $transfer = new MadelineProtoIpcTransfer($client);
            $progress = [];
            $result = async(function () use ($transfer, $bytes, &$progress): array {
                return $transfer->upload(
                    static fn (int $offset, int $size, Cancellation $deadline): string => substr($bytes, $offset, $size),
                    strlen($bytes), 'application/octet-stream', 'fixture.bin',
                    function (float $percent) use (&$progress): void {
                        $progress[] = $percent;
                    },
                    new MadelineProtoTransferDeadline(3),
                );
            })->await(new TimeoutCancellation(5));
            $this->assertSame(['id' => 42], $result);
            $this->assertSame([100.0], $progress);

            $path = $root.'/download.bin';
            async(fn () => $transfer->download(['id' => 42], $path, new MadelineProtoTransferDeadline(3)))->await(new TimeoutCancellation(5));
            $this->assertSame($bytes, file_get_contents($path));
            try {
                async(fn () => $transfer->download(['id' => 42], $path, new MadelineProtoTransferDeadline(0.1)))->await(new TimeoutCancellation(3));
                $this->fail('An expired transfer returned success.');
            } catch (CancelledException $error) {
                $this->assertInstanceOf(TimeoutException::class, $error->getPrevious());
            }
            $server->await(new TimeoutCancellation(2));
            $this->assertTrue($cancelledRemotely);
        } finally {
            $client->unreference();
            $callbacks->close();
            $main->close();
            foreach (glob($root.'/*') ?: [] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
            rmdir($root);
        }
    }

    public function test_part_route_uses_responding_authorized_dc_not_nearest_or_current_dc(): void
    {
        $deadline = new MadelineProtoTransferDeadline(30);
        $calls = [];
        $dc = MadelineProtoPartTransport::resolveIpcMediaDc(function ($method, $args) use ($deadline, &$calls) {
            $calls[] = $method;
            $this->assertSame('help.getNearestDc', $args[0]);
            $this->assertSame(SpecialMethodType::USER_RELATED, $args[1]['specialMethodType']);
            $this->assertSame($deadline, $args[1]['cancellation']);
            $this->assertNull($args[2]);

            return ['this_dc' => 4, 'nearest_dc' => 2];
        }, $deadline);
        $this->assertSame(-4, $dc);
        $this->assertSame(['methodCallAsyncRead'], $calls);
    }

    public function test_part_route_rejects_missing_authorized_dc_even_when_nearest_is_known(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Authorized Telegram DC could not be verified.');
        MadelineProtoPartTransport::resolveIpcMediaDc(fn () => ['nearest_dc' => 2], new MadelineProtoTransferDeadline(30));
    }

    public function test_media_dc_pin_is_explicit_and_does_not_change_default_authorized_route(): void
    {
        $this->assertSame(-4, MadelineProtoPartTransport::selectMediaDc(-4, null));
        $this->assertSame(-4, MadelineProtoPartTransport::selectMediaDc(-4, ''));
        $this->assertSame(-2, MadelineProtoPartTransport::selectMediaDc(-4, 'DC 2'));
        $this->assertSame(-2, MadelineProtoPartTransport::selectMediaDc(-4, 2));
        $this->assertSame(-2, MadelineProtoPartTransport::checkedPartTarget(-2, -2, 'DC 2'));
        $this->assertSame(-4, MadelineProtoPartTransport::checkedPartTarget(-4, -2, null));
    }

    public function test_media_dc_pin_rejects_an_invalid_value(): void
    {
        $this->expectException(\RuntimeException::class);
        MadelineProtoPartTransport::selectMediaDc(-4, 'DC 9');
    }

    public function test_media_dc_pin_refuses_a_redirect_outside_the_selected_media_dc(): void
    {
        try {
            MadelineProtoPartTransport::checkedPartTarget(-4, -2, 'DC 2');
            $this->fail('A conflicting redirect was accepted.');
        } catch (MediaDcPinConflict $error) {
            $this->assertSame(-2, $error->selectedDc);
            $this->assertSame(-4, $error->redirectDc);
            $decision = ErrorClassifier::classify($error);
            $this->assertFalse($decision->retryable);
            $this->assertSame('media_dc_pin_conflict', $decision->kind);
        }
    }

    public function test_native_ipc_recovers_lost_timeout_cause_using_local_deadline(): void
    {
        $deadline = new MadelineProtoTransferDeadline(0.02);
        $wire = new ExitFailure(new CancelledException(new TimeoutException('Remote deadline')));
        $error = unserialize(serialize($wire))->getException();
        $this->assertInstanceOf(CancelledException::class, $error);
        $this->assertNotInstanceOf(TimeoutException::class, $error->getPrevious());
        try {
            MadelineProtoPartTransport::awaitIpcCall(static function () use ($error): never {
                delay(0.05);
                throw $error;
            }, $deadline);
            $this->fail('Expired RPC was accepted.');
        } catch (CancelledException $normalized) {
            $this->assertInstanceOf(TimeoutException::class, $normalized->getPrevious());
            $this->assertTrue(ErrorClassifier::classify($normalized)->retryable);
        }
    }

    public function test_native_ipc_does_not_retry_unproven_cancellation(): void
    {
        $deadline = new MadelineProtoTransferDeadline(30);
        $error = new CancelledException;
        try {
            MadelineProtoPartTransport::awaitIpcCall(static fn () => throw $error, $deadline);
            $this->fail('Cancellation was swallowed.');
        } catch (CancelledException $actual) {
            $this->assertSame($error, $actual);
            $this->assertFalse(ErrorClassifier::classify($actual)->retryable);
        }
    }

    public function test_native_ipc_preserves_permanent_error_after_deadline(): void
    {
        $deadline = new MadelineProtoTransferDeadline(0.02);
        $error = new \RuntimeException('Telegram account identity changed.');
        try {
            MadelineProtoPartTransport::awaitIpcCall(static function () use ($error): never {
                delay(0.05);
                throw $error;
            }, $deadline);
            $this->fail('Permanent error was swallowed.');
        } catch (\RuntimeException $actual) {
            $this->assertSame($error, $actual);
            $this->assertFalse(ErrorClassifier::classify($actual)->retryable);
        }
    }
}
