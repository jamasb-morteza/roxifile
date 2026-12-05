<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Files\Actions\GuardStorageRetirement;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Data\UpdateTelegramConnectionData;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\RetractInviteCode;
use App\Domains\Telegram\Jobs\RevokePersonalTelegramConnectionJob;
use App\Domains\Telegram\Jobs\VerifyTelegramConnectionJob;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageTelegramConnection
{
    public function update(TelegramConnection $connection, UpdateTelegramConnectionData $data): TelegramConnection
    {
        DB::transaction(function () use ($connection, $data): void {
            User::query()->whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $connection = TelegramConnection::query()->lockForUpdate()->findOrFail($connection->id);
            if ($data->updateProxy && ($connection->telegram_proxy_id !== $data->proxyId || $connection->proxy_bypass !== $data->proxyBypass)) {
                app(GuardStorageRetirement::class)->connection($connection->user_id, $connection->id);
                if (! in_array($connection->method, [TelegramMethod::Bot, TelegramMethod::Personal], true)) {
                    throw ValidationException::withMessages(['telegram_proxy_id' => 'Shared Roxi connections use the worker default proxy.']);
                }
                if (FileOperation::query()->where('telegram_connection_id', $connection->id)->whereNotIn('status', ['completed', 'cancelled', 'failed'])->exists()) {
                    throw ValidationException::withMessages(['telegram_proxy_id' => 'Finish or cancel active transfers before changing the proxy.']);
                }
                if ($data->proxyId !== null) {
                    TelegramProxy::query()->lockForUpdate()->findOrFail($data->proxyId);
                }
                $connection->telegram_proxy_id = $data->proxyId;
                $connection->proxy_bypass = $data->proxyBypass;
            }
            if ($data->name !== null) {
                $name = trim($data->name);
                if ($name === '') {
                    throw new \InvalidArgumentException('Connection name cannot be empty.');
                }
                $connection->name = $name;
            }
            if ($data->updateDescription) {
                $connection->description = $data->description === null || trim($data->description) === '' ? null : trim($data->description);
            }
            if ($data->enabled === false && $connection->status !== TelegramConnectionStatus::Disabled) {
                app(GuardStorageRetirement::class)->connection($connection->user_id, $connection->id);
                $connection->metadata = array_merge($connection->metadata ?? [], ['status_before_disable' => $connection->status->value]);
                $connection->status = TelegramConnectionStatus::Disabled;
            } elseif ($data->enabled === true && $connection->status === TelegramConnectionStatus::Disabled) {
                $connection->status = $connection->method === TelegramMethod::Personal
                    && ($connection->metadata['personal_login_step'] ?? null) === 'connected'
                    && $connection->account->status === TelegramAccountStatus::Connected
                    ? TelegramConnectionStatus::Connected
                    : ($connection->chat_id === null ? TelegramConnectionStatus::Pending : TelegramConnectionStatus::Reconnecting);
            }
            if ($data->syncCaptionTags !== null) {
                $connection->metadata = array_merge($connection->metadata ?? [], ['sync_caption_tags' => $data->syncCaptionTags]);
            }
            $connection->save();
        });
        $connection->refresh();
        if ($connection->status === TelegramConnectionStatus::Reconnecting && ($data->enabled === true || $data->updateProxy)) {
            VerifyTelegramConnectionJob::dispatch($connection->id);
        }

        return $connection->refresh();
    }

    public function delete(TelegramConnection $connection, bool $deleteFiles = false): bool
    {
        $deleted = DB::transaction(function () use ($connection, $deleteFiles): bool {
            User::query()->whereKey($connection->user_id)->lockForUpdate()->firstOrFail();
            $connection = TelegramConnection::query()->lockForUpdate()->findOrFail($connection->id);
            app(GuardStorageRetirement::class)->connection($connection->user_id, $connection->id);
            if (ResumableUpload::query()->where('telegram_connection_id', $connection->id)->where('state', '!=', 'cleaned')->exists()) {
                throw new \InvalidArgumentException('Cancel resumable uploads before deleting this connection.');
            }
            if (FileOperation::query()->where('telegram_connection_id', $connection->id)->whereNotIn('status', ['completed', 'cancelled', 'failed'])->exists()) {
                throw new \InvalidArgumentException('Finish or cancel active transfers before deleting this connection.');
            }
            $files = File::withTrashed()->where('telegram_connection_id', $connection->id);
            if ($files->exists()) {
                if (! $deleteFiles) {
                    throw new \InvalidArgumentException('This connection still has file records, including Trash. Confirm removal of those records from the RoxiFile database to delete this connection.');
                }
                foreach ($files->cursor() as $file) {
                    $file->forceDelete();
                }
            }
            if ($connection->method === TelegramMethod::Personal) {
                $connection->forceFill([
                    'status' => TelegramConnectionStatus::Disabled,
                    'provision_code_hash' => null,
                    'provision_code_encrypted' => null,
                    'last_error' => null,
                    'last_error_at' => null,
                    'metadata' => array_merge($connection->metadata ?? [], ['personal_login_step' => 'revoking']),
                ])->save();
                $connection->account()->update(['credentials' => null]);

                return false;
            }
            if (! empty($connection->metadata['dm_message_id'])) {
                $connection->forceFill([
                    'status' => TelegramConnectionStatus::Disabled, 'provision_code_hash' => null,
                    'provision_code_encrypted' => null, 'metadata' => array_merge($connection->metadata ?? [], ['removing' => true]),
                ])->save();

                return false;
            }
            $account = $connection->account;
            $connection->forceDelete();
            if ($account->method === TelegramMethod::Bot && ! $account->connections()->withTrashed()->exists() && ! $account->files()->withTrashed()->exists()) {
                $account->forceDelete();
            }

            return true;
        });
        if (! $deleted) {
            if ($connection->method === TelegramMethod::Personal) {
                RevokePersonalTelegramConnectionJob::dispatch($connection->id, $connection->telegram_account_id);
            } else {
                RetractInviteCode::dispatch($connection->id);
            }
        }

        return ! TelegramConnection::query()->whereKey($connection->id)->exists();
    }
}
