<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Http\Middleware\RequireEncryptedGrantCandidate;

class UploadProtectedGrantCopy
{
    public function __construct(private readonly UploadFile $uploads, private readonly ManageSharingDevices $devices) {}

    /** A downloaded copy is independent; this is a normal recipient-owned upload,
     * not a server-side cross-owner copy or a claim of proof of plaintext origin. */
    public function handle(User $user, string $scope, UploadFileData $data): FileOperation
    {
        RequireEncryptedGrantCandidate::enforce();
        $this->devices->assertScope($user, $scope);
        abort_unless($data->encrypted && $data->protectedMetadata !== null
            && $data->plaintextMime === null && $data->file->getSize() <= 8 * 1024 * 1024 + 192, 422);

        return $this->uploads->handle($user, $data, authorizeReservation: function () use ($user, $scope, $data): void {
            // UploadFile already holds the recipient account lock via capacity check.
            $current = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->devices->assertScope($current, $scope);
            $connection = TelegramConnection::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($data->connection->id);
            abort_unless($connection->encryption_mode === 'contents_and_metadata' && is_array($connection->vault_envelope), 422);
        });
    }
}
