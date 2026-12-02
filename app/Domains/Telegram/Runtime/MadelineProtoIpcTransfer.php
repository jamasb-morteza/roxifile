<?php

namespace App\Domains\Telegram\Runtime;

use Amp\TimeoutCancellation;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Ipc\Wrapper;
use LogicException;
use Throwable;

use function Amp\async;

/**
 * MadelineProto 8.7 IPC compatibility boundary. Do not use the vendor's
 * remote Cancellation wrapper: upload callbacks would serialize its
 * closures and its cancellation subscriptions are not reliable on PHP 8.5.
 * Only callbacks are wrapped here. The deadline travels as a plain value
 * and is independently enforced by each process's event loop.
 */
final class MadelineProtoIpcTransfer
{
    public function __construct(private readonly Client $client, private readonly ?PersonalSessionActivity $activity = null) {}

    public static function forApi(API $api, ?PersonalSessionActivity $activity = null): self
    {
        if (! $api->isIpc()) {
            throw new LogicException('Expected an active MadelineProto IPC session.');
        }

        $client = Client::giveInstanceBySession($api->getSessionName());
        if (! $client instanceof Client) {
            throw new LogicException('Expected an active MadelineProto IPC client.');
        }

        return new self($client, $activity);
    }

    /** @return array<string, mixed> */
    public function upload(callable $read, int $size, string $mime, string $name, callable $progress, MadelineProtoTransferDeadline $deadline): array
    {
        $deadline->throwIfRequested();
        $parameters = [&$read, $size, $mime, $name, &$progress, false, false, $deadline];
        $wrapper = Wrapper::create($parameters, $this->client->getSession(), $this->client->getLogger());
        $wrapper->wrap($read, false);
        $wrapper->wrap($progress, false);

        $result = $this->call('uploadFromCallable', $wrapper, $deadline);
        $deadline->throwIfRequested();

        return $result;
    }

    /** @param array<string, mixed> $media */
    public function download(array $media, string $path, MadelineProtoTransferDeadline $deadline): void
    {
        $deadline->throwIfRequested();
        $parameters = [$media, $path, null, $deadline];
        $wrapper = Wrapper::create($parameters, $this->client->getSession(), $this->client->getLogger());

        $this->call('downloadToFile', $wrapper, $deadline);
        $deadline->throwIfRequested();
    }

    private function call(string $method, Wrapper $wrapper, MadelineProtoTransferDeadline $deadline): mixed
    {
        try {
            // The remote process has the same absolute deadline. Allow five
            // seconds for the IPC acknowledgement, but never block the worker
            // indefinitely if the daemon disappears or the response is lost.
            $release = $this->activity?->retain();

            return async(function () use ($method, $wrapper, $release): mixed {
                try {
                    return $this->client->__call($method, $wrapper);
                } finally {
                    $release?->__invoke();
                }
            })
                ->ignore()->await(new TimeoutCancellation($deadline->remainingSeconds() + 5));
        } catch (Throwable $exception) {
            // IPC exception serialization can lose the original TimeoutException.
            // Classify an actually expired deadline using our local clock.
            $deadline->throwIfRequested();

            throw $exception;
        }
    }
}
