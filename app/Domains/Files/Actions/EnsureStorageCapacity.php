<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;

class EnsureStorageCapacity
{
    public function __construct(private readonly StorageAccounting $accounting) {}

    public function handle(User $user, int $additionalBytes = 0, int $temporaryBytes = 0, ?int $connectionId = null): void
    {
        $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        if ($user->deletion_requested_at !== null && ($additionalBytes > 0 || $temporaryBytes > 0)) {
            throw new \InvalidArgumentException('Account deletion is in progress. New transfers are disabled.');
        }
        $totals = $this->accounting->totals($user);
        if ($totals['limit_bytes'] < $totals['used_bytes'] + $additionalBytes) {
            throw new \InvalidArgumentException('Your storage limit has been reached. Permanently delete files to free space.');
        }
        if ($additionalBytes > 0 && $connectionId !== null) {
            // The owner row is already locked for the whole reservation
            // transaction, including quota edits. Check only growth.
            $connection = TelegramConnection::query()->where('user_id', $user->id)->findOrFail($connectionId);
            if ($connection->storage_limit_bytes !== null) {
                $destination = $this->accounting->totals($user, $connectionId);
                if ($additionalBytes > (int) $connection->storage_limit_bytes - $destination['used_bytes']) {
                    throw new \InvalidArgumentException('This Storage Chat has reached its storage quota.');
                }
            }
        }
        if ($totals['active_operations'] >= $totals['active_limit']) {
            throw new \InvalidArgumentException('Too many transfers are active. Wait for them to finish before starting another.');
        }
        if ($totals['temp_limit_bytes'] < $totals['temp_bytes'] + $temporaryBytes) {
            throw new \InvalidArgumentException('Your temporary transfer space is full. Wait for active transfers to finish.');
        }
    }
}
