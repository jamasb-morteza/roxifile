<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Data\ConfigureConnectionEncryptionData;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConfigureConnectionEncryption
{
    public function handle(User $user, TelegramConnection $connection, ConfigureConnectionEncryptionData $data): TelegramConnection
    {
        return DB::transaction(function () use ($user, $connection, $data): TelegramConnection {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $connection = TelegramConnection::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($connection->id);
            $replacement = $this->normalize($data->envelope);
            if ($data->previousEnvelope !== null) {
                $previous = $connection->vault_envelope;
                $expected = $this->normalize($data->previousEnvelope);
                if ($data->scope !== null && $data->scope !== $connection->encryption_mode) {
                    throw ValidationException::withMessages(['scope' => 'The encryption scope cannot be changed after setup.']);
                }
                if (! in_array($connection->encryption_mode, ['contents', 'contents_and_metadata'], true) || $previous === null || $this->normalize($previous) !== $expected) {
                    throw ValidationException::withMessages(['envelope' => 'Vault material changed or is unavailable. Reload this page and unlock again.']);
                }
                $previous = $this->normalize($previous);
                if ($replacement['recovery'] !== $previous['recovery']
                    && ($replacement['salt'] !== $previous['salt'] || $replacement['password'] !== $previous['password'])) {
                    throw ValidationException::withMessages(['envelope' => 'Change only the password or the recovery key at a time.']);
                }
                $connection->update(['vault_envelope' => $replacement]);

                return $connection;
            }
            if (! config('telegram.contents_encryption_enabled') || $connection->status !== TelegramConnectionStatus::Connected
                || $connection->encryption_locked_at !== null || $connection->encryption_mode !== 'none'
                || $connection->files()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['envelope' => 'Encryption can only be enabled once, on an empty, connected, unlocked connection.']);
            }
            $connection->update(['encryption_mode' => $data->scope ?? 'contents', 'vault_envelope' => $replacement]);

            return $connection;
        });
    }

    /**
     * Canonical typed shape, independent of JSON object ordering.
     *
     * @param  array<string, mixed>  $envelope
     * @return array{version: 1, salt: string, iterations: 600000, password: array{iv: string, ciphertext: string}, recovery: array{iv: string, ciphertext: string}}
     */
    private function normalize(array $envelope): array
    {
        if (count($envelope) !== 5 || ! in_array($envelope['version'] ?? null, [1, '1'], true)
            || ! in_array($envelope['iterations'] ?? null, [600000, '600000'], true)
            || ! is_string($envelope['salt'] ?? null)) {
            throw ValidationException::withMessages(['envelope' => 'Invalid vault material.']);
        }

        return [
            'version' => 1,
            'salt' => $envelope['salt'],
            'iterations' => 600000,
            'password' => $this->normalizeWrap($envelope['password'] ?? null),
            'recovery' => $this->normalizeWrap($envelope['recovery'] ?? null),
        ];
    }

    /** @return array{iv: string, ciphertext: string} */
    private function normalizeWrap(mixed $wrap): array
    {
        if (! is_array($wrap) || count($wrap) !== 2
            || ! is_string($wrap['iv'] ?? null) || ! is_string($wrap['ciphertext'] ?? null)) {
            throw ValidationException::withMessages(['envelope' => 'Invalid vault material.']);
        }

        return ['iv' => $wrap['iv'], 'ciphertext' => $wrap['ciphertext']];
    }
}
