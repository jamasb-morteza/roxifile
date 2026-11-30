<?php

namespace App\Console\Commands;

use App\Domains\Telegram\Enums\ChatType;
use App\Domains\Telegram\Enums\TelegramConnectionStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramWorkerStatus;
use Illuminate\Console\Command;

class TelegramEncryptedQaPreflightCommand extends Command
{
    protected $signature = 'telegram:encrypted-qa-preflight';

    protected $description = 'Read-only readiness checks for explicitly designated encrypted Telegram QA destinations';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('QA preflight is restricted to local and testing environments.');

            return self::FAILURE;
        }

        $ready = true;
        $worker = TelegramWorkerStatus::find(1);
        if (! $worker?->isRunning() || ! $worker->roxi_connected || ! $worker->session_loaded) {
            $this->error('Worker is not ready for MTProto QA.');
            $ready = false;
        } else {
            $this->info('Worker heartbeat and MTProto session: ready.');
        }

        $destinations = [];
        foreach (['Sender', 'Recipient'] as $role) {
            $matches = TelegramConnection::query()->where('name', 'RoxiFile F.3 QA '.$role)->limit(2)->get();
            if ($matches->count() !== 1) {
                $this->error($role.': exactly one explicitly designated QA connection is required.');
                $ready = false;

                continue;
            }
            $connection = $matches->first();
            $destinations[] = $connection;
            if ($connection->status !== TelegramConnectionStatus::Connected
                || ! in_array($connection->method, [TelegramMethod::Roxi, TelegramMethod::Invite], true)
                || $connection->chat_id === null
                || ! in_array($connection->chat_type, [ChatType::Private, ChatType::Group, ChatType::Supergroup, ChatType::Channel], true)
                || ($connection->chat_type !== ChatType::Private && filled($connection->chat_username))
                || $connection->encryption_mode !== 'contents_and_metadata'
                || ! is_array($connection->vault_envelope) || $connection->vault_envelope === []
                || ! $connection->user?->hasVerifiedEmail() || $connection->user->deletion_requested_at !== null
                || $connection->files()->withTrashed()->exists()
                || TelegramConnection::query()->where('chat_id', $connection->chat_id)->where('id', '!=', $connection->id)->exists()) {
                $this->error($role.': requires an empty, connected, fully protected QA destination, a verified owner and no shared destination.');
                $ready = false;
            } else {
                $this->info($role.': local destination checks passed.');
            }
        }
        if (count($destinations) === 2 && ($destinations[0]->user_id === $destinations[1]->user_id
            || $destinations[0]->chat_id === $destinations[1]->chat_id)) {
            $this->error('Sender and recipient must have distinct owners and Telegram destinations.');
            $ready = false;
        }

        $this->warn('Read-only local checks cannot prove remote chat privacy, vault unlock or worker code freshness. Confirm those manually.');
        $this->line('No messages, files, accounts, vaults or sharing gates were changed.');

        return $ready ? self::SUCCESS : self::FAILURE;
    }
}
