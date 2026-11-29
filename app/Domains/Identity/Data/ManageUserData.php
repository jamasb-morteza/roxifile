<?php

namespace App\Domains\Identity\Data;

final readonly class ManageUserData
{
    public function __construct(public string $name, public string $email, public bool $isSuperAdmin, public ?string $password = null, public ?int $connectionLimit = null, public bool $updateConnectionLimit = false) {}
}
