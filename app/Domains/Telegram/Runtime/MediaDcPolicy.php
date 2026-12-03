<?php

namespace App\Domains\Telegram\Runtime;

use RuntimeException;

/** Native upload routing only; never alters an account's login DC. */
final readonly class MediaDcPolicy
{
    private function __construct(public string $mode, public ?int $target) {}

    public static function configured(): self
    {
        return self::resolve(config('telegram.transfer_media_dc_mode'), config('telegram.transfer_media_dc_preference'), config('telegram.transfer_media_dc'));
    }

    public static function resolve(mixed $mode, mixed $preference, mixed $legacyPin = null): self
    {
        if ($mode === null || $mode === '') {
            return $legacyPin === null || $legacyPin === ''
                ? new self('auto', null)
                : new self('strict', MadelineProtoPartTransport::selectMediaDc(-2, $legacyPin));
        }
        if (! in_array($mode, ['auto', 'preferred', 'strict'], true)) {
            throw new RuntimeException('Invalid Telegram media DC mode.');
        }
        if ($mode === 'auto') {
            return new self('auto', null);
        }
        if ($preference === null || $preference === '') {
            throw new RuntimeException('Telegram media DC preference is required.');
        }

        return new self($mode, MadelineProtoPartTransport::selectMediaDc(-2, $preference));
    }

    public function initial(int $authorized): int
    {
        return MadelineProtoPartTransport::selectMediaDc($authorized, $this->target === null ? null : abs($this->target));
    }

    public function strictPin(): ?int
    {
        return $this->mode === 'strict' ? abs($this->target) : null;
    }

    public function check(int $target, int $selected): int
    {
        return MadelineProtoPartTransport::checkedPartTarget($target, $selected, $this->strictPin());
    }
}
