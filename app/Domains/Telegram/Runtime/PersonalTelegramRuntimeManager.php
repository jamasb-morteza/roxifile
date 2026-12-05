<?php

namespace App\Domains\Telegram\Runtime;

use App\Domains\Telegram\Contracts\PersonalTelegramSessionClient;
use App\Domains\Telegram\Data\PersonalTelegramUploadData;
use App\Domains\Telegram\Data\TelegramUploadResult;
use App\Domains\Telegram\Enums\PersonalTelegramLoginOutcome;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Services\TelegramProxyResolver;
use Illuminate\Support\Facades\File;

class PersonalTelegramRuntimeManager
{
    public function __construct(private readonly PersonalTelegramSessionClient $sessions) {}

    /** @return PersonalTelegramLoginOutcome|array{svg: string, expiry: int} */
    public function qrLogin(TelegramAccount $account): PersonalTelegramLoginOutcome|array
    {
        return $this->sessions->qrLogin($this->configuredSessionName($account));
    }

    public function requestCode(TelegramAccount $account, string $phone): void
    {
        $this->sessions->requestCode($this->configuredSessionName($account), $phone);
    }

    public function completeCode(TelegramAccount $account, string $code): PersonalTelegramLoginOutcome
    {
        return $this->sessions->completeCode($this->configuredSessionName($account), $code);
    }

    public function completePassword(TelegramAccount $account, string $password): void
    {
        $this->sessions->completePassword($this->configuredSessionName($account), $password);
    }

    public function revoke(TelegramAccount $account): void
    {
        $this->sessions->revoke($this->configuredSessionName($account));
    }

    /**
     * @param  callable(int, int): void  $onProgress
     */
    public function upload(TelegramAccount $account, PersonalTelegramUploadData $data, TelegramUploadContent $content, callable $onProgress): TelegramUploadResult
    {
        return $this->sessions->upload($this->configuredSessionName($account), $data, $content, $onProgress);
    }

    public function download(TelegramAccount $account, int $messageId, string $destinationPath): void
    {
        $this->sessions->download($this->configuredSessionName($account), $messageId, $destinationPath);
    }

    public function delete(TelegramAccount $account, int $messageId): void
    {
        $this->sessions->delete($this->configuredSessionName($account), $messageId);
    }

    public function exists(TelegramAccount $account, int $messageId): bool
    {
        return $this->sessions->exists($this->configuredSessionName($account), $messageId);
    }

    public function retirementPresence(TelegramAccount $account, int $messageId): ?bool
    {
        if (! $this->sessions instanceof MadelineProtoPersonalTelegramSessionClient) {
            return null;
        }

        return $this->sessions->retirementPresence($this->configuredSessionName($account), $messageId);
    }

    public function partOperation(TelegramAccount $account, callable $operation, ?int $expectedSelf = null, ?MadelineProtoTransferDeadline $deadline = null, bool $allowTemporaryReconnect = true): bool
    {
        if (! $this->sessions instanceof MadelineProtoPersonalTelegramSessionClient) {
            throw new RuntimeNotAvailable('Personal part runtime not available.');
        }

        $name = $this->configuredSessionName($account, $allowTemporaryReconnect && $expectedSelf !== null && $expectedSelf > 0 && $deadline !== null, true);

        return $this->sessions->partOperation($name, $operation, $expectedSelf, $deadline, $allowTemporaryReconnect);
    }

    public function musicOperation(TelegramAccount $account, callable $operation): mixed
    {
        if (! $this->sessions instanceof MadelineProtoPersonalTelegramSessionClient) {
            throw new RuntimeNotAvailable('Music runtime unavailable.');
        }

        return $this->sessions->musicOperation($this->configuredSessionName($account), $operation);
    }

    /** @return array<int, array{id: string, name: string, type: string}> */
    public function musicDialogs(TelegramAccount $account): array
    {
        if (! $this->sessions instanceof MadelineProtoPersonalTelegramSessionClient) {
            throw new RuntimeNotAvailable('Music discovery runtime unavailable.');
        }

        return $this->sessions->musicDialogs($this->configuredSessionName($account));
    }

    public function verify(TelegramAccount $account): void
    {
        $this->sessions->verify($this->configuredSessionName($account));
    }

    public function knownProxy(TelegramAccount $account): ?array
    {
        return $this->sessions instanceof MadelineProtoPersonalTelegramSessionClient
            ? $this->sessions->knownProxy($this->sessionNameFor($account)) : null;
    }

    private function configuredSessionName(TelegramAccount $account, bool $temporary = false, bool $part = false): string
    {
        $name = $this->sessionNameFor($account);
        if ($this->sessions instanceof MadelineProtoPersonalTelegramSessionClient) {
            $health = app(TransferRouteHealth::class);
            $selection = $health->personalHandoffEnabled()
                ? $health->personalSelection($account, $this->sessions->knownProxy($name), $temporary)
                : ['proxy' => app(TelegramProxyResolver::class)->forAccount($account), 'handoff' => false];
            if ($part && isset($selection['scope']) && ! $health->allows($selection['scope'])) {
                throw new PersonalSessionBusy;
            }
            $this->sessions->configureProxy($name, $selection['proxy'], $selection['handoff']);
        }

        return $name;
    }

    public function sessionNameFor(TelegramAccount $account): string
    {
        if ($account->method !== TelegramMethod::Personal || $account->is_system || $account->user_id === null) {
            throw new \InvalidArgumentException('A personal Telegram account must have an owner.');
        }

        $directory = storage_path('app/private/madeline/personal');
        File::ensureDirectoryExists($directory, 0700);

        $key = (string) config('app.key');
        $identity = $account->user_id.':'.$account->getKey();

        return $directory.'/'.hash_hmac('sha256', $identity, $key);
    }
}
