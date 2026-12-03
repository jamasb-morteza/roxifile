<?php

namespace App\Domains\Telegram\Runtime;

use RuntimeException;

/** Numeric routing diagnostics only; no account or RPC payload data. */
final class MediaDcPinConflict extends RuntimeException
{
    public function __construct(public readonly int $selectedDc, public readonly int $redirectDc)
    {
        parent::__construct('Telegram file redirect conflicts with the configured media DC.');
    }
}
