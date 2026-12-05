<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
use App\Domains\Telegram\Contracts\PersonalTelegramSessionClient;
use App\Domains\Telegram\Data\PersonalTelegramUploadData;
use App\Domains\Telegram\Data\TelegramUploadResult;
use App\Domains\Telegram\Enums\PersonalTelegramLoginOutcome;
use danog\MadelineProto\API;
use danog\MadelineProto\RPCErrorException;
use danog\MadelineProto\SecurityException;
use Throwable;

class MadelineProtoPersonalTelegramSessionClient implements PersonalTelegramSessionClient
{
    /** @var array<string, API> */
    private array $sessions = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $proxies = [];

    /** @var array<string, string> */
    private array $activeProxyHashes = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $activeProxyConfigs = [];

    /** @var array<string, bool> */
    private array $handoffAllowed = [];

    /** @return array{proxy:?array}|null */
    public function knownProxy(string $sessionName): ?array
    {
        return isset($this->sessions[$sessionName]) && array_key_exists($sessionName, $this->activeProxyConfigs)
            ? ['proxy' => $this->activeProxyConfigs[$sessionName]] : null;
    }

    private function handoff(string $sessionName, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity): void
    {
        $old = config('telegram');
        $old['proxy_config'] = $this->activeProxyConfigs[$sessionName];
        $next = config('telegram');
        $next['proxy_config'] = $this->proxies[$sessionName] ?? null;
        $assertOwnership = static function (): void {
            if (RoxiEventHandler::$stopRequested || RoxiEventHandler::$lock === null || ! RoxiEventHandler::$lock->refresh()) {
                throw new RuntimeNotAvailable('Personal IPC worker runtime not available.');
            }
        };
        // Do not call the ordinary session() with new settings until the old
        // client is detached, its destructor completed and vendor lock free.
        $assertOwnership();
        $this->factory->stagePersonalHandoff($this->sessions[$sessionName], $old, $next, $sessionName, $expectedSelf, $deadline, $activity, $assertOwnership);
        $this->factory->disconnectPersonal($this->sessions[$sessionName], $sessionName, $deadline, $activity);
        $oldApi = \WeakReference::create($this->sessions[$sessionName]);
        unset($this->sessions[$sessionName], $this->activeProxyHashes[$sessionName], $this->activeProxyConfigs[$sessionName]);
        $this->factory->finalizePersonalDisconnect($deadline, $activity);
        if ($oldApi->get() !== null) {
            throw new RuntimeException('Personal IPC client did not detach.');
        }
        $this->factory->stopDirtyPersonal($next, $sessionName, $expectedSelf, $deadline, $assertOwnership);
        $this->factory->assertPersonalStopped($sessionName);
        $assertOwnership();
        $deadline->throwIfRequested();
        // Another fiber may change the configured route while the stop yields.
        if (($this->proxies[$sessionName] ?? null) !== $next['proxy_config']) {
            throw new RuntimeException('Personal handoff configuration changed.');
        }
        $api = MadelineProtoPartTransport::awaitIpcCall(fn () => $this->factory->makePersonal($next, $sessionName), $deadline, $activity);
        $this->factory->verifyPersonalHandoff($api, $next, $sessionName, $expectedSelf, $deadline, $activity, $assertOwnership);
        if (($this->proxies[$sessionName] ?? null) !== $next['proxy_config']) {
            throw new RuntimeException('Personal handoff configuration changed.');
        }
        $this->sessions[$sessionName] = $api;
        $this->activeProxyConfigs[$sessionName] = $next['proxy_config'];
        $this->activeProxyHashes[$sessionName] = hash('sha256', serialize($next['proxy_config']));
    }

    /** @var array<string, PersonalSessionActivity> */
    private array $activities = [];

    public function __construct(private readonly MadelineProtoFactory $factory) {}

    private function activity(string $sessionName): PersonalSessionActivity
    {
        return $this->activities[$sessionName] ??= (config('resumable-upload.auto_reconnect_enabled') || config('resumable-upload.auto_dirty_recovery_enabled') || config('resumable-upload.personal_proxy_handoff_enabled') || PersonalSessionFence::exists($sessionName))
            ? new PersonalSessionActivity(new PersonalSessionFence($sessionName), static function (): void {
                if (RoxiEventHandler::$stopRequested || RoxiEventHandler::$lock === null || ! RoxiEventHandler::$lock->refresh()) {
                    throw new RuntimeNotAvailable('Personal IPC worker runtime not available.');
                }
            })
            : new PersonalSessionActivity;
    }

    /** @param array<string, mixed>|null $proxy */
    public function configureProxy(string $sessionName, ?array $proxy, bool $allowHandoff = false): void
    {
        if (($this->activities[$sessionName] ?? null)?->isExclusive()) {
            throw new PersonalSessionBusy;
        }
        $this->proxies[$sessionName] = $proxy;
        $this->handoffAllowed[$sessionName] = $allowHandoff;
    }

    /** @return PersonalTelegramLoginOutcome|array{svg: string, expiry: int} */
    public function qrLogin(string $sessionName): PersonalTelegramLoginOutcome|array
    {
        $release = null;
        try {
            $release = $this->activity($sessionName)->enter();
            $api = $this->session($sessionName);
            $qr = $api->qrLogin();

            if ($qr !== null) {
                return ['svg' => $qr->getQRSvg(280), 'expiry' => $qr->expiry];
            }

            return match ($api->getAuthorization()) {
                API::WAITING_PASSWORD => PersonalTelegramLoginOutcome::PasswordRequired,
                API::LOGGED_IN => PersonalTelegramLoginOutcome::Connected,
                default => throw new PersonalTelegramLoginException('temporary', true, 3),
            };
        } catch (Throwable $exception) {
            $this->inhibitOnUncertain($sessionName, $exception);
            throw $this->loginException($exception, 'qr');
        } finally {
            $release?->__invoke();
        }
    }

    public function requestCode(string $sessionName, string $phone): void
    {
        $release = null;
        try {
            $release = $this->activity($sessionName)->enter();
            $this->session($sessionName)->phoneLogin($phone);
        } catch (Throwable $exception) {
            $this->inhibitOnUncertain($sessionName, $exception);
            throw $this->loginException($exception, 'phone');
        } finally {
            $release?->__invoke();
        }
    }

    public function completeCode(string $sessionName, string $code): PersonalTelegramLoginOutcome
    {
        $release = null;
        try {
            $release = $this->activity($sessionName)->enter();
            $api = $this->session($sessionName);
            $api->completePhoneLogin($code);

            return match ($api->getAuthorization()) {
                API::WAITING_PASSWORD => PersonalTelegramLoginOutcome::PasswordRequired,
                API::LOGGED_IN => PersonalTelegramLoginOutcome::Connected,
                default => throw new PersonalTelegramLoginException('failed'),
            };
        } catch (Throwable $exception) {
            $this->inhibitOnUncertain($sessionName, $exception);
            throw $this->loginException($exception, 'code');
        } finally {
            $release?->__invoke();
        }
    }

    public function completePassword(string $sessionName, string $password): void
    {
        $release = null;
        try {
            $release = $this->activity($sessionName)->enter();
            $api = $this->session($sessionName);
            $api->complete2faLogin($password);

            if ($api->getAuthorization() !== API::LOGGED_IN) {
                throw new PersonalTelegramLoginException('failed');
            }
        } catch (Throwable $exception) {
            $this->inhibitOnUncertain($sessionName, $exception);
            throw $this->loginException($exception, 'password');
        } finally {
            $release?->__invoke();
        }
    }

    public function revoke(string $sessionName): void
    {
        $release = null;
        try {
            $release = $this->activity($sessionName)->enter();
            $this->session($sessionName)->logout();
            unset($this->sessions[$sessionName]);
        } catch (Throwable $exception) {
            $this->inhibitOnUncertain($sessionName, $exception);
            throw $this->loginException($exception, 'revoke');
        } finally {
            $release?->__invoke();
        }
    }

    public function upload(string $sessionName, PersonalTelegramUploadData $data, TelegramUploadContent $content, callable $onProgress): TelegramUploadResult
    {
        return $this->withAuthenticatedSession($sessionName, function (API $api, PersonalSessionActivity $activity) use ($data, $content, $onProgress): TelegramUploadResult {
            $deadline = $this->transferDeadline();
            $lastReported = 0;
            $onProgressWrapped = function (float $percent) use ($onProgress, $data, &$lastReported): void {
                $bytes = (int) floor(min(100, max(0, $percent)) / 100 * $data->fileSize);
                $now = time();

                if ($now - $lastReported >= 1 || $percent >= 100.0) {
                    $lastReported = $now;
                    $onProgress($bytes, $data->fileSize);
                }
            };

            $read = static function (int $offset, int $size, ?Cancellation $cancellation = null) use ($content, $data, $deadline): string {
                $deadline->throwIfRequested();
                $cancellation?->throwIfRequested();
                app(OperationLease::class)->throwIfCancelled($data->operationId);

                return $content->read(max(1, $size), $deadline);
            };
            $uploaded = $api->isIpc()
                ? MadelineProtoIpcTransfer::forApi($api, $activity)->upload($read, $content->size(), $data->mimeType, $data->fileName, $onProgressWrapped, $deadline)
                : $api->uploadFromCallable($read, $content->size(), $data->mimeType, $data->fileName, cb: $onProgressWrapped, seekable: false, cancellation: $deadline);
            $deadline->throwIfRequested();

            $lease = app(OperationLease::class);
            $lease->beginSend($data->operationId);

            try {
                $message = $this->sendMedia($api, [
                    'peer' => ['_' => 'inputPeerSelf'],
                    'media' => [
                        '_' => 'inputMediaUploadedDocument',
                        'file' => $uploaded,
                        'mime_type' => $data->mimeType,
                        'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $data->fileName]],
                    ],
                    'random_id' => $data->randomId,
                    'message' => $data->caption,
                    'entities' => [],
                ]);
            } catch (RPCErrorException $exception) {
                $lease->updateMetadata($data->operationId, ['send_started_at' => null]);
                throw $exception;
            }

            if (($message['_'] ?? '') !== 'updateShortSentMessage') {
                $updates = $message['updates'] ?? [];
                $message = [];
                foreach ($updates as $update) {
                    if (in_array($update['_'] ?? '', ['updateNewMessage', 'updateNewChannelMessage'], true)) {
                        $message = $update['message'] ?? [];
                        break;
                    }
                }
            }

            $messageId = (int) ($message['id'] ?? 0);
            if ($messageId < 1) {
                throw new \RuntimeException('Telegram did not confirm the uploaded message.');
            }

            $result = new TelegramUploadResult(
                telegramMessageId: $messageId,
                telegramMediaId: isset($message['media']) ? (json_encode($message['media']) ?: null) : null,
            );

            $lease->assertOwned($data->operationId);
            $lease->updateMetadata($data->operationId, [
                'upload_result' => [
                    'message_id' => $result->telegramMessageId,
                    'media_id' => $result->telegramMediaId,
                    'file_id' => $result->telegramFileId,
                ],
            ]);

            return $result;
        });
    }

    public function download(string $sessionName, int $messageId, string $destinationPath): void
    {
        $this->withAuthenticatedSession($sessionName, function (API $api, PersonalSessionActivity $activity) use ($messageId, $destinationPath): void {
            $message = $this->findMessage($api, $messageId);
            if ($message === null || ! is_array($message['media'] ?? null)) {
                throw new \RuntimeException('The Telegram message for this file is unavailable.');
            }

            $deadline = $this->transferDeadline();
            if ($api->isIpc()) {
                MadelineProtoIpcTransfer::forApi($api, $activity)->download($message['media'], $destinationPath, $deadline);
            } else {
                $api->downloadToFile($message['media'], $destinationPath, cancellation: $deadline);
            }
            $deadline->throwIfRequested();
        });
    }

    private function transferDeadline(): MadelineProtoTransferDeadline
    {
        return new MadelineProtoTransferDeadline(max(30, (int) config('telegram.worker.transfer_attempt_timeout_seconds', 900)));
    }

    public function delete(string $sessionName, int $messageId): void
    {
        $this->withAuthenticatedSession($sessionName, function (API $api) use ($messageId): void {
            if ($this->findMessage($api, $messageId) === null) {
                return;
            }

            $api->messages->deleteMessages(id: [$messageId], revoke: true);
        });
    }

    public function exists(string $sessionName, int $messageId): bool
    {
        return $this->withAuthenticatedSession(
            $sessionName,
            fn (API $api): bool => $this->findMessage($api, $messageId) !== null,
        );
    }

    public function retirementPresence(string $sessionName, int $messageId): ?bool
    {
        return $this->withAuthenticatedSession($sessionName, function (API $api) use ($messageId): ?bool {
            $self = $api->getSelf();
            if (! is_array($self) || ! is_int($self['id'] ?? null) || $self['id'] < 1) {
                throw new PersonalTelegramSessionUnavailable;
            }

            return PersonalTelegramMessageLookup::retirementPresence($api->messages->getMessages(id: [$messageId]), $messageId, $self['id']);
        });
    }

    public function partOperation(string $sessionName, callable $operation, ?int $expectedSelf = null, ?MadelineProtoTransferDeadline $deadline = null, bool $allowTemporaryReconnect = true): bool
    {
        $activity = $this->activity($sessionName);
        // A detached IPC future may outlive its request deadline. Never
        // start another native operation on this session until it settles,
        // even when optional automatic reconnect is disabled.
        if ($activity->hasNativeCalls()) {
            throw new PersonalSessionBusy;
        }
        // A verified cross-process dirty handoff is safe for reconciliation.
        // Only temporary parts may request an in-process reconnect after an
        // uncertain transport outcome. Publication must retain that inhibition.
        $eligible = $allowTemporaryReconnect && $expectedSelf !== null && $expectedSelf > 0 && $deadline !== null
            && config('resumable-upload.auto_reconnect_enabled');
        $known = $this->knownProxy($sessionName);
        $configured = $this->proxies[$sessionName] ?? null;
        if ($known !== null && $known['proxy'] !== $configured
            && $allowTemporaryReconnect && $expectedSelf !== null && $expectedSelf > 0 && $deadline !== null
            && config('resumable-upload.personal_proxy_handoff_enabled')
            && ($this->handoffAllowed[$sessionName] ?? false)
            && app(AdaptiveWorkerCapacity::class)->adaptive()
            && $known['proxy'] !== null && $configured !== null) {
            $this->handoffAllowed[$sessionName] = false;
            if (! $activity->handoffIfIdle(fn () => $this->handoff($sessionName, $expectedSelf, $deadline, $activity))) {
                throw new PersonalSessionBusy;
            }
        }
        if ($known !== null && $this->knownProxy($sessionName)['proxy'] !== $configured
            && config('resumable-upload.personal_proxy_handoff_enabled')) {
            // No permission to switch (publication, disabled alternate,
            // cooldown or direct route). Preserve the generation and attempts.
            throw new PersonalSessionBusy;
        }
        $recoveredDirty = false;
        if ($expectedSelf !== null && $expectedSelf > 0 && $deadline !== null
            && config('resumable-upload.auto_dirty_recovery_enabled')) {
            $recoveredDirty = $activity->recoverDirty(function () use ($sessionName, $expectedSelf, $deadline): void {
                $assertOwnership = static function (): void {
                    if (RoxiEventHandler::$stopRequested || RoxiEventHandler::$lock === null || ! RoxiEventHandler::$lock->refresh()) {
                        throw new RuntimeNotAvailable('Personal IPC worker runtime not available.');
                    }
                };
                $config = config('telegram');
                $config['proxy_config'] = $this->proxies[$sessionName] ?? null;
                $assertOwnership();
                $this->factory->stopDirtyPersonal($config, $sessionName, $expectedSelf, $deadline, $assertOwnership);
                unset($this->sessions[$sessionName], $this->activeProxyHashes[$sessionName], $this->activeProxyConfigs[$sessionName]);
            });
        }
        if ($eligible && ! RoxiEventHandler::$stopRequested && RoxiEventHandler::$lock !== null) {
            $activity->reconnectIfIdle(function () use ($sessionName, $expectedSelf, $deadline, $activity): void {
                $assertOwnership = static function (): void {
                    if (RoxiEventHandler::$stopRequested || RoxiEventHandler::$lock === null || ! RoxiEventHandler::$lock->refresh()) {
                        throw new RuntimeNotAvailable('Personal IPC worker runtime not available.');
                    }
                };
                $assertOwnership();
                $this->factory->restartPersonal($this->session($sessionName), $sessionName, $expectedSelf, $deadline, $activity, $assertOwnership);
            });
        }
        if ($eligible && $activity->awaitingDrain()) {
            throw new PersonalSessionBusy;
        }
        try {
            $result = $this->withAuthenticatedSession($sessionName, function (API $api, PersonalSessionActivity $activity) use ($operation, $recoveredDirty, $sessionName, $expectedSelf, $deadline): mixed {
                if ($recoveredDirty) {
                    $config = config('telegram');
                    $config['proxy_config'] = $this->proxies[$sessionName] ?? null;
                    try {
                        $this->factory->verifyRecoveredPersonal($api, $config, $sessionName, $expectedSelf, $deadline, $activity);
                    } catch (Throwable $error) {
                        $activity->quarantine();
                        throw $error;
                    }
                }

                return $operation($api, $activity);
            }, temporaryPart: $eligible || ($allowTemporaryReconnect && $expectedSelf !== null && $expectedSelf > 0 && $deadline !== null
                && app(TransferRouteHealth::class)->personalHandoffEnabled()), deadline: $deadline);
            if ($eligible && $result) {
                $activity->recovered();
            }

            return $result;
        } catch (Throwable $error) {
            if ($eligible && $this->isTransportFailure($error)) {
                $activity->requestReconnect();
            }
            throw $error;
        }
    }

    public function musicOperation(string $sessionName, callable $operation): mixed
    {
        return $this->withAuthenticatedSession($sessionName, $operation);
    }

    /** @return array<int, array{id: string, name: string, type: string}> */
    public function musicDialogs(string $sessionName): array
    {
        return $this->withAuthenticatedSession($sessionName, fn (API $api): array => (new MusicDialogList)->read(
            $api->getDialogIds(), fn (int $id): array => $api->getInfo($id),
        ));
    }

    public function verify(string $sessionName): void
    {
        $this->withAuthenticatedSession($sessionName, static function (API $api): void {
            $api->getInfo('me');
        });
    }

    /**
     * MadelineProto's namespace dispatcher accepts raw TL arguments, including
     * random_id, which is omitted from the generated IDE-only method signature.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sendMedia(API $api, array $arguments): array
    {
        return $api->messages->sendMedia(...$arguments);
    }

    /** @return array<string, mixed>|null */
    private function findMessage(API $api, int $messageId): ?array
    {
        $self = $api->getSelf();
        if (! is_array($self) || ! is_int($self['id'] ?? null) || $self['id'] < 1) {
            throw new PersonalTelegramSessionUnavailable;
        }

        $result = $api->messages->getMessages(id: [$messageId]);

        return PersonalTelegramMessageLookup::find($result, $messageId, $self['id']);
    }

    /** @template T
     * @param  callable(API, PersonalSessionActivity): T  $operation
     * @return T
     */
    private function withAuthenticatedSession(string $sessionName, callable $operation, bool $temporaryPart = false, ?MadelineProtoTransferDeadline $deadline = null): mixed
    {
        $activity = $this->activity($sessionName);
        $release = $activity->enter();
        try {
            $api = $deadline === null ? $this->session($sessionName)
                : MadelineProtoPartTransport::awaitIpcCall(fn () => $this->session($sessionName), $deadline, $activity);
            $authorization = $deadline === null ? $api->getAuthorization()
                : MadelineProtoPartTransport::awaitIpcCall($api->getAuthorization(...), $deadline, $activity);
            if ($authorization !== API::LOGGED_IN) {
                throw new PersonalTelegramSessionUnavailable;
            }

            return $operation($api, $activity);
        } catch (Throwable $exception) {
            if (! $temporaryPart) {
                $this->inhibitOnUncertain($sessionName, $exception);
            }
            if ($exception instanceof PersonalTelegramSessionUnavailable) {
                unset($this->sessions[$sessionName]);
                throw $exception;
            }

            if ($this->isSessionUnavailable($exception)) {
                unset($this->sessions[$sessionName]);

                throw new PersonalTelegramSessionUnavailable($exception);
            }

            throw $exception;
        } finally {
            $release();
        }
    }

    private function isTransportFailure(Throwable $error): bool
    {
        $decision = ErrorClassifier::classify($error);

        return $decision->retryable && in_array($decision->kind, ['timeout', 'network'], true);
    }

    private function inhibitOnUncertain(string $sessionName, Throwable $error): void
    {
        if (! $error instanceof RuntimeNotAvailable && ($this->isTransportFailure($error) || $error instanceof CancelledException)) {
            $this->activity($sessionName)->inhibitReconnect();
        }
    }

    private function isSessionUnavailable(Throwable $exception): bool
    {
        $reason = strtoupper($exception instanceof RPCErrorException ? $exception->rpc : $exception->getMessage());

        foreach ([
            'SESSION_EXPIRED',
            'SESSION_PASSWORD_NEEDED',
            'AUTH_KEY_UNREGISTERED',
            'AUTH_KEY_INVALID',
            'USER_DEACTIVATED',
            'USER_DEACTIVATED_BAN',
            'UNAUTHORIZED',
            'SESSION_REVOKED',
        ] as $unavailableReason) {
            if (str_contains($reason, $unavailableReason)) {
                return true;
            }
        }

        return $exception instanceof SecurityException;
    }

    private function session(string $sessionName): API
    {
        $config = config('telegram');
        $config['proxy_config'] = $this->proxies[$sessionName] ?? null;
        $fingerprint = hash('sha256', serialize($config['proxy_config']));

        if (isset($this->sessions[$sessionName]) && ($this->activeProxyHashes[$sessionName] ?? null) !== $fingerprint) {
            throw new PersonalTelegramLoginException('temporary', true, 30);
        }

        if (! isset($this->sessions[$sessionName]) && config('resumable-upload.personal_proxy_handoff_enabled')) {
            // The pinned vendor API constructor queues updateSettings when
            // attaching to a live daemon. Do not silently change a cold
            // session. Dirty recovery may first prove shutdown; otherwise
            // an operator must stop the previous IPC instance.
            if (! PersonalSessionFence::daemonStopped($sessionName)) {
                throw new PersonalSessionBusy;
            }
        }
        $api = $this->sessions[$sessionName] ??= $this->factory->makePersonal($config, $sessionName);
        $this->activeProxyHashes[$sessionName] = $fingerprint;
        $this->activeProxyConfigs[$sessionName] = $config['proxy_config'];

        return $api;
    }

    private function loginException(Throwable $exception, string $stage): PersonalTelegramLoginException
    {
        if ($exception instanceof PersonalTelegramLoginException) {
            return $exception;
        }

        if ($exception instanceof PersonalTelegramStorageUnavailable) {
            return new PersonalTelegramLoginException('storage_not_confirmed');
        }

        $reason = strtoupper($exception instanceof RPCErrorException ? $exception->rpc : $exception->getMessage());

        if (str_contains($reason, 'PHONE_CODE_INVALID')) {
            return new PersonalTelegramLoginException('invalid_code');
        }

        if (str_contains($reason, 'PHONE_CODE_EXPIRED') || str_contains($reason, 'PHONE_CODE_EMPTY')) {
            return new PersonalTelegramLoginException('expired_code');
        }

        if (str_contains($reason, 'PASSWORD_HASH_INVALID')) {
            return new PersonalTelegramLoginException('invalid_password');
        }

        if ($stage === 'phone' && str_contains($reason, 'PHONE_NUMBER_INVALID')) {
            return new PersonalTelegramLoginException('invalid_phone');
        }

        $decision = ErrorClassifier::classify($exception);

        return $decision->retryable
            ? new PersonalTelegramLoginException('temporary', true, $decision->delaySeconds ?? 5)
            : new PersonalTelegramLoginException('failed');
    }
}
