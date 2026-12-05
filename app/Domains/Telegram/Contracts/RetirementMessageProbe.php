<?php

namespace App\Domains\Telegram\Contracts;

use App\Domains\Files\Models\File;

interface RetirementMessageProbe
{
    /** True: exact document present; false: explicit matching messageEmpty; null: inconclusive. */
    public function retirementPresence(File $file): ?bool;
}
