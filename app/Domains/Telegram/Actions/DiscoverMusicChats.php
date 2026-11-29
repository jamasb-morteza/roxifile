<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Runtime\MusicDiscoveryCapability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class DiscoverMusicChats
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access) {}

    public function handle(User $user, int $accountId): array
    {
        $this->access->account($user, $accountId);
        $expires = time() + 60;
        try {
            $response = Http::connectTimeout(3)->timeout(55)->withoutRedirecting()->acceptJson()->withHeaders([
                'X-Roxi-Music-User' => (string) $user->id,
                'X-Roxi-Music-Expires' => (string) $expires,
                'X-Roxi-Music-Capability' => MusicDiscoveryCapability::create($accountId, $user->id, $expires),
            ])->get(rtrim((string) config('telegram.worker.upload_bridge_url'), '/')."/music/accounts/{$accountId}/dialogs");
        } catch (ConnectionException) {
            abort(503, 'Telegram worker is unavailable.');
        }

        abort_if($response->status() === 404, 404);
        abort_unless($response->successful() && is_array($response->json('chats')), 503, 'Could not retrieve Telegram chats.');

        return $response->json('chats');
    }
}
