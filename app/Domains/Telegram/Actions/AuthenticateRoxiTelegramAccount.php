<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Telegram\Contracts\RoxiLoginSessionClient;
use App\Domains\Telegram\Data\CompleteRoxiLoginCodeData;
use App\Domains\Telegram\Data\CompleteRoxiLoginPasswordData;
use App\Domains\Telegram\Data\StartRoxiLoginData;
use App\Domains\Telegram\Enums\RoxiLoginStep;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Runtime\RoxiLoginException;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class AuthenticateRoxiTelegramAccount
{
    public const SESSION_STEP_KEY = 'telegram.roxi_login.step';

    public const SESSION_LOCK_OWNER_KEY = 'telegram.roxi_login.lock_owner';

    public const ACTIVE_CACHE_KEY = 'telegram.roxi_login.in_progress';

    private const FLOW_TTL_SECONDS = 900;

    public function __construct(private readonly RoxiLoginSessionClient $client) {}

    public function start(StartRoxiLoginData $data, Session $session): RoxiLoginStep
    {
        $this->assertConfigured();

        if ($session->has(self::SESSION_LOCK_OWNER_KEY)) {
            if ($this->ownsFlowLock((string) $session->get(self::SESSION_LOCK_OWNER_KEY))) {
                throw new RoxiLoginException('login_in_progress', 'Continue or cancel the Roxi sign-in already in progress.', 409, true);
            }

            $this->clearSession($session);
        }

        $owner = (string) Str::ulid()->toBase32();
        $lock = Cache::lock($this->workerLockName(), self::FLOW_TTL_SECONDS, $owner);

        if (! $lock->get()) {
            throw new RoxiLoginException('session_busy', 'The Roxi Telegram session is in use. Stop the worker and try again.', 409);
        }

        $session->put(self::SESSION_LOCK_OWNER_KEY, $owner);
        $session->put(self::SESSION_STEP_KEY, RoxiLoginStep::AwaitingPhone->value);
        Cache::put(self::ACTIVE_CACHE_KEY, $owner, self::FLOW_TTL_SECONDS);

        try {
            if ($this->client->isAuthorized()) {
                if ($this->matchesConfiguredUsername($this->client->username())) {
                    return $this->complete($session, $lock);
                }

                $this->client->logout();
            }

            app(EnsureRoxiAccount::class)()->forceFill(['status' => TelegramAccountStatus::Disconnected])->save();
            $this->client->requestCode($data->phone);
            $session->put(self::SESSION_STEP_KEY, RoxiLoginStep::AwaitingCode->value);

            return RoxiLoginStep::AwaitingCode;
        } catch (Throwable $exception) {
            $this->handleFailure($exception, $session, $lock);
        }
    }

    public function completeCode(CompleteRoxiLoginCodeData $data, Session $session): RoxiLoginStep
    {
        $lock = $this->flowLock($session, RoxiLoginStep::AwaitingCode);

        try {
            if ($this->client->completeCode($data->code)) {
                $session->put(self::SESSION_STEP_KEY, RoxiLoginStep::AwaitingPassword->value);

                return RoxiLoginStep::AwaitingPassword;
            }

            return $this->complete($session, $lock);
        } catch (Throwable $exception) {
            $this->handleFailure($exception, $session, $lock);
        }
    }

    public function completePassword(CompleteRoxiLoginPasswordData $data, Session $session): RoxiLoginStep
    {
        $lock = $this->flowLock($session, RoxiLoginStep::AwaitingPassword);

        try {
            $this->client->completePassword($data->password);

            return $this->complete($session, $lock);
        } catch (Throwable $exception) {
            $this->handleFailure($exception, $session, $lock);
        }
    }

    public function cancel(Session $session): void
    {
        $owner = $session->get(self::SESSION_LOCK_OWNER_KEY);

        if (is_string($owner) && $this->ownsFlowLock($owner)) {
            $lock = Cache::lock($this->workerLockName(), self::FLOW_TTL_SECONDS, $owner);

            try {
                $this->client->logout();
            } finally {
                $this->releaseFlow($session, $lock, RoxiLoginStep::AwaitingPhone);
            }

            return;
        }

        $this->clearSession($session, RoxiLoginStep::AwaitingPhone);
    }

    public function step(Session $session): RoxiLoginStep
    {
        $owner = $session->get(self::SESSION_LOCK_OWNER_KEY);

        if (is_string($owner) && ! $this->ownsFlowLock($owner)) {
            $this->forgetActiveMarker($owner);
            $this->clearSession($session, RoxiLoginStep::AwaitingPhone);
        }

        $step = $session->get(self::SESSION_STEP_KEY, RoxiLoginStep::AwaitingPhone->value);

        return is_string($step) ? (RoxiLoginStep::tryFrom($step) ?? RoxiLoginStep::AwaitingPhone) : RoxiLoginStep::AwaitingPhone;
    }

    public function isInProgress(): bool
    {
        $owner = Cache::get(self::ACTIVE_CACHE_KEY);

        return is_string($owner) && $this->ownsFlowLock($owner);
    }

    private function flowLock(Session $session, RoxiLoginStep $expectedStep): Lock
    {
        $owner = $session->get(self::SESSION_LOCK_OWNER_KEY);
        $step = $session->get(self::SESSION_STEP_KEY);

        if (! is_string($owner) || $step !== $expectedStep->value) {
            throw new RoxiLoginException('login_expired', 'This Roxi sign-in expired. Start again.', 409);
        }

        $lock = Cache::lock($this->workerLockName(), self::FLOW_TTL_SECONDS, $owner);

        if (! $lock instanceof CacheLock || ! $lock->isOwnedBy($owner)) {
            $this->forgetActiveMarker($owner);
            $this->clearSession($session, RoxiLoginStep::AwaitingPhone);

            throw new RoxiLoginException('login_expired', 'This Roxi sign-in expired. Start again.', 409);
        }

        return $lock;
    }

    private function complete(Session $session, Lock $lock): RoxiLoginStep
    {
        $expected = ltrim(trim((string) config('telegram.roxi.username')), '@');
        $username = $this->client->username();

        if (! $this->matchesConfiguredUsername($username)) {
            $this->client->logout();

            throw new RoxiLoginException(
                'account_mismatch',
                'The signed-in Telegram account does not match @'.$expected.'.',
            );
        }

        $account = app(EnsureRoxiAccount::class)();
        $account->forceFill(['status' => TelegramAccountStatus::Connected])->save();

        return $this->releaseFlow($session, $lock, RoxiLoginStep::Connected);
    }

    private function releaseFlow(Session $session, Lock $lock, RoxiLoginStep $step): RoxiLoginStep
    {
        $owner = $session->get(self::SESSION_LOCK_OWNER_KEY);
        $lock->release();

        if (is_string($owner)) {
            $this->forgetActiveMarker($owner);
        }

        $session->forget(self::SESSION_LOCK_OWNER_KEY);
        $session->put(self::SESSION_STEP_KEY, $step->value);

        return $step;
    }

    private function handleFailure(Throwable $exception, Session $session, Lock $lock): never
    {
        if ($exception instanceof RoxiLoginException && $exception->keepAttempt) {
            throw $exception;
        }

        if (! ($exception instanceof RoxiLoginException && $exception->reason === 'account_mismatch')) {
            $this->client->logout();
        }

        $this->releaseFlow($session, $lock, RoxiLoginStep::AwaitingPhone);

        if ($exception instanceof RoxiLoginException) {
            throw $exception;
        }

        throw new RoxiLoginException('unavailable', 'Telegram sign-in failed. Start again.', 503);
    }

    private function assertConfigured(): void
    {
        if (! config('telegram.app_id') || ! config('telegram.api_hash')) {
            throw new RoxiLoginException('not_configured', 'TELEGRAM_APP_ID and TELEGRAM_API_HASH must be configured.', 503);
        }

        if (! config('telegram.roxi.username')) {
            throw new RoxiLoginException('not_configured', 'TELEGRAM_ROXI_USERNAME must be configured.', 503);
        }
    }

    private function matchesConfiguredUsername(?string $username): bool
    {
        $expected = mb_strtolower(ltrim(trim((string) config('telegram.roxi.username')), '@'));

        return is_string($username)
            && $expected !== ''
            && hash_equals($expected, mb_strtolower(ltrim($username, '@')));
    }

    private function ownsFlowLock(string $owner): bool
    {
        $lock = Cache::lock($this->workerLockName(), self::FLOW_TTL_SECONDS, $owner);

        return $lock instanceof CacheLock && $lock->isOwnedBy($owner);
    }

    private function workerLockName(): string
    {
        return (string) config('telegram.worker.lock', 'roxi-runtime');
    }

    private function forgetActiveMarker(string $owner): void
    {
        if (Cache::get(self::ACTIVE_CACHE_KEY) === $owner) {
            Cache::forget(self::ACTIVE_CACHE_KEY);
        }
    }

    private function clearSession(Session $session, RoxiLoginStep $step = RoxiLoginStep::AwaitingPhone): void
    {
        $session->forget(self::SESSION_LOCK_OWNER_KEY);
        $session->put(self::SESSION_STEP_KEY, $step->value);
    }
}
