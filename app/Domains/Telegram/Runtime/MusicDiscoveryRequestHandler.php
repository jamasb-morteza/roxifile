<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use App\Domains\Telegram\Models\TelegramAccount;
use danog\MadelineProto\API;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

class MusicDiscoveryRequestHandler
{
    public function __construct(
        private readonly AuthorizeMusicDiscovery $access,
        private readonly RoxiRuntime $roxi,
        private readonly PersonalTelegramRuntimeManager $personal,
        private readonly MusicDialogList $dialogs,
        private readonly MusicMessageReader $music,
    ) {}

    public function handleRequest(Request $request, int $accountId, string $scope = 'dialogs'): Response
    {
        $userId = filter_var($request->getHeader('x-roxi-music-user'), FILTER_VALIDATE_INT);
        $expires = filter_var($request->getHeader('x-roxi-music-expires'), FILTER_VALIDATE_INT);
        if (! is_int($userId) || ! is_int($expires) || ! MusicDiscoveryCapability::matches($accountId, $userId, $expires, $request->getHeader('x-roxi-music-capability'), $scope)) {
            return new Response(401);
        }

        try {
            $user = User::query()->findOrFail($userId);
            $account = $this->access->account($user, $accountId);
            if ($scope !== 'dialogs') {
                $this->access->chat($user, $accountId, (int) explode(':', $scope)[1]);

                if (! str_starts_with($scope, 'stream:')) {
                    return $this->musicRequest($request, $account, $scope);
                }
                $release = app(WorkerTransferScheduler::class)->acquire(WorkerTransferScheduler::MUSIC, $userId);
                if (is_int($release)) {
                    return WorkerTransferScheduler::rejected($release);
                }
                try {
                    $response = $this->musicRequest($request, $account, $scope);
                    $response->onDispose($release);

                    return $response;
                } catch (Throwable $error) {
                    $release();
                    throw $error;
                }
            }
            $chats = $account->is_system
                ? $this->dialogs->read($this->roxi->getDialogIds(), $this->roxi->getInfo(...))
                : $this->personal->musicDialogs($account);

            return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode(['chats' => $chats], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (ModelNotFoundException) {
            return new Response(404);
        } catch (Throwable $error) {
            report($error);

            return new Response(503);
        }
    }

    private function musicRequest(Request $request, TelegramAccount $account, string $scope): Response
    {
        $parts = explode(':', $scope);
        $chat = (int) $parts[1];
        $operation = function (callable $dialogs, callable $rpc, callable $peerId, callable $download) use ($request, $parts, $chat): Response {
            if (! in_array($chat, $dialogs(), true)) {
                return new Response(404);
            }
            if ($parts[0] === 'stream') {
                return $this->music->stream($chat, (int) $parts[2], $request, $rpc, $peerId, $download);
            }
            $page = $this->music->search($chat, (int) $parts[2], (int) $parts[3], $rpc, $peerId);

            return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($page, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        };
        if ($account->is_system) {
            return $operation($this->roxi->getDialogIds(...), $this->roxi->methodCallAsyncRead(...), $this->roxi->client()->getId(...), $this->roxi->downloadToResponse(...));
        }

        return $this->personal->musicOperation($account, function (API $api, PersonalSessionActivity $activity) use ($operation, $account): Response {
            return $operation(
                $api->getDialogIds(...),
                static function (string $method, array $args) use ($api): array {
                    [$namespace, $name] = explode('.', $method);

                    return $api->{$namespace}->{$name}(...$args);
                },
                $api->getId(...),
                static fn ($media, $request, $size, $mime, $name) => ($activity->isFenced() || config('resumable-upload.music_aware_adaptive_enabled') || app(AdaptiveWorkerCapacity::class)->adaptive())
                    ? TrackedPersonalMusicStream::response($api, $media, $request, $size, $mime, $name, $activity, app(TransferRouteHealth::class)->personalMusicScope($account))
                    : $api->downloadToResponse($media, $request, null, $size, $mime, $name),
            );
        });
    }
}
