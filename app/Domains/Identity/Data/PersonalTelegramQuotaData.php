<?php

namespace App\Domains\Identity\Data;

final readonly class PersonalTelegramQuotaData
{
    public function __construct(public int $limit) {}
}
