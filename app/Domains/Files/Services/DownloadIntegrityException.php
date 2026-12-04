<?php

namespace App\Domains\Files\Services;

final class DownloadIntegrityException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Downloaded file integrity verification failed.');
    }
}
