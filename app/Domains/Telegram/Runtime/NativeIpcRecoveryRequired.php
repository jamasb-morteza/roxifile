<?php

namespace App\Domains\Telegram\Runtime;

use RuntimeException;

/** A fenced native IPC call exceeded its drain budget. Retain its lease. */
final class NativeIpcRecoveryRequired extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Native Telegram IPC drain exceeded its budget; controlled worker recovery required.');
    }
}
