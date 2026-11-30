<?php

namespace Tests\Feature\Telegram;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RoxiStorageRoundtripTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([123456, 'private'])]
    #[TestWith([-1000000123456, 'channel'])]
    public function test_uploaded_bytes_can_be_downloaded_through_the_live_runtime_adapter(int $chatId, string $chatType): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'method' => 'invite', 'chat_id' => $chatId, 'chat_type' => $chatType]);
        $bytes = 'roundtrip payload';
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('uploadFromCallable')->once()->andReturnUsing(
            function (callable $read, int $size, string $mime, string $name, callable $cb, bool $seekable) use ($bytes): array {
                $this->assertSame($bytes, $read(0, $size));
                $cb(50.0);

                return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name, 'md5_checksum' => md5($bytes)];
            },
        );
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::on(
            fn (array $args): bool => $args['peer'] === $connection->chat_id && $args['media']['attributes'][0]['file_name'] === 'payload.txt',
        ))->once()->andReturn(['_' => 'updates', 'updates' => [
            ['_' => 'updateMessageID', 'id' => 901],
            ['_' => $chatType === 'channel' ? 'updateNewChannelMessage' : 'updateNewMessage', 'message' => ['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]],
        ]]);
        $runtime->shouldReceive('methodCallAsyncRead')->with($chatType === 'channel' ? 'channels.getMessages' : 'messages.getMessages', $chatType === 'channel' ? ['channel' => $chatId, 'id' => [901]] : ['id' => [901]])
            ->once()->andReturn(['messages' => [['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]]]);
        $runtime->shouldReceive('downloadToFile')->once()->andReturnUsing(
            static function (array $media, string $path) use ($bytes): void {
                file_put_contents($path, $bytes);
            },
        );

        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('payload.txt', $bytes),
            'connection_id' => $connection->id,
        ])->assertAccepted();

        $file = File::findOrFail($response->json('file_id'));
        $this->assertSame($connection->id, $file->telegram_connection_id);
        $this->assertSame($connection->telegram_account_id, $file->telegram_account_id);
        $this->assertSame(901, $file->telegram_message_id);
        $this->assertSame($chatId, $file->telegram_chat_id);
        $this->assertSame(hash('sha256', $bytes), $file->checksum);
        $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted();
        $download = $this->get('/files/'.$file->id.'/download')->assertOk();
        $this->assertSame($bytes, $download->streamedContent());
    }

    #[TestWith(['valid'])]
    #[TestWith(['truncated'])]
    #[TestWith(['changed_header'])]
    #[TestWith(['changed_body'])]
    public function test_protected_ciphertext_roundtrip_validates_worker_download_before_completion(string $variant): void
    {
        $user = User::factory()->create();
        $connection = TelegramConnection::factory()->connected()->create([
            'user_id' => $user->id, 'method' => 'invite', 'chat_id' => 123456, 'chat_type' => 'private',
            'encryption_mode' => 'contents_and_metadata',
        ]);
        // Test-only client fixture: real AES-GCM ROXIF001 with two chunks.
        $plaintext = str_repeat('synthetic-qa-payload-', 53000);
        $master = random_bytes(32);
        $salt = random_bytes(32);
        $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
        $key = hash_hkdf('sha256', $master, 32, "roxifile:vault:1:{$user->id}:{$connection->id}:contents:1", $salt);
        $bytes = $header;
        foreach (str_split($plaintext, 1048576) as $index => $chunk) {
            $ciphertext = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), $tag, $header.pack('N', $index));
            $this->assertIsString($ciphertext);
            $bytes .= $ciphertext.$tag;
        }
        $name = (string) Str::uuid();
        $meta = ['version' => 1, 'salt' => base64_encode(random_bytes(32)), 'iv' => base64_encode(random_bytes(12)), 'ciphertext' => base64_encode(random_bytes(32))];
        $runtime = $this->partialMock(RoxiRuntime::class);
        $runtime->shouldReceive('uploadFromCallable')->once()->andReturnUsing(function (callable $read, int $size, string $mime, string $filename, callable $cb) use ($bytes, $name): array {
            $this->assertSame('application/octet-stream', $mime);
            $this->assertSame($name, $filename);
            $this->assertSame(strlen($bytes), $size);
            $received = '';
            while (strlen($received) < $size) {
                $received .= $read(strlen($received), min(65536, $size - strlen($received)));
            }
            $this->assertSame($bytes, $received);
            $cb(100.0);

            return ['_' => 'inputFile', 'id' => 10, 'parts' => 1, 'name' => $name, 'md5_checksum' => md5($bytes)];
        });
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.sendMedia', Mockery::on(function (array $args) use ($name): bool {
            $this->assertSame($name, $args['media']['attributes'][0]['file_name']);
            $this->assertSame('application/octet-stream', $args['media']['mime_type']);
            $this->assertStringNotContainsString('synthetic-qa-payload', $args['message']);

            return $args['peer'] === 123456;
        }))->once()->andReturn(['_' => 'updateShortSentMessage', 'id' => 901]);
        $runtime->shouldReceive('methodCallAsyncRead')->with('messages.getMessages', ['id' => [901]])
            ->once()->andReturn(['messages' => [['_' => 'message', 'id' => 901, 'media' => ['_' => 'messageMediaDocument']]]]);
        $runtime->shouldReceive('downloadToFile')->once()->andReturnUsing(static function (array $media, string $path) use ($bytes, $variant): void {
            $returned = match ($variant) {
                'truncated' => substr($bytes, 0, -1),
                'changed_header' => substr_replace($bytes, chr(ord($bytes[8]) ^ 1), 8, 1),
                'changed_body' => substr_replace($bytes, chr(ord($bytes[64]) ^ 1), 64, 1),
                default => $bytes,
            };
            file_put_contents($path, $returned);
        });

        $response = $this->actingAs($user)->post('/files/upload', [
            'file' => UploadedFile::fake()->createWithContent($name, $bytes),
            'connection_id' => $connection->id, 'encrypted' => '1', 'protected_metadata' => $meta,
        ])->assertAccepted()->assertJsonPath('status', 'completed');
        $file = File::findOrFail($response->json('file_id'));
        $this->assertSame(hash('sha256', $bytes), $file->checksum);
        $this->assertSame(base64_encode($header), $file->encryption_header);
        $this->assertSame($meta, $file->metadata['protected_metadata']);
        $this->postJson('/files/'.$file->id.'/prepare-download')->assertAccepted();
        $download = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')->latest('id')->firstOrFail();
        if ($variant !== 'valid') {
            $this->assertSame('failed', $download->status->value);
            $this->assertStringContainsString('Encrypted download integrity verification failed.', $download->error);
            $this->assertArrayNotHasKey('downloaded_path', $download->metadata);
            $this->assertSame([], Storage::disk('local')->allFiles('telegram-download'));
            $this->get('/files/'.$file->id.'/download')->assertConflict();

            return;
        }

        $this->assertSame('completed', $download->status->value);
        $received = $this->get('/files/'.$file->id.'/download')->assertOk()->streamedContent();
        $this->assertSame($bytes, $received);
        $offset = 64;
        $opened = '';
        foreach (str_split($plaintext, 1048576) as $index => $chunk) {
            $length = strlen($chunk);
            $opened .= openssl_decrypt(substr($received, $offset, $length), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), substr($received, $offset + $length, 16), $header.pack('N', $index));
            $offset += $length + 16;
        }
        $this->assertSame($plaintext, $opened);
    }
}
