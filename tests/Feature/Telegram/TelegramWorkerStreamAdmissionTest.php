<?php

namespace Tests\Feature\Telegram;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Telegram\Runtime\MusicDiscoveryRequestHandler;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TelegramUploadStreamBridge;
use App\Domains\Telegram\Runtime\TelegramUploadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramWorkerStreamRequestHandler;
use App\Domains\Telegram\Runtime\WorkerTransferScheduler;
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
        $admission = app(WorkerTransferScheduler::class);
        $this->assertSame($admission, app(WorkerTransferScheduler::class));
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
        $admission = app(WorkerTransferScheduler::class);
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

    public function test_worker_budget_reserves_every_transfer_class_and_weights_tus_parts(): void
    {
        config(['telegram.worker.transfer_budget' => 8, 'resumable-upload.parallel_parts' => 8]);
        $scheduler = app(WorkerTransferScheduler::class);
        $tus = $scheduler->acquireTus();
        $this->assertSame(4, $tus['width']);
        $this->assertNull($scheduler->acquireTus());
        $queue = $scheduler->acquireQueue();
        $this->assertInstanceOf(\Closure::class, $queue);
        $this->assertNull($scheduler->acquireQueue());
        $download = $scheduler->acquire($scheduler::DOWNLOAD, 1);
        $music = $scheduler->acquire($scheduler::MUSIC, 1);
        $upload = $scheduler->acquire($scheduler::UPLOAD, 1);
        foreach ([$download, $music, $upload] as $permit) {
            $this->assertInstanceOf(\Closure::class, $permit);
        }
        $this->assertSame(['download' => 1, 'upload' => 1, 'music' => 1, 'queue' => 1, 'tus' => 4], $scheduler->usage());
        $this->assertSame(503, $scheduler->acquire($scheduler::DOWNLOAD, 2));
        $tus['release']();
        $tus['release']();
        $next = $scheduler->acquire($scheduler::DOWNLOAD, 2);
        $this->assertInstanceOf(\Closure::class, $next);
        $this->assertSame(3, ($replacement = $scheduler->acquireTus())['width']);
        foreach ([$queue, $download, $music, $upload, $next, $replacement['release']] as $release) {
            $release();
        }
        $this->assertTrue($scheduler->isIdle());
    }

    public function test_stopping_worker_drains_bridge_permits_before_exit(): void
    {
        $scheduler = app(WorkerTransferScheduler::class);
        $consumer = app(TelegramQueueConsumer::class);
        $release = $scheduler->acquire($scheduler::MUSIC, 1);
        $consumer->stop();
        $this->assertTrue($consumer->isDrained());
        $this->assertFalse($consumer->shouldExit());
        $release();
        $this->assertTrue($consumer->shouldExit());
    }

    public function test_one_owner_cannot_monopolize_all_bridge_classes(): void
    {
        $scheduler = app(WorkerTransferScheduler::class);
        $held = [
            $scheduler->acquire($scheduler::DOWNLOAD, 1),
            $scheduler->acquire($scheduler::DOWNLOAD, 1),
            $scheduler->acquire($scheduler::MUSIC, 1),
            $scheduler->acquire($scheduler::UPLOAD, 1),
        ];
        foreach ($held as $release) {
            $this->assertInstanceOf(\Closure::class, $release);
        }
        $this->assertSame(429, $scheduler->acquire($scheduler::MUSIC, 1));
        $otherMusic = $scheduler->acquire($scheduler::MUSIC, 2);
        $otherUpload = $scheduler->acquire($scheduler::UPLOAD, 2);
        $this->assertInstanceOf(\Closure::class, $otherMusic);
        $this->assertInstanceOf(\Closure::class, $otherUpload);
        foreach ([...$held, $otherMusic, $otherUpload] as $release) {
            $release();
        }
        $this->assertTrue($scheduler->isIdle());
    }
}
