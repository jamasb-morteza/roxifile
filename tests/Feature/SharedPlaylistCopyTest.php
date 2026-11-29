<?php

namespace Tests\Feature;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Data\SharedChatCopySource;
use App\Domains\Telegram\Actions\DownloadSharedChatTrack;
use App\Domains\Telegram\Drivers\FakeTelegramStorageDriver;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use App\Domains\Telegram\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SharedPlaylistCopyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $contributor;

    private User $listener;

    private TelegramConnection $source;

    private TelegramConnection $destination;

    private FakeTelegramStorageDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->contributor = User::factory()->create();
        $this->listener = User::factory()->create();
        $this->source = TelegramConnection::factory()->connected()->create(['user_id' => $this->contributor->id, 'encryption_mode' => 'none']);
        $this->destination = TelegramConnection::factory()->connected()->create(['user_id' => $this->listener->id, 'encryption_mode' => 'none']);
        $this->driver = new FakeTelegramStorageDriver;
        $this->driver->contents[71] = 'content';
        $this->mock(StorageManager::class, fn ($mock) => $mock->shouldReceive('for')->andReturn($this->driver));
        Queue::fake([TelegramOperationJob::class]);
    }

    private function shared(): string
    {
        $source = $this->actingAs($this->owner)->postJson('/media/playlists', ['name' => 'Source'])->assertCreated()->json('id');
        $url = $this->postJson('/shared-playlists', ['source_playlist_id' => $source, 'name' => 'Mix', 'visibility' => 'private', 'may_share' => true])->assertCreated()->json('playlist.url');
        foreach ([[$this->contributor, 'collaborator'], [$this->listener, 'listener']] as [$user,$role]) {
            $this->postJson($url.'/members', ['email' => $user->email, 'role' => $role])->assertNoContent();
        }

        return $url;
    }

    private function payload(array $attributes = []): array
    {
        return ['connection_id' => $this->destination->id, 'request_id' => (string) Str::uuid(), ...$attributes];
    }

    private function runCopy(int $id): FileOperation
    {
        (new TelegramOperationJob($id))->handle(app(TelegramOperationProcessor::class));

        return FileOperation::query()->findOrFail($id);
    }

    public function test_only_contributor_can_allow_copies_and_worker_rechecks_consent(): void
    {
        $url = $this->shared();
        $file = File::factory()->uploaded()->create(['user_id' => $this->contributor->id, 'telegram_connection_id' => $this->source->id, 'telegram_account_id' => $this->source->telegram_account_id, 'telegram_message_id' => 71, 'file_type' => 'audio', 'mime_type' => 'audio/mpeg', 'size' => 7, 'checksum' => hash('sha256', 'content'), 'name' => 'Song.mp3']);
        $source = $this->actingAs($this->contributor)->postJson('/media/playlists', ['name' => 'Songs', 'file_ids' => [$file->id]])->assertCreated()->json('id');
        $this->postJson($url.'/entries', ['source_playlist_id' => $source, 'file_ids' => [$file->id], 'chat_track_ids' => [], 'may_share' => true])->assertNoContent();
        $entry = DB::table('shared_playlist_entries')->value('id');
        $path = $url.'/entries/'.$entry;
        $this->actingAs($this->owner)->putJson($path.'/copy-permission', ['allow_copy' => true])->assertForbidden();
        $this->actingAs($this->listener)->postJson($path.'/save', $this->payload())->assertForbidden();
        $this->actingAs($this->contributor)->putJson($path.'/copy-permission', ['allow_copy' => true])->assertNoContent();
        $payload = $this->payload();
        $copy = $this->actingAs($this->listener)->postJson($path.'/save', $payload)->assertAccepted()->json();
        $this->postJson($path.'/save', $payload)->assertAccepted()->assertExactJson($copy);
        $this->assertSame('completed', $this->runCopy($copy['operation_id'])->status->value);
        $saved = File::query()->findOrFail($copy['file_id']);
        $this->assertSame($this->listener->id, $saved->user_id);
        $this->assertSame('content', $this->driver->contents[$saved->telegram_message_id]);
        $second = $this->postJson($path.'/save', $this->payload(['name' => 'Second.mp3']))->assertAccepted()->json();
        $this->actingAs($this->contributor)->putJson($path.'/copy-permission', ['allow_copy' => false])->assertNoContent();
        $calls = count($this->driver->calls);
        $this->assertSame('failed', $this->runCopy($second['operation_id'])->status->value);
        $this->assertCount($calls, $this->driver->calls);
        $this->assertSame('uploaded', $saved->fresh()->status->value);
    }

    public function test_chat_track_copy_resolves_original_account_and_creates_recipient_file(): void
    {
        $url = $this->shared();
        $account = TelegramAccount::factory()->forUser($this->contributor)->create(['status' => 'connected']);
        TelegramConnection::factory()->connected()->create(['user_id' => $this->contributor->id, 'telegram_account_id' => $account->id, 'method' => 'personal', 'encryption_mode' => 'none']);
        $chat = -1000000000123;
        Http::fake([
            '*/dialogs' => Http::response(['chats' => [['id' => (string) $chat, 'name' => 'Music', 'type' => 'channel']]]),
            '*/search/0/0' => Http::response(['tracks' => [['telegram_message_id' => 10, 'name' => 'Chat.mp3', 'mime_type' => 'audio/mpeg', 'size' => 7, 'details' => []]], 'latest' => 10, 'next_offset' => 10, 'complete' => true]),
        ]);
        $source = $this->actingAs($this->contributor)->postJson('/media/chat-playlists', ['account_id' => $account->id, 'chat_id' => $chat])->assertCreated()->json('id');
        $this->postJson('/media/chat-playlists/'.$source.'/sync')->assertOk();
        $track = DB::table('media_tracks')->value('id');
        $this->postJson($url.'/entries', ['source_playlist_id' => $source, 'file_ids' => [], 'chat_track_ids' => [$track], 'may_share' => true])->assertNoContent();
        $entry = DB::table('shared_playlist_entries')->value('id');
        $path = $url.'/entries/'.$entry;
        $this->putJson($path.'/copy-permission', ['allow_copy' => true])->assertNoContent();
        $this->mock(DownloadSharedChatTrack::class, function ($mock) use ($account, $chat): void {
            $mock->shouldReceive('handle')->once()->andReturnUsing(function (SharedChatCopySource $source, string $path) use ($account, $chat): void {
                $this->assertSame($this->contributor->id, $source->owner->id);
                $this->assertSame($account->id, $source->accountId);
                $this->assertSame($chat, $source->chatId);
                $this->assertSame(10, $source->messageId);
                file_put_contents($path, 'content');
            });
        });
        $copy = $this->actingAs($this->listener)->postJson($path.'/save', $this->payload())->assertAccepted()->json();
        $this->assertSame('completed', $this->runCopy($copy['operation_id'])->status->value);
        $file = File::query()->findOrFail($copy['file_id']);
        $this->assertSame($this->listener->id, $file->user_id);
        $this->assertSame($this->destination->id, $file->telegram_connection_id);
        $this->assertSame('content',$this->driver->contents[$file->telegram_message_id]);
    }
}
