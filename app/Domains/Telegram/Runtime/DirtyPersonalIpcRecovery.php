<?php

namespace App\Domains\Telegram\Runtime;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\WritableResourceStream;
use Amp\Ipc\Sync\ChannelledSocket;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\ExitFailure;
use danog\MadelineProto\Ipc\Server;
use danog\MadelineProto\Settings;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

/**
 * Shutdown-only IPC connection. Do not construct API/Client here: their
 * reconnect logic can spawn a new daemon or replay requests on disconnect.
 */
final class DirtyPersonalIpcRecovery
{
    /** @param callable(Settings): bool $verifyRoute */
    public function stop(string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, callable $assertOwnership, callable $verifyRoute): void
    {
        $assertOwnership();
        $deadline->throwIfRequested();
        if (PersonalSessionFence::daemonStopped($session)) {
            return;
        }
        $path = $session.'/ipc';
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0140000 || $stat['uid'] !== posix_geteuid()) {
            throw new PersonalSessionBusy;
        }
        // A UNIX socket only; never allow the vendor connector's regular
        // file URI indirection or FIFO fallback.
        $resource = @stream_socket_client('unix://'.$path, $errno, $errstr,
            min(5, $deadline->remainingSeconds()), STREAM_CLIENT_CONNECT);
        if (! is_resource($resource)) {
            throw new PersonalSessionBusy;
        }
        $read = new ReadableResourceStream($resource);
        $write = new WritableResourceStream($resource);
        $socket = new ChannelledSocket($read, $write);
        try {
            // The pinned vendor protocol numbers replies from zero per socket.
            // Only cached, read-only identity/settings methods are allowed.
            $id = 0;
            $rpc = static function (string $method) use ($socket, &$id, $deadline): mixed {
                $deadline->throwIfRequested();
                $reply = async(static function () use ($socket, $method): mixed {
                    $socket->send([$method, []]);

                    return $socket->receive();
                })->ignore()->await($deadline);
                if (! is_array($reply) || ($reply[0] ?? null) !== $id++ || ! array_key_exists(1, $reply)
                    || $reply[1] instanceof ExitFailure) {
                    throw new RuntimeException('Dirty IPC verification failed.');
                }

                return $reply[1];
            };
            $self = $rpc('getSelf');
            $settings = $rpc('getSettings');
            if ($rpc('getAuthorization') !== API::LOGGED_IN || ! is_array($self)
                || ($self['id'] ?? null) !== $expectedSelf || ($self['bot'] ?? false)
                || ! $settings instanceof Settings || ! $verifyRoute($settings)) {
                throw new RuntimeException('Dirty IPC identity or route mismatch.');
            }
            $assertOwnership();
            $deadline->throwIfRequested();
            async(static fn () => $socket->send(Server::SHUTDOWN))->ignore()->await($deadline);
        } finally {
            $read->close();
            $write->close();
        }
        // A shutdown request is not proof of shutdown. Never replay a
        // temporary part until the old full instance releases its vendor lock.
        while (! PersonalSessionFence::daemonStopped($session)) {
            $assertOwnership();
            delay(0.25, cancellation: $deadline);
        }
        $assertOwnership();
        $deadline->throwIfRequested();
    }
}
