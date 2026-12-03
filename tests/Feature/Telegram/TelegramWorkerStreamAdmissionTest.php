<?php

namespace Tests\Feature\Telegram;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Telegram\Runtime\MusicDiscoveryRequestHandler;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramUploadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramWorkerStreamRequestHandler;
use GuzzleHttp\Psr7\Uri;
use Mockery;
use Tests\TestCase;

final class TelegramWorkerStreamAdmissionTest extends TestCase
{
    public function test_worker_stop_blocks_new_bridge_requests_without_interrupting_existing_responses(): void
    {
        $uploads = Mockery::mock(TelegramUploadStreamRequestHandler::class);
        $downloads = Mockery::mock(TelegramDownloadStreamRequestHandler::class);
        $music = Mockery::mock(MusicDiscoveryRequestHandler::class);
        $uploads->shouldNotReceive('handleRequest');
        $downloads->shouldNotReceive('handleRequest');
        $music->shouldReceive('handleRequest')->once()->andReturn(new Response(206, [], 'existing-data'));
        $handler = new TelegramWorkerStreamRequestHandler($uploads, $downloads, $music);
        $request = static fn (string $method, string $path): Request => new Request(
            Mockery::mock(Client::class), $method, new Uri('http://127.0.0.1'.$path));
        $oldStop = RoxiEventHandler::$stopRequested;
        try {
            RoxiEventHandler::$stopRequested = false;
            $existing = $handler->handleRequest($request('GET', '/music/accounts/1/chats/2/tracks/3'));
            $this->assertSame(206, $existing->getStatus());
            RoxiEventHandler::$stopRequested = true;
            foreach ([
                ['PUT', '/files/1/content'],
                ['GET', '/files/1/content'],
                ['HEAD', '/files/1/content'],
                ['GET', '/music/accounts/1/dialogs'],
                ['GET', '/music/accounts/1/chats/2/search/0/10'],
                ['GET', '/music/accounts/1/chats/2/tracks/3'],
                ['HEAD', '/music/accounts/1/chats/2/tracks/3'],
            ] as [$method, $path]) {
                $response = $handler->handleRequest($request($method, $path));
                $this->assertSame(503, $response->getStatus());
                $this->assertSame('5', $response->getHeader('retry-after'));
            }
            $this->assertSame('existing-data', $existing->getBody()->read());
        } finally {
            RoxiEventHandler::$stopRequested = $oldStop;
        }
    }
}
