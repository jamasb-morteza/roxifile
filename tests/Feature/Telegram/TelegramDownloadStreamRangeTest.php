<?php

namespace Tests\Feature\Telegram;

use Amp\ByteStream\StreamException;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Drivers\RoxiTelegramStorageDriver;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamToken;
use App\Domains\Telegram\Runtime\TransferMeasurement;
use App\Domains\Telegram\StorageManager;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramDownloadStreamRangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_rejects_an_expired_download_capability(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 10]);
        $expiresAt = time() - 1;
        $request = new Request(Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$file->id}/content"), [
            'X-Roxi-Download-User' => (string) $file->user_id,
            'X-Roxi-Download-Expires' => (string) $expiresAt,
            'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expiresAt),
        ]);
        $storageManager = Mockery::mock(StorageManager::class);
        $storageManager->shouldNotReceive('for');

        $response = (new TelegramDownloadStreamRequestHandler($storageManager))->handleRequest($request);

        $this->assertSame(401, $response->getStatus());
    }

    public function test_worker_capabilities_are_bound_to_owner_and_file_and_recheck_current_access(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 10]);
        $other = File::factory()->uploaded()->create(['user_id' => $file->user_id, 'size' => 10]);
        $foreign = User::factory()->create();
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('for');
        $handler = new TelegramDownloadStreamRequestHandler($storage);
        $expires = time() + TelegramDownloadStreamToken::TTL_SECONDS;
        $token = TelegramDownloadStreamToken::create($file->id, $file->user_id, $expires);
        $request = static fn (int $id, int $user, string $capability): Request => new Request(
            Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$id}/content"), [
                'X-Roxi-Download-User' => (string) $user,
                'X-Roxi-Download-Expires' => (string) $expires,
                'X-Roxi-Download-Capability' => $capability,
            ]);
        $this->assertSame(401, $handler->handleRequest($request($other->id, $file->user_id, $token))->getStatus());
        $this->assertSame(401, $handler->handleRequest($request($file->id, $foreign->id, $token))->getStatus());
        $this->assertSame(401, $handler->handleRequest($request($file->id, $file->user_id, str_repeat('0', 64)))->getStatus());
        $this->assertSame(404, $handler->handleRequest($request($file->id, $foreign->id, TelegramDownloadStreamToken::create($file->id, $foreign->id, $expires)))->getStatus());
        $file->user->forceFill(['deletion_requested_at' => now()])->save();
        $this->assertSame(404, $handler->handleRequest($request($file->id, $file->user_id, $token))->getStatus());
        $file->user->forceFill(['deletion_requested_at' => null])->save();
        $file->delete();
        $this->assertSame(404, $handler->handleRequest($request($file->id, $file->user_id, $token))->getStatus());
    }

    public function test_worker_rejects_a_file_above_the_mtproto_limit(): void
    {
        $file = File::factory()->uploaded()->create([
            'size' => TelegramDownloadStreamToken::MAX_FILE_BYTES + 1,
        ]);
        $expiresAt = time() + TelegramDownloadStreamToken::TTL_SECONDS;
        $request = new Request(Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$file->id}/content"), [
            'X-Roxi-Download-User' => (string) $file->user_id,
            'X-Roxi-Download-Expires' => (string) $expiresAt,
            'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expiresAt),
        ]);
        $storageManager = Mockery::mock(StorageManager::class);
        $storageManager->shouldNotReceive('for');

        $response = (new TelegramDownloadStreamRequestHandler($storageManager))->handleRequest($request);

        $this->assertSame(413, $response->getStatus());
    }

    public function test_worker_returns_content_range_for_an_unsatisfiable_range(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 10]);
        $expiresAt = time() + TelegramDownloadStreamToken::TTL_SECONDS;
        $request = new Request(Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$file->id}/content"), [
            'X-Roxi-Download-User' => (string) $file->user_id,
            'X-Roxi-Download-Expires' => (string) $expiresAt,
            'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expiresAt),
            'Range' => 'bytes=10-12',
        ]);
        $driver = Mockery::mock(RoxiTelegramStorageDriver::class);
        $driver->shouldNotReceive('streamDownloadResponse');
        $storageManager = Mockery::mock(StorageManager::class);
        $storageManager->expects('for')->andReturn($driver);

        $response = (new TelegramDownloadStreamRequestHandler($storageManager))->handleRequest($request);

        $this->assertSame(416, $response->getStatus());
        $this->assertSame('bytes */10', $response->getHeader('content-range'));
    }

    public function test_worker_normalizes_a_suffix_range_before_requesting_telegram_bytes(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 10]);
        $expiresAt = time() + TelegramDownloadStreamToken::TTL_SECONDS;
        FileOperation::factory()->create([
            'file_id' => $file->id, 'user_id' => $file->user_id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['integrity_manifest' => [
                'version' => 1, 'block_bytes' => PreparedDownloadIntegrity::BLOCK_BYTES,
                'source' => app(PreparedDownloadIntegrity::class)->source($file),
                'sha256' => hash('sha256', '0123456789'), 'blocks' => [hash('sha256', '0123456789')], 'origin' => 'observed',
            ]],
        ]);
        $forwardedRange = null;
        $request = new Request(Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$file->id}/content"), [
            'X-Roxi-Download-User' => (string) $file->user_id,
            'X-Roxi-Download-Expires' => (string) $expiresAt,
            'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expiresAt),
            'Range' => 'bytes=-2',
        ]);
        $driver = Mockery::mock(RoxiTelegramStorageDriver::class);
        $driver->expects('streamDownloadResponse')->andReturnUsing(
            function (File $requestedFile, Request $workerRequest) use (&$forwardedRange, $file): Response {
                $this->assertTrue($requestedFile->is($file));
                $forwardedRange = $workerRequest->getHeader('range');

                return new Response(200, ['Content-Length' => '10'], '0123456789');
            });
        $storageManager = Mockery::mock(StorageManager::class);
        $storageManager->expects('for')->andReturn($driver);

        $response = (new TelegramDownloadStreamRequestHandler($storageManager))->handleRequest($request);

        $this->assertSame(206, $response->getStatus());
        $this->assertNull($forwardedRange);
        $this->assertSame('bytes 8-9/10', $response->getHeader('content-range'));
        $this->assertSame('2', $response->getHeader('content-length'));
        $this->assertSame('89', $response->getBody()->read());
        $this->assertNull($response->getBody()->read());
    }

    public function test_worker_requires_manifest_before_serving_a_direct_stream(): void
    {
        $file = File::factory()->uploaded()->create(['size' => 10]);
        $driver = Mockery::mock(RoxiTelegramStorageDriver::class);
        $driver->shouldNotReceive('streamDownloadResponse');
        $storage = Mockery::mock(StorageManager::class);
        $storage->expects('for')->andReturn($driver);

        $response = (new TelegramDownloadStreamRequestHandler($storage))->handleRequest($this->request($file));

        $this->assertSame(501, $response->getStatus());
    }

    public function test_verified_stream_reads_only_aligned_blocks_and_reconstructs_requested_range(): void
    {
        $block = PreparedDownloadIntegrity::BLOCK_BYTES;
        $bytes = str_repeat('a', $block).str_repeat('b', $block).'tail';
        $file = File::factory()->uploaded()->create(['size' => strlen($bytes), 'checksum' => hash('sha256', $bytes)]);
        $this->manifest($file, $bytes);
        $driver = Mockery::mock(RoxiTelegramStorageDriver::class);
        $driver->expects('streamDownloadResponse')->andReturnUsing(function (File $source, Request $request) use ($block, $bytes): Response {
            $this->assertSame('bytes='.$block.'-'.(strlen($bytes) - 1), $request->getHeader('range'));

            return new Response(206, [
                'Content-Length' => (string) (strlen($bytes) - $block),
                'Content-Range' => 'bytes '.$block.'-'.(strlen($bytes) - 1).'/'.strlen($bytes),
            ], substr($bytes, $block));
        });
        $storage = Mockery::mock(StorageManager::class);
        $storage->expects('for')->andReturn($driver);

        $response = (new TelegramDownloadStreamRequestHandler($storage))->handleRequest(
            $this->request($file, 'bytes='.(2 * $block - 2).'-'.(2 * $block + 1)),
        );

        $this->assertSame(206, $response->getStatus());
        $this->assertSame('4', $response->getHeader('content-length'));
        $this->assertSame('bytes '.(2 * $block - 2).'-'.(2 * $block + 1).'/'.strlen($bytes), $response->getHeader('content-range'));
        $this->assertSame('bb', $response->getBody()->read());
        $this->assertSame('ta', $response->getBody()->read());
        $this->assertNull($response->getBody()->read());
        $this->assertSame($block + 4, app(TransferMeasurement::class)->snapshot()['bytes']['download']);
    }

    #[DataProvider('badStreamBodies')]
    public function test_verified_stream_never_emits_an_invalid_block(string $body): void
    {
        $file = File::factory()->uploaded()->create(['size' => 7, 'checksum' => hash('sha256', 'content')]);
        $this->manifest($file, 'content');
        $driver = Mockery::mock(RoxiTelegramStorageDriver::class);
        $driver->expects('streamDownloadResponse')->andReturn(new Response(200, ['Content-Length' => '7'], $body));
        $storage = Mockery::mock(StorageManager::class);
        $storage->expects('for')->andReturn($driver);

        $response = (new TelegramDownloadStreamRequestHandler($storage))->handleRequest($this->request($file));

        $this->assertSame(200, $response->getStatus());
        $this->expectException(StreamException::class);
        $response->getBody()->read();
    }

    public static function badStreamBodies(): array
    {
        return ['same-size corruption' => ['corrupt'], 'truncated' => ['conten'], 'oversized' => ['contents']];
    }

    private function request(File $file, ?string $range = null): Request
    {
        $expiresAt = time() + TelegramDownloadStreamToken::TTL_SECONDS;

        return new Request(Mockery::mock(Client::class), 'GET', new Uri("http://127.0.0.1/files/{$file->id}/content"), [
            'X-Roxi-Download-User' => (string) $file->user_id,
            'X-Roxi-Download-Expires' => (string) $expiresAt,
            'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expiresAt),
            ...($range === null ? [] : ['Range' => $range]),
        ]);
    }

    private function manifest(File $file, string $bytes): void
    {
        FileOperation::factory()->create([
            'file_id' => $file->id, 'user_id' => $file->user_id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['integrity_manifest' => [
                'version' => 1, 'block_bytes' => PreparedDownloadIntegrity::BLOCK_BYTES,
                'source' => app(PreparedDownloadIntegrity::class)->source($file),
                'sha256' => hash('sha256', $bytes),
                'blocks' => array_map(fn (string $block): string => hash('sha256', $block), str_split($bytes, PreparedDownloadIntegrity::BLOCK_BYTES)),
                'origin' => $file->checksum === null ? 'observed' : 'upload',
            ]],
        ]);
    }
}
