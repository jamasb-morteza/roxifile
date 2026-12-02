<?php

namespace App\Domains\Telegram\Runtime;

/** No RPC was attempted; wait for exclusive session recovery or activity drain. */
final class PersonalSessionBusy extends RuntimeNotAvailable
{
    public function __construct()
    {
        parent::__construct('Personal IPC reconnect deferred while session activity is outstanding.');
    }
}
