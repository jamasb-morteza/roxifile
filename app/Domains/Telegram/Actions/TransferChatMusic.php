<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Runtime\MusicDiscoveryCapability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class TransferChatMusic
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access) {}

    private function request(User $user, int $account, string $path, string $scope, bool $stream = false, bool $head = false, ?string $range = null): ClientResponse
    {
        $this->access->account($user, $account);
        $expires = time() + 60;
        $http = Http::connectTimeout(3)->timeout($stream ? 3600 : 55)->withoutRedirecting()->withOptions(['stream' => $stream])->withHeaders([
            'X-Roxi-Music-User' => (string) $user->id,
            'X-Roxi-Music-Expires' => (string) $expires,
            'X-Roxi-Music-Capability' => MusicDiscoveryCapability::create($account, $user->id, $expires, $scope),
        ]);
        if ($range !== null) {
            $http->withHeader('Range', $range);
        }
        try {
            $response = $http->send($head ? 'HEAD' : 'GET', rtrim((string) config('telegram.worker.upload_bridge_url'), '/')."/music/accounts/{$account}/".$path);
        } catch (ConnectionException) {
            abort(503, 'Telegram worker is unavailable.');
        }
        if (! $response->successful() && ! ($stream && $response->status() === 416)) {
            $response->toPsrResponse()->getBody()->close();
            abort_if($response->status() === 404, 404);
            $retry = in_array($response->status(), [429, 503], true) && $response->header('Retry-After') !== '';
            abort(503, 'Telegram music is unavailable.', $retry ? ['Retry-After' => '5'] : []);
        }

        return $response;
    }

    public function search(User $user, int $account, int $chat, int $offset, int $minimum): array
    {
        $response = $this->request($user, $account, "chats/{$chat}/search/{$offset}/{$minimum}", "search:{$chat}:{$offset}:{$minimum}");

        return $response->json();
    }

    public function stream(User $user, int $account, int $chat, int $message, bool $head, ?string $range): Response
    {
        $response = $this->request($user, $account, "chats/{$chat}/tracks/{$message}", "stream:{$chat}:{$message}", true, $head, $range);
        $body = $response->toPsrResponse()->getBody();
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'", 'X-Accel-Buffering' => 'no'];
        foreach (['Accept-Ranges', 'Content-Length', 'Content-Range', 'Content-Type'] as $header) {
            if ($response->header($header) !== '') {
                $headers[$header] = $response->header($header);
            }
        }

        if ($head) {
            $body->close();

            return response('', $response->status(), $headers);
        }

        return response()->stream(static function () use ($body): void {
            $previousIgnoreUserAbort = ignore_user_abort(true);
            try {
                while (! $body->eof() && ! connection_aborted()) {
                    $chunk = $body->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    echo $chunk;
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }
            } finally {
                $body->close();
                ignore_user_abort((bool) $previousIgnoreUserAbort);
            }
        }, $response->status(), $headers);
    }
}
