<?php

namespace App\Domains\Telegram\Runtime;

use Amp\ByteStream\WritableStream;
use Closure;

/** Delegate the existing bounded pipe; record only the first nonempty write. */
final class FirstByteMusicSink implements WritableStream
{
    private bool $first = false;

    public function __construct(private readonly WritableStream $sink, private readonly Closure $onFirstByte) {}

    public function write(string $bytes): void
    {
        $this->sink->write($bytes);
        if (! $this->first && $bytes !== '') {
            $this->first = true;
            ($this->onFirstByte)();
        }
    }

    public function end(): void
    {
        $this->sink->end();
    }

    public function isWritable(): bool
    {
        return $this->sink->isWritable();
    }

    public function close(): void
    {
        $this->sink->close();
    }

    public function isClosed(): bool
    {
        return $this->sink->isClosed();
    }

    public function onClose(Closure $onClose): void
    {
        $this->sink->onClose($onClose);
    }
}
