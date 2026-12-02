<?php

namespace App\Domains\Files\Models;

use Database\Factories\ResumableUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property int $telegram_connection_id
 * @property int $telegram_account_id
 * @property int $telegram_chat_id
 * @property int|null $directory_id
 * @property int $length
 * @property int $offset
 * @property string $state
 * @property string $filename
 * @property string $upload_metadata
 * @property Carbon $expires_at
 */
#[UseFactory(ResumableUploadFactory::class)]
#[Fillable(['user_id', 'telegram_connection_id', 'telegram_account_id', 'telegram_chat_id', 'directory_id', 'length', 'offset', 'state', 'filename', 'upload_metadata', 'expires_at'])]
class ResumableUpload extends Model
{
    /** @use HasFactory<ResumableUploadFactory> */
    use HasFactory, HasUuids;

    protected $hidden = ['upload_metadata'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'telegram_connection_id' => 'integer', 'telegram_account_id' => 'integer',
            'telegram_chat_id' => 'integer', 'directory_id' => 'integer', 'length' => 'integer', 'offset' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
