<?php

namespace Tests\Feature;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MusicDialogList;
use App\Domains\Telegram\Runtime\MusicDiscoveryCapability;
use App\Domains\Telegram\Runtime\MusicDiscoveryRequestHandler;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Revolt\EventLoop;
use Tests\TestCase;

class ChatMusicDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function personal(User $user, array $connection = []): TelegramAccount
    {
        $account = TelegramAccount::factory()->forUser($user)->create(['status' => TelegramAccountStatus::Connected]);
        TelegramConnection::factory()->connected()->create([
            'user_id' => $user->id,
            'telegram_account_id' => $account->id,
            'method' => TelegramMethod::Personal,
            ...$connection,
        ]);

        return $account;
    }

    public function test_only_eligible_owned_personal_accounts_are_visible(): void
    {
        $user = User::factory()->create();
        $own = $this->personal($user);
        $other = $this->personal(User::factory()->create());
        $shared = TelegramAccount::factory()->system()->create();
        $disabled = $this->personal($user, ['status' => 'disabled']);
        $protected = $this->personal($user, ['encryption_mode' => 'contents']);
        $bot = TelegramAccount::factory()->bot()->forUser($user)->create();
        $orphan = TelegramAccount::factory()->forUser($user)->create(['status' => 'connected']);
        $this->actingAs($user)->getJson('/media/chat-discovery/connections')
            ->assertOk()->assertExactJson(['connections' => [['id' => $own->id, 'name' => $own->name, 'shared' => false]]]);
        foreach ([$other, $shared, $disabled, $protected, $bot, $orphan] as $account) {
            $this->getJson("/media/chat-discovery/connections/{$account->id}/chats")->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_admin_can_discover_shared_but_not_other_users_personal_accounts(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $shared = TelegramAccount::factory()->system()->create();
        $other = $this->personal(User::factory()->create());
        $this->actingAs($admin)->getJson('/media/chat-discovery/connections')
            ->assertExactJson(['connections' => [['id' => $shared->id, 'name' => $shared->name, 'shared' => true]]]);
        Http::fake(['*/music/accounts/*/dialogs' => Http::response(['chats' => [['id' => '-100123', 'name' => 'Music', 'type' => 'channel']]])]);
        $this->getJson("/media/chat-discovery/connections/{$shared->id}/chats")->assertOk()->assertJsonPath('chats.0.id', '-100123');
        $this->getJson("/media/chat-discovery/connections/{$other->id}/chats")->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_personal_discovery_signs_worker_request_and_handles_offline_worker(): void
    {
        $user = User::factory()->create();
        $own = $this->personal($user);
        Http::fake(['*/music/accounts/*/dialogs' => Http::sequence()->push(['chats' => []])->pushStatus(503)]);
        $this->actingAs($user)->getJson("/media/chat-discovery/connections/{$own->id}/chats")->assertOk()->assertExactJson(['chats' => []]);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Roxi-Music-User', (string) $user->id)
            && MusicDiscoveryCapability::matches($own->id, $user->id, (int) $request->header('X-Roxi-Music-Expires')[0], $request->header('X-Roxi-Music-Capability')[0]));
        $this->getJson("/media/chat-discovery/connections/{$own->id}/chats")->assertStatus(503);
    }

    public function test_guests_cannot_discover_chats(): void
    {
        $this->getJson('/media/chat-discovery/connections')->assertUnauthorized();
        $this->getJson('/media/chat-discovery/connections/1/chats')->assertUnauthorized();
    }

    public function test_worker_capability_is_scoped_and_expires(): void
    {
        $expires = time() + 60;
        $token = MusicDiscoveryCapability::create(1, 2, $expires);
        $this->assertTrue(MusicDiscoveryCapability::matches(1, 2, $expires, $token));
        $this->assertFalse(MusicDiscoveryCapability::matches(2, 2, $expires, $token));
        $this->assertFalse(MusicDiscoveryCapability::matches(1, 3, $expires, $token));
        $this->assertFalse(MusicDiscoveryCapability::matches(1, 2, time() - 1, MusicDiscoveryCapability::create(1, 2, time() - 1)));
        $this->assertFalse(MusicDiscoveryCapability::matches(1, 2, $expires, null));
    }

    public function test_dialogs_are_normalized_without_sensitive_peer_data(): void
    {
        $peers = [
            1 => ['type' => 'user', 'User' => ['self' => true, 'phone' => 'secret']],
            2 => ['type' => 'user', 'User' => ['first_name' => 'Jane', 'last_name' => 'Doe']],
            -3 => ['type' => 'chat', 'Chat' => ['title' => 'Group']],
            -1000000000004 => ['type' => 'channel', 'Chat' => ['title' => 'Channel', 'access_hash' => 'secret']],
            -1000000000005 => ['type' => 'supergroup', 'Chat' => ['title' => 'Supergroup']],
            -6 => ['type' => 'chat', 'Chat' => ['title' => 'Left', 'left' => true]],
            7 => ['type' => 'bot', 'User' => ['first_name' => 'Bot']],
        ];
        $chats = (new MusicDialogList)->read(array_keys($peers), fn ($id) => $peers[$id]);
        $this->assertSame([
            ['id' => '1', 'name' => 'Saved Messages', 'type' => 'private'],
            ['id' => '2', 'name' => 'Jane Doe', 'type' => 'private'],
            ['id' => '-3', 'name' => 'Group', 'type' => 'group'],
            ['id' => '-1000000000004', 'name' => 'Channel', 'type' => 'channel'],
            ['id' => '-1000000000005', 'name' => 'Supergroup', 'type' => 'supergroup'],
        ], $chats);
    }

    public function test_worker_playback_uses_shared_admission_and_disposal_restores_headroom(): void
    {
        $user = User::factory()->create();
        $account = $this->personal($user);
        $admission = app(WorkerTransferScheduler::class);
        $downloadReleases = [];
        foreach ([100, 100, 101, 101] as $owner) {
            $release = $admission->acquire($admission::DOWNLOAD, $owner);
            $this->assertInstanceOf(\Closure::class, $release);
            $downloadReleases[] = $release;
        }
        $this->mock(PersonalTelegramRuntimeManager::class)
            ->shouldReceive('musicOperation')->twice()->withArgs(fn (TelegramAccount $selected, callable $operation) => $selected->id === $account->id)
            ->andReturnUsing(fn () => new Response(206, [], 'music'));
        $handler = app(MusicDiscoveryRequestHandler::class);
        $scope = 'stream:123:456';
        $expires = time() + 55;
        $request = new Request(\Mockery::mock(Client::class), 'GET',
            new Uri("http://127.0.0.1/music/accounts/{$account->id}/chats/123/tracks/456"), [
                'X-Roxi-Music-User' => (string) $user->id,
                'X-Roxi-Music-Expires' => (string) $expires,
                'X-Roxi-Music-Capability' => MusicDiscoveryCapability::create($account->id, $user->id, $expires, $scope),
            ]);
        $stream = $handler->handleRequest($request, $account->id, $scope);
        $this->assertSame(206, $stream->getStatus());
        $busy = $handler->handleRequest($request, $account->id, $scope);
        $this->assertSame(503, $busy->getStatus());
        $this->assertSame('5', $busy->getHeader('retry-after'));
        $upload = $admission->acquire($admission::UPLOAD, $user->id);
        $this->assertInstanceOf(\Closure::class, $upload);
        $this->assertSame('music', $stream->getBody()->read());
        unset($stream);
        EventLoop::run();
        $replacement = $handler->handleRequest($request, $account->id, $scope);
        $this->assertSame(206, $replacement->getStatus());
        unset($replacement);
        EventLoop::run();
        foreach ([...$downloadReleases, $upload] as $release) {
            $release();
        }
    }
}
