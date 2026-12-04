<?php

namespace Tests\Feature\Telegram;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Telegram\Runtime\BridgeTransferAdmission;
use App\Domains\Telegram\Runtime\MusicDiscoveryRequestHandler;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramUploadStreamBridge;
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

    public function test_shared_bridge_capacity_preserves_playback_and_upload_headroom_and_releases_idempotently(): void
    {
        $admission = app(BridgeTransferAdmission::class);
        $this->assertSame($admission, app(BridgeTransferAdmission::class));
        $download = $admission::DOWNLOAD;
        $music = $admission::MUSIC;
        $upload = $admission::UPLOAD;
        $first = $admission->acquire($download, 1);
        $second = $admission->acquire($download, 1);
        $this->assertInstanceOf(\Closure::class, $first);
        $this->assertInstanceOf(\Closure::class, $second);
        $this->assertSame(429, $admission->acquire($download, 1));
        $third = $admission->acquire($download, 2);
        $fourth = $admission->acquire($download, 2);
        $this->assertInstanceOf(\Closure::class, $third);
        $this->assertInstanceOf(\Closure::class, $fourth);
        $this->assertSame(503, $admission->acquire($download, 3));
        $playback = $admission->acquire($music, 3);
        $this->assertInstanceOf(\Closure::class, $playback);
        $this->assertSame(503, $admission->acquire($music, 4), 'The upload reserve must remain available.');
        $sending = $admission->acquire($upload, 4);
        $this->assertInstanceOf(\Closure::class, $sending);
        $this->assertSame(503, $admission->acquire($upload, 5));
        $first();
        $first();
        $replacement = $admission->acquire($download, 1);
        $this->assertInstanceOf(\Closure::class, $replacement);
        $this->assertSame(503, $admission->acquire($download, 3));
        $playback();
        $this->assertSame(503, $admission->acquire($upload, 5), 'Playback reserve must remain available.');
        $nextPlayback = $admission->acquire($music, 5);
        $this->assertInstanceOf(\Closure::class, $nextPlayback);
        foreach ([$second, $third, $fourth, $sending, $replacement, $nextPlayback] as $release) {
            $release();
        }
        $this->assertInstanceOf(\Closure::class, $admission->acquire($upload, 5));
    }

    public function test_upload_session_retains_its_permit_until_producer_finishes_or_fails(): void
    {
        $admission = app(BridgeTransferAdmission::class);
        $bridge = app(TelegramUploadStreamBridge::class);
        $first = $admission->acquire($admission::UPLOAD, 1);
        $second = $admission->acquire($admission::UPLOAD, 2);
        $session = $bridge->begin(1, 3, $first);
        $bridge->begin(2, 3, $second);
        $session->write('abc');
        $session->finish();
        $this->assertSame(503, $admission->acquire($admission::UPLOAD, 3));
        $bridge->finish(1);
        $bridge->finish(1);
        $replacement = $admission->acquire($admission::UPLOAD, 3);
        $this->assertInstanceOf(\Closure::class, $replacement);
        $this->assertSame(503, $admission->acquire($admission::UPLOAD, 4));
        $bridge->fail(2, new \RuntimeException('Fixture cancelled.'));
        $last = $admission->acquire($admission::UPLOAD, 4);
        $this->assertInstanceOf(\Closure::class, $last);
        $replacement();
        $last();
    }
}
