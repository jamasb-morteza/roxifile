<?php

namespace App\Domains\Media\Data;

use App\Domains\Files\Enums\FileType;
use App\Domains\Identity\Models\User;

final readonly class SharedChatCopySource
{
    public FileType $file_type;

    public ?string $checksum;

    public function __construct(public User $owner, public int $id, public int $accountId, public int $chatId, public int $messageId, public string $name, public string $mime_type, public int $size)
    {
        $this->file_type = FileType::fromMime($mime_type);
        $this->checksum = null;
    }
}
