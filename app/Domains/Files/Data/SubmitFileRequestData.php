<?php

namespace App\Domains\Files\Data;

use Illuminate\Http\UploadedFile;

final readonly class SubmitFileRequestData
{
    public function __construct(public UploadedFile $file, public ?string $senderName) {}
}
