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
 * @property string $encryption_mode
 * @property string|null $encryption_header
 * @property string|null $expected_sha256
 * @property string|null $checksum
 * @property array{version: int, salt: string, iv: string, ciphertext: string}|null $protected_metadata
 * @property string|null $plaintext_mime
 * @property int|null $publication_random_id
 * @property Carbon|null $publication_started_at
 * @property int|null $publication_document_id
 * @property int|null $publication_candidate_message_id
 * @property int|null $publication_message_id
 * @property int|null $publication_file_id
 * @property string|null $publication_mime
 * @property int $publication_attempts
 * @property bool $telegram_window_mode
 * @property int $telegram_generation
 * @property array<int, string>|null $telegram_source_digests
 * @property int|null $telegram_authorized_media_dc
 * @property int|null $telegram_redirect_dc
 * @property string|null $telegram_recovery_reason
 * @property string|null $telegram_generation_reason
 * @property int $telegram_acked_bytes
 * @property string $telegram_state
 * @property int|null $telegram_file_id
 * @property int|null $telegram_self_id
 * @property int|null $telegram_dc
 * @property string|null $telegram_route
 * @property Carbon|null $telegram_started_at
 * @property array<int, string>|null $telegram_part_digests
 * @property string|null $telegram_pending_digest
 * @property int $telegram_lease_slots
 * @property int $telegram_dispatch_order
 * @property int $telegram_claim_order
 * @property string|null $telegram_lease_token
 * @property Carbon|null $telegram_lease_expires_at
 * @property Carbon|null $telegram_available_at
 * @property int $telegram_attempts
 * @property string|null $telegram_error
 * @property Carbon $expires_at
 */
#[UseFactory(ResumableUploadFactory::class)]
#[Fillable(['user_id', 'telegram_connection_id', 'telegram_account_id', 'telegram_chat_id', 'directory_id', 'length', 'offset', 'state', 'filename', 'upload_metadata', 'expires_at', 'encryption_mode', 'encryption_header', 'expected_sha256', 'checksum', 'protected_metadata', 'plaintext_mime'])]
class ResumableUpload extends Model
{
    /** @use HasFactory<ResumableUploadFactory> */
    use HasFactory, HasUuids;

    protected $attributes = ['telegram_acked_bytes' => 0, 'telegram_state' => 'waiting', 'telegram_attempts' => 0, 'telegram_generation' => 1, 'publication_attempts' => 0];

    protected $hidden = ['migration_context', 'upload_metadata', 'encryption_header', 'expected_sha256', 'checksum', 'protected_metadata', 'plaintext_mime',
        'publication_random_id', 'publication_started_at', 'publication_document_id', 'publication_mime', 'publication_candidate_message_id', 'publication_message_id',
        'telegram_file_id', 'telegram_self_id', 'telegram_dc', 'telegram_route', 'telegram_part_digests',
        'telegram_source_digests', 'telegram_authorized_media_dc', 'telegram_redirect_dc', 'telegram_recovery_reason',
        'telegram_window_mode', 'telegram_pending_digest', 'telegram_lease_slots', 'telegram_claim_order', 'telegram_dispatch_order', 'telegram_lease_token', 'telegram_lease_expires_at'];

    /** The receipt is written atomically with the registered file and operation. */
    public function hasConfirmedPublication(): bool
    {
        return $this->telegram_state === 'published' && in_array($this->state, ['received', 'cleaned'], true)
            && $this->publication_started_at !== null && $this->publication_random_id !== null
            && $this->publication_document_id !== null && $this->publication_message_id > 0
            && $this->publication_file_id > 0 && $this->offset === $this->length
            && $this->telegram_acked_bytes === $this->length;
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'telegram_connection_id' => 'integer', 'telegram_account_id' => 'integer',
            'telegram_chat_id' => 'integer', 'directory_id' => 'integer', 'length' => 'integer', 'offset' => 'integer',
            'expires_at' => 'datetime', 'protected_metadata' => 'array', 'migration_context' => 'array',
            'publication_random_id' => 'integer', 'publication_started_at' => 'datetime',
            'publication_document_id' => 'integer', 'publication_candidate_message_id' => 'integer', 'publication_message_id' => 'integer', 'publication_file_id' => 'integer',
            'publication_attempts' => 'integer', 'telegram_generation' => 'integer', 'telegram_source_digests' => 'array',
            'telegram_authorized_media_dc' => 'integer', 'telegram_redirect_dc' => 'integer',
            'telegram_window_mode' => 'boolean', 'telegram_acked_bytes' => 'integer', 'telegram_file_id' => 'integer', 'telegram_self_id' => 'integer',
            'telegram_dc' => 'integer', 'telegram_part_digests' => 'array', 'telegram_attempts' => 'integer',
            'telegram_lease_slots' => 'integer', 'telegram_claim_order' => 'integer', 'telegram_dispatch_order' => 'integer',
            'telegram_started_at' => 'datetime', 'telegram_lease_expires_at' => 'datetime', 'telegram_available_at' => 'datetime',
        ];
    }
}
