<?php

namespace Tests\Live;

use Amp\DeferredFuture;
use Amp\Http\Server\Request;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use App\Domains\Files\Actions\ForwardResumableUploadPart;
use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileType;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Contracts\PersonalTelegramSessionClient;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Jobs\TelegramOperationJob;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MadelineProtoFactory;
use App\Domains\Telegram\Runtime\MadelineProtoIpcTransfer;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoPersonalTelegramSessionClient;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiEventHandler;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamRequestHandler;
use App\Domains\Telegram\Runtime\TelegramDownloadStreamToken;
use App\Domains\Telegram\Runtime\TelegramOperationProcessor;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\TelegramUploadStreamServer;
use App\Domains\Telegram\Runtime\WorkerHealth;
use App\Domains\Telegram\Runtime\WorkerLock;
use App\Domains\Telegram\StorageManager;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use danog\MadelineProto\API;
use danog\MadelineProto\FileRedirect;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\MTProto\SpecialMethodType;
use danog\MadelineProto\Stream\MTProtoTransport\AbridgedStream;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Foundation\Application;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Revolt\EventLoop;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class EncryptedSharingIsolatedTest extends TestCase
{
    public function createApplication(): Application
    {
        $root = getenv('ROXI_SHARING_QA_ROOT');
        if (! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
            || realpath($root) !== $root || (fileperms($root) & 0777) !== 0700
            || getcwd() !== $root || getenv('APP_BASE_PATH') !== $root
            || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== ':memory:'
            || getenv('DB_URL') !== '' || is_file($root.'/.env') || ! is_file($root.'/.env.testing')) {
            throw new \RuntimeException('Run this test only using the isolated QA launcher.');
        }
        $app = parent::createApplication();
        if ($app->basePath() !== $root || $app->environmentPath() !== $root
            || $app->storagePath() !== $root.'/storage'
            || config('queue.default') !== 'sync' || config('cache.default') !== 'array'
            || config('session.driver') !== 'array' || ! in_array(config('broadcasting.default'), [null, 'null'], true)
            || config('telegram.app_id') || config('telegram.api_hash')
            || config('telegram.database.host') !== 'test-database-disabled'
            || config('telegram.worker.upload_bridge_url') !== 'http://127.0.0.1:1'
            || config('encrypted-sharing.test_candidate') !== false) {
            throw new \RuntimeException('QA environment is not isolated.');
        }

        return $app;
    }

    public static function fixtures(): array
    {
        return [
            'empty' => [0, false],
            'small' => [73, true],
            'multi-chunk-with-failure-retry-and-expiry' => [1048593, true],
            'large-four-chunk' => [3145745, false],
            'small-with-stream-reupload' => [73, true, true],
            'small-with-staged-retries' => [73, true, false, true],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_browser_and_laravel_share_and_reencrypt_a_synthetic_file_in_one_isolated_process(int $plaintextSize, bool $exerciseFaults, bool $syntheticReupload = false, bool $syntheticStagedRetry = false): void
    {
        // The entire database lives in this process. Do not roll back irreversible
        // application migrations or open a persistent database for this harness.
        config(['encrypted-sharing.test_candidate' => true]);
        RequireEncryptedGrantCandidate::enforce();
        config(['encrypted-sharing.test_candidate' => false]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $state = getenv('ROXI_QA_SESSION_ROOT');
        $session = null;
        $chats = ['sender' => -1000000000101, 'recipient' => -1000000000102];
        $journal = storage_path('qa-pending.json');
        $interruptDirection = getenv('ROXI_QA_INTERRUPT_DIRECTION') ?: null;
        if (($syntheticReupload || $syntheticStagedRetry) && getenv('ROXI_QA_TRANSPORT') === 'live') {
            $this->markTestSkipped('Synthetic stream failure fixture is not a live transport case.');
        }
        $allowReupload = $syntheticReupload;
        // The real queue honors delayed jobs. This isolated sync harness
        // explicitly drives eligible deliveries, never bypassing their lease.
        if (getenv('ROXI_QA_TRANSPORT') === 'live') {
            config(['telegram.worker.max_attempts' => 3,
                // The synchronous harness has no worker heartbeat; keep its
                // private lease longer than a payload attempt plus RPC cleanup.
                'telegram.worker.operation_lease_seconds' => $plaintextSize > 2 * 1024 * 1024 ? 600 : 120,
            ]);
        }
        if ($allowReupload) {
            config(['telegram.storage.upload_retry_mode' => 'stream']);
        }
        if ($interruptDirection !== null && (getenv('ROXI_QA_TRANSPORT') !== 'live' || $plaintextSize !== 1048593)) {
            throw new \RuntimeException('Interruption testing requires the live multi-chunk fixture.');
        }
        try {
            if (getenv('ROXI_QA_TRANSPORT') === 'live') {
                if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
                    throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
                }
                $session = new QaMtprotoSession($state);
                $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, interruptDirection: $interruptDirection, fixtureBytes: $plaintextSize);
                $chats = $session->destinations();
                $journal = $state.'/pending.json';
            }
            $runtime = new QaMtprotoRuntime($session ?? new QaSyntheticMtprotoClient($syntheticReupload || $syntheticStagedRetry, $syntheticStagedRetry), $chats, $journal, realpath(Storage::disk('local')->path('telegram-download')), $exerciseFaults);
            $this->app->instance(RoxiRuntime::class, $runtime);
            app(WorkerHealth::class)->register(true);
            app(WorkerHealth::class)->heartbeat(true, true);
            try {
                $this->runBrowserScenario($chats, $runtime, $session, $plaintextSize, $exerciseFaults, $allowReupload, $syntheticReupload, $syntheticStagedRetry);
            } finally {
                $runtime->cleanup();
            }
            if ($interruptDirection !== null) {
                $this->assertTrue($session->interruptionRecovered(), 'Real TCP interruption and recovery were not proven.');
            }
        } finally {
            $session?->restoreTransport();
        }
    }

    public function test_pipeline_ack_before_ingress_complete(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account pipeline QA required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $session = new QaMtprotoSession($state);
        $part = PipelinedUploadSpool::PART_BYTES;
        $first = random_bytes($part);
        $remaining = random_bytes($part + 17);
        $size = strlen($first.$remaining);
        $spool = PipelinedUploadSpool::create(storage_path('pipeline-qa'), $size);
        $reader = PipelinedUploadSpool::open(storage_path('pipeline-qa'));
        $spool->append(0, $first);
        try {
            // Use the existing pinned personal QA IPC connection and real
            // MadelineProto uploadFromCallable. No sendMedia is ever issued:
            // these are disposable temporary Telegram parts, not a document.
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
            $api = $session->personalApi();
            $deadline = new MadelineProtoTransferDeadline(170);
            $ack = new DeferredFuture;
            $firstAckSeen = false;
            $started = hrtime(true);
            $progress = function (float $percent) use ($ack, &$firstAckSeen, $reader, $started): void {
                if ($percent > 0 && ! $firstAckSeen) {
                    $firstAckSeen = true;
                    $ack->complete(['percent' => $percent, 'offset' => $reader->checkpoint()['offset'],
                        'seconds' => round((hrtime(true) - $started) / 1e9, 2)]);
                }
            };
            $upload = \Amp\async(fn () => MadelineProtoIpcTransfer::forApi($api)->upload(
                fn (int $offset, int $length): string => $reader->read($offset, $length, $deadline),
                $size, 'application/octet-stream', (string) Str::uuid(),
                $progress, $deadline,
            ))->ignore();
            try {
                $firstAck = $ack->getFuture()->await($deadline);
                $this->assertSame($part, $firstAck['offset']);
                $this->assertLessThan(100.0, $firstAck['percent']);
                $this->assertFalse($upload->isComplete());
                fwrite(STDERR, 'QA first actual Telegram acknowledgement before ingress completion: '.json_encode($firstAck, JSON_THROW_ON_ERROR).PHP_EOL);
                $spool->append($part, $remaining);
                $result = $upload->await($deadline);
                $this->assertSame(3, $result['parts']);
                $this->assertSame($size, $reader->checkpoint()['offset']);
                $this->assertSame(hash('sha256', $first.$remaining), hash_file('sha256', storage_path('pipeline-qa/payload')));
                fwrite(STDERR, 'QA temporary Telegram upload completed; no message published. elapsed='.round((hrtime(true) - $started) / 1e9, 2).'s'.PHP_EOL);
            } finally {
                // Let the bounded transfer terminate before the launcher
                // removes its source, including on an assertion failure.
                if (! $upload->isComplete()) {
                    try {
                        $upload->await(new TimeoutCancellation($deadline->remainingSeconds() + 6));
                    } catch (\Throwable) {
                        // No message publication occurs in this fixture.
                    }
                }
            }
        } finally {
            $session->restoreTransport();
        }
    }

    public function test_pipeline_live_benchmark(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '4' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account benchmark required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $session = new QaMtprotoSession($state);
        $size = 3 * 1024 * 1024 + 17;
        $part = PipelinedUploadSpool::PART_BYTES;
        // The identical random fixture is reused across both trials, with
        // new Telegram upload IDs and independent private spool directories.
        $source = random_bytes($size);
        $digest = hash('sha256', $source);
        $results = [];
        try {
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: $size);
            $api = $session->personalApi();
            $transfer = MadelineProtoIpcTransfer::forApi($api);
            foreach (['sequential', 'pipelined'] as $mode) {
                $path = storage_path('benchmark-'.$mode);
                $writer = PipelinedUploadSpool::create($path, $size);
                $reader = PipelinedUploadSpool::open($path);
                $deadline = new MadelineProtoTransferDeadline(300);
                $receivedAt = null;
                $firstAck = null;
                $ackCount = 0;
                $partCount = intdiv($size - 1, $part) + 1;
                $peakRss = QaPipelineBenchmark::rssBytes();
                $baseline = memory_get_usage(true);
                memory_reset_peak_usage();
                $started = hrtime(true);
                $elapsed = static fn (): float => (hrtime(true) - $started) / 1e9;
                $sampler = EventLoop::repeat(0.1, static function () use (&$peakRss): void {
                    $peakRss = max($peakRss, QaPipelineBenchmark::rssBytes());
                });
                $producer = \Amp\async(function () use ($writer, $source, $size, $part, $deadline, $elapsed, &$receivedAt): void {
                    for ($offset = 0; $offset < $size; $offset += $part) {
                        $bytes = substr($source, $offset, $part);
                        \Amp\delay(strlen($bytes) / 65536, cancellation: $deadline);
                        $writer->append($offset, $bytes);
                    }
                    $receivedAt = $elapsed();
                    fwrite(STDERR, 'QA ingress complete at '.round($receivedAt, 2).'s'.PHP_EOL);
                })->ignore();
                $upload = null;
                try {
                    if ($mode === 'sequential') {
                        $producer->await($deadline);
                    }
                    $progress = static function (float $percent) use (&$ackCount, &$firstAck, $elapsed, $reader, $partCount): void {
                        $ackCount = max($ackCount, (int) round($percent * $partCount / 100));
                        if ($ackCount > 0 && $firstAck === null) {
                            $firstAck = ['seconds' => round($elapsed(), 3), 'received_bytes' => $reader->checkpoint()['offset']];
                            fwrite(STDERR, 'QA benchmark first ACK '.json_encode($firstAck, JSON_THROW_ON_ERROR).PHP_EOL);
                        }
                    };
                    $upload = \Amp\async(fn () => $transfer->upload(
                        fn (int $offset, int $length): string => $reader->read($offset, $length, $deadline),
                        $size, 'application/octet-stream', (string) Str::uuid(), $progress, $deadline,
                    ))->ignore();
                    $result = $upload->await($deadline);
                    $producer->await($deadline);
                    $this->assertSame($partCount, $result['parts']);
                    $this->assertSame($partCount, $ackCount);
                    $this->assertNotNull($firstAck);
                    $this->assertSame($size, $reader->checkpoint()['offset']);
                    $this->assertSame($digest, hash_file('sha256', $path.'/payload'));
                    $stats = stat($path.'/payload');
                    $results[$mode] = [
                        'bytes' => $size, 'parts' => $partCount, 'ingress_target_bytes_per_second' => 65536,
                        'ingress_seconds' => round($receivedAt, 3), 'first_ack' => $firstAck,
                        'total_seconds' => round($elapsed(), 3),
                        'php_baseline_bytes' => $baseline, 'php_peak_bytes' => memory_get_peak_usage(true),
                        'sampled_caller_rss_bytes' => max($peakRss, QaPipelineBenchmark::rssBytes()),
                        'retained_payload_bytes' => $stats['size'], 'allocated_payload_bytes' => $stats['blocks'] * 512,
                    ];
                    fwrite(STDERR, 'QA LIVE BENCHMARK '.$mode.' '.json_encode($results[$mode], JSON_THROW_ON_ERROR).PHP_EOL);
                } finally {
                    EventLoop::cancel($sampler);
                    foreach ([$producer, $upload] as $future) {
                        if ($future !== null && ! $future->isComplete()) {
                            try {
                                $future->await(new TimeoutCancellation($deadline->remainingSeconds() + 6));
                            } catch (\Throwable) {
                                // No message publication; allow the bounded attempt to terminate.
                            }
                        }
                    }
                    unset($reader, $writer);
                    foreach (new \FilesystemIterator($path) as $entry) {
                        unlink($entry->getPathname());
                    }
                    rmdir($path);
                }
            }
            $this->assertSame($size, $results['sequential']['first_ack']['received_bytes']);
            fwrite(STDERR, 'QA LIVE COMPARISON '.json_encode([
                'sequential_seconds' => $results['sequential']['total_seconds'],
                'pipelined_seconds' => $results['pipelined']['total_seconds'],
                'reduction_percent' => round(100 * (1 - $results['pipelined']['total_seconds'] / $results['sequential']['total_seconds']), 2),
                'overlap_observed' => $results['pipelined']['first_ack']['received_bytes'] < $size,
            ], JSON_THROW_ON_ERROR).PHP_EOL);
        } finally {
            $session->restoreTransport();
        }
    }

    public function test_pipeline_real_part_process_crash(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '7' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account crash fixture required.');
        }

        $root = storage_path();
        $source = random_bytes(524288 + 17);
        $this->assertSame(strlen($source), file_put_contents($root.'/crash-source', $source));
        $script = base_path('tests/Live/pipeline-crash-child.php');
        $run = function (string $mode, bool $kill = false) use ($script, $root): void {
            $process = proc_open([PHP_BINARY, $script, $mode], [
                ['file', '/dev/null', 'r'], ['file', $root.'/crash-child.log', 'a'],
                ['file', $root.'/crash-child.log', 'a'],
            ], $pipes);
            $this->assertIsResource($process);
            try {
                $until = hrtime(true) + 360_000_000_000;
                do {
                    $status = proc_get_status($process);
                    if ($kill && is_file($root.'/crash-accepted')) {
                        $this->assertTrue($status['running']);
                        $this->assertTrue(proc_terminate($process, 9));
                        do {
                            usleep(100000);
                            $status = proc_get_status($process);
                        } while ($status['running'] && hrtime(true) < $until);
                        $this->assertFalse($status['running']);
                        $this->assertSame(9, $status['termsig']);

                        return;
                    }
                    if (! $status['running']) {
                        $this->assertFalse($kill, 'Child exited before real ACK');
                        $this->assertSame(0, $status['exitcode'], file_get_contents($root.'/crash-child.log'));

                        return;
                    }
                    usleep(100000);
                } while (hrtime(true) < $until);
                $this->fail('Child deadline exceeded');
            } finally {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
        };
        $run('initial', true);
        $checkpoint = json_decode(file_get_contents($root.'/crash-checkpoint'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $checkpoint['acknowledged']);
        $run('resume');
        $this->assertSame(hash('sha256', $source), hash_file('sha256', $root.'/crash-result'));
        $this->assertSame($checkpoint['file_id'], json_decode(file_get_contents($root.'/crash-checkpoint'), true, flags: JSON_THROW_ON_ERROR)['file_id']);
        fwrite(STDERR, "Real Telegram part ACK, SIGKILL, same-ID replay and downloaded SHA-256 verified.\n");
    }

    public function test_dedicated_qa_baseline_transport_restored(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '9' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit dedicated QA transport verification required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json') || is_link($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $session = new QaMtprotoSession($state);
        $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null);
        $session->restartPipelineIpc();
        $api = $session->personalApi();
        $this->assertSame(API::LOGGED_IN, $api->getAuthorization());
        $client = Client::giveInstanceBySession($api->getSessionName());
        $this->assertInstanceOf(Client::class, $client);
        $authorized = MadelineProtoPartTransport::resolveIpcMediaDc(
            static fn (string $method, array $args): mixed => $client->__call($method, $args),
            new MadelineProtoTransferDeadline(30),
        );
        $pin = getenv('ROXI_QA_MEDIA_DC') ?: null;
        $partDc = MadelineProtoPartTransport::selectMediaDc($authorized, $pin);
        fwrite(STDERR, 'QA DC ROUTING '.json_encode([
            'authorized_session_dc' => abs($authorized), 'file_part_dc' => abs($partDc),
            'file_part_rpc_target' => $partDc, 'source' => 'configured selection (no payload sent)',
        ], JSON_THROW_ON_ERROR).PHP_EOL);
        $effective = $api->getSettings();
        $this->assertSame(1, $effective->getConnection()->getMaxMediaSocketCount());
        $this->assertSame(AbridgedStream::class, $effective->getConnection()->getProtocol());
        $this->assertFalse($effective->getConnection()->getRetry());
        $this->assertSame(1, $effective->getFiles()->getUploadParallelChunks());
        $this->assertSame(1, $effective->getFiles()->getDownloadParallelChunks());
        $this->assertFileDoesNotExist($state.'/pending.json');
        fwrite(STDERR, "QA baseline transport verified after dedicated IPC restart. No file or message sent.\n");
        if (getenv('ROXI_QA_DC_DIAGNOSTIC') === '1') {
            $deadline = new MadelineProtoTransferDeadline(45);
            $current = $client->__call('getDataCenterId', []);
            $nearest = $client->__call('methodCallAsyncRead', ['help.getNearestDc', [
                'specialMethodType' => SpecialMethodType::USER_RELATED,
                'cancellation' => $deadline,
                'timeout' => max(0.001, $deadline->remainingSeconds()),
                'floodWaitLimit' => 0,
            ], null]);
            $this->assertIsArray($nearest);
            $this->assertSame(abs($authorized), $nearest['this_dc']);
            $this->assertContains($nearest['nearest_dc'], [1, 2, 3, 4, 5]);
            fwrite(STDERR, 'QA DC DIAGNOSTIC '.json_encode([
                'current_datacenter' => $current,
                'user_related_this_dc' => $nearest['this_dc'],
                'nearest_dc' => $nearest['nearest_dc'],
                'selected_media_dc' => abs($partDc),
            ], JSON_THROW_ON_ERROR).PHP_EOL);
            if (str_ends_with($state, '/roxifile-sharing-qa-dc2')) {
                // One random temporary part only; never publish, finalize, or
                // follow a redirect. The library manages normal DC authorization.
                $deadline = new MadelineProtoTransferDeadline(45);
                $outcome = ['target_dc' => 2, 'bytes' => 4096];
                try {
                    $ack = $client->__call('methodCallAsyncRead', ['upload.saveFilePart', [
                        'file_id' => random_int(1, PHP_INT_MAX), 'file_part' => 0,
                        'bytes' => random_bytes(4096), 'specialMethodType' => SpecialMethodType::FILE_RELATED,
                        'cancellation' => $deadline, 'timeout' => max(0.001, $deadline->remainingSeconds()),
                        'floodWaitLimit' => 0,
                    ], -2]);
                    $outcome['acknowledged'] = $ack === true;
                } catch (FileRedirect $error) {
                    $outcome['acknowledged'] = false;
                    $outcome['redirect_dc'] = abs($error->dc);
                }
                fwrite(STDERR, 'QA DC2 TEMPORARY PART '.json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL);
            }
            $this->assertFileDoesNotExist($state.'/pending.json');

            return;
        }
        if (getenv('ROXI_QA_REQUIRE_PAIRED_DC') === '1') {
            QaPipelineBenchmark::requirePairedDc($authorized, $partDc, (int) (getenv('ROXI_QA_EXPECTED_DC') ?: '2'));
            fwrite(STDERR, "QA PAIRED DC PREFLIGHT PASSED (authorization only; no payload sent).\n");
        }
    }

    public function test_pipeline_low_level_stable_part_ids(): void
    {
        $restart = getenv('ROXI_QA_PIPELINE') === '3';
        if (! in_array(getenv('ROXI_QA_PIPELINE'), ['2', '3'], true) || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account part checkpoint QA required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $session = new QaMtprotoSession($state);
        try {
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
            $api = $session->personalApi();
            $client = Client::giveInstanceBySession($api->getSessionName());
            $this->assertInstanceOf(Client::class, $client);
            $dc = $client->__call('getDataCenterId', []);
            $this->assertIsInt($dc);
            $this->assertNotSame(0, $dc);
            $account = (int) $api->getSelf()['id'];
            $first = random_bytes(PipelinedUploadSpool::PART_BYTES);
            $last = random_bytes(17);
            $deadline = new MadelineProtoTransferDeadline(420);
            $rpc = static function (string $method, array $args) use ($client, $dc, $deadline): mixed {
                $deadline->throwIfRequested();
                $args['cancellation'] = $deadline;
                $args['timeout'] = min(90, $deadline->remainingSeconds());
                $args['floodWaitLimit'] = 0;
                // Pin the logical DC. Vendor FILE_RELATED may select its
                // media connection. A FileRedirect is not silently retried here.
                if (str_starts_with($method, 'upload.')) {
                    $args['specialMethodType'] = SpecialMethodType::FILE_RELATED;
                }

                return \Amp\async(fn () => $client->__call('methodCallAsyncRead', [$method, $args, $dc]))->ignore()
                    ->await(new TimeoutCancellation($deadline->remainingSeconds() + 5));
            };
            $save = function (QaPipelinePartCheckpoint $checkpoint, int $part, string $bytes) use ($rpc): void {
                $request = $checkpoint->request($part, $bytes);
                $started = hrtime(true);
                $this->assertTrue($rpc($request['method'], $request['args']));
                $checkpoint->markAcknowledged($part, $bytes);
                fwrite(STDERR, 'QA '.$request['method'].' part='.$part.' acknowledged in '.round((hrtime(true) - $started) / 1e9, 2).'s'.PHP_EOL);
            };
            $path = storage_path('small-part-checkpoint.json');
            $checkpoint = QaPipelinePartCheckpoint::create($path, $account, $dc, strlen($first.$last));
            $id = $checkpoint->fileId();
            $save($checkpoint, 0, $first);
            unset($checkpoint);
            if ($restart) {
                $session->restartPipelineIpc();
                $this->assertSame($dc, $client->__call('getDataCenterId', []));
                $this->assertSame($account, (int) $session->personalApi()->getSelf()['id']);
                fwrite(STDERR, "QA dedicated IPC restarted; account and logical DC verified.\n");
            }
            $checkpoint = QaPipelinePartCheckpoint::reopen($path, $account, $dc);
            $this->assertSame($id, $checkpoint->fileId());
            $this->assertTrue($checkpoint->acknowledged(0, $first));
            $this->assertFalse($checkpoint->acknowledged(1, $last));
            // The restart fixture deliberately skips the acknowledged part.
            // The non-restart fixture separately exercises identical replay.
            if (! $restart) {
                $save($checkpoint, 0, $first);
            }
            $save($checkpoint, 1, $last);
            $this->assertTrue($checkpoint->acknowledged(1, $last));
            // uploadMedia creates a media reference but sends no chat message.
            // Verify real server-side reassembly and exact downloaded bytes.
            $name = (string) Str::uuid();
            $media = $rpc('messages.uploadMedia', [
                'peer' => ['_' => 'inputPeerSelf'],
                'media' => ['_' => 'inputMediaUploadedDocument',
                    'file' => ['_' => 'inputFile', 'id' => $id, 'parts' => 2, 'name' => $name, 'md5_checksum' => md5($first.$last)],
                    'mime_type' => 'application/octet-stream',
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $name]],
                ],
            ]);
            $this->assertSame('messageMediaDocument', $media['_']);
            $this->assertSame(strlen($first.$last), $media['document']['size']);
            $session->download($media, storage_path('pipeline-parts-result'));
            $this->assertSame(hash('sha256', $first.$last), hash_file('sha256', storage_path('pipeline-parts-result')));
            fwrite(STDERR, "QA small file reassembled and SHA-256 verified without publication.\n");
            if ($restart) {
                fwrite(STDERR, "QA acknowledged first part reused after IPC restart without retransmission.\n");

                return;
            }
            // Prove the large-file method separately, without sending a
            // complete 10+ MiB fixture in this bounded feasibility check.
            $path = storage_path('big-part-checkpoint.json');
            $checkpoint = QaPipelinePartCheckpoint::create($path, $account, $dc, 10 * 1024 * 1024 + 17);
            $id = $checkpoint->fileId();
            $save($checkpoint, 0, $first);
            unset($checkpoint);
            $checkpoint = QaPipelinePartCheckpoint::reopen($path, $account, $dc);
            $this->assertSame($id, $checkpoint->fileId());
            $this->assertTrue($checkpoint->acknowledged(0, $first));
            $save($checkpoint, 0, $first);
            fwrite(STDERR, "QA big-file first part and identical replay acknowledged; no finalization.\n");
        } finally {
            $session->restoreTransport();
        }
    }

    public function test_pipeline_large_file_performance(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '8' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account large pipeline QA required.');
        }

        $mib = (int) getenv('ROXI_QA_LARGE_MIB');
        $this->assertContains($mib, [2, 10, 12, 50, 100]);
        $parallel = (int) (getenv('ROXI_QA_PARALLEL_PARTS') ?: 1);
        $this->assertContains($parallel, [1, 2, 4, 8]);
        $this->assertTrue($parallel === 1 || in_array($mib, [2, 10], true) || (in_array($mib, [50, 100], true) && $parallel === 4));
        $qosMode = getenv('ROXI_QA_QOS_MODE') ?: '';
        $qosLoad = getenv('ROXI_QA_QOS_LOAD') ?: '';
        $qos = $qosMode !== '';
        if ($qos) {
            $this->assertContains($qosMode, ['sequential', 'fixed', 'adaptive', 'adaptive-v2']);
            $this->assertContains($qosLoad, ['idle', 'music']);
            $this->assertSame(10, $mib);
            $this->assertSame($qosMode === 'sequential' ? 1 : 4, $parallel);
            $this->assertSame('1', getenv('ROXI_QA_REQUIRE_PAIRED_DC'));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', getenv('ROXI_QA_BENCHMARK_SEED') ?: '');
        }
        $size = $mib * 1024 * 1024;
        $part = PipelinedUploadSpool::PART_BYTES;
        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_encrypted' => true,
            'resumable-upload.forward_enabled' => true, 'resumable-upload.publication_enabled' => false,
            'resumable-upload.part_timeout_seconds' => 180, 'resumable-upload.profile_parts' => $mib === 2 || getenv('ROXI_QA_PART_TIMING') === '1',
            'resumable-upload.parallel_parts' => $parallel,
            'resumable-upload.music_aware_adaptive_enabled' => in_array($qosMode, ['adaptive', 'adaptive-v2'], true),
            'resumable-upload.music_latency_adaptive_enabled' => $qosMode === 'adaptive-v2']);
        $session = new QaMtprotoSession($state);
        try {
            // Keep the existing generic QA size guard. This fixture uses
            // bounded part RPCs and an explicitly bounded download instead.
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
            $api = $session->personalApi();
            $client = Client::giveInstanceBySession($api->getSessionName());
            $this->assertInstanceOf(Client::class, $client);
            $authorized = MadelineProtoPartTransport::resolveIpcMediaDc(
                static fn (string $method, array $args): mixed => $client->__call($method, $args),
                new MadelineProtoTransferDeadline(30),
            );
            $pin = getenv('ROXI_QA_MEDIA_DC') ?: null;
            config(['telegram.transfer_media_dc' => $pin, 'telegram.transfer_media_dc_mode' => getenv('ROXI_QA_AUTO_DC') === '1' ? 'auto' : null]);
            $partDc = MadelineProtoPartTransport::selectMediaDc($authorized, $pin);
            fwrite(STDERR, 'QA DC ROUTING '.json_encode([
                'authorized_session_dc' => abs($authorized), 'file_part_dc' => abs($partDc),
                'file_part_rpc_target' => $partDc, 'source' => 'configured selection; awaiting payload ACK',
            ], JSON_THROW_ON_ERROR).PHP_EOL);
            if (getenv('ROXI_QA_REQUIRE_PAIRED_DC') === '1') {
                QaPipelineBenchmark::requirePairedDc($authorized, $partDc, (int) (getenv('ROXI_QA_EXPECTED_DC') ?: '2'));
            }
            $self = (int) $api->getSelf()['id'];
            $owner = User::factory()->create();
            $account = TelegramAccount::factory()->forUser($owner)->create(['status' => TelegramAccountStatus::Connected]);
            $connection = TelegramConnection::factory()->connected()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Personal, 'chat_id' => $self, 'encryption_mode' => 'contents',
            ]);
            $sessionName = app(PersonalTelegramRuntimeManager::class)->sessionNameFor($account);
            $factory = new class($api, $sessionName) extends MadelineProtoFactory
            {
                public function __construct(private readonly API $api, private readonly string $allowed) {}

                public function makePersonal(array $config, string $session): API
                {
                    if ($session !== $this->allowed) {
                        throw new \RuntimeException('Unexpected personal QA session.');
                    }

                    return $this->api;
                }
            };
            $this->app->instance(PersonalTelegramSessionClient::class, new MadelineProtoPersonalTelegramSessionClient($factory));
            $this->app->forgetInstance(PersonalTelegramRuntimeManager::class);
            $this->app->forgetInstance(TelegramQueueConsumer::class);

            // Generate encrypted fixture in bounded chunks (1 MiB plaintext),
            // not a file-sized PHP string. Existing ROXIF001 chunk format.
            $chunk = 1024 * 1024;
            $plainSize = $size - 64 - 16 * $mib;
            $salt = QaPipelineBenchmark::fixtureBytes(32, 'large-source-salt');
            $header = 'ROXIF001'.$salt.pack('JJNN', $plainSize, $connection->id, $chunk, 0);
            $key = hash_hkdf('sha256', QaPipelineBenchmark::fixtureBytes(32, 'large-source-master'), 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", $salt);
            $source = storage_path('large-source');
            $stream = fopen($source, 'xb');
            $this->assertIsResource($stream);
            $plainHash = hash_init('sha256');
            fwrite($stream, $header);
            for ($offset = 0, $index = 0; $offset < $plainSize; $offset += $chunk, $index++) {
                $plain = QaPipelineBenchmark::fixtureBytes(min($chunk, $plainSize - $offset), 'large-source-plaintext-'.$index);
                hash_update($plainHash, $plain);
                $encrypted = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, pack('NNN', 0, 0, $index), $tag, $header.pack('N', $index));
                $this->assertIsString($encrypted);
                $this->assertSame(strlen($plain) + 16, fwrite($stream, $encrypted.$tag));
            }
            fclose($stream);
            unset($plain, $encrypted, $tag);
            $this->assertSame($size, filesize($source));
            $digest = hash_file('sha256', $source);
            if (($mib === 2 || ($mib === 10 && getenv('ROXI_QA_BENCHMARK_SEED'))) && $authorized === $partDc) {
                $name = (string) Str::uuid();
                $client = Client::giveInstanceBySession($api->getSessionName());
                $this->assertInstanceOf(Client::class, $client);
                $nearest = \Amp\async(fn () => $client->__call('methodCallAsyncRead', ['help.getNearestDc', [
                    'specialMethodType' => SpecialMethodType::USER_RELATED,
                    'cancellation' => new MadelineProtoTransferDeadline(30), 'timeout' => 30,
                ], null]))->ignore()->await(new TimeoutCancellation(35));
                $beforeDc = $nearest['this_dc'];
                $this->assertContains($beforeDc, [1, 2, 3, 4, 5]);
                if (getenv('ROXI_QA_REQUIRE_PAIRED_DC') === '1') {
                    QaPipelineBenchmark::requirePairedDc(-$beforeDc, $partDc, (int) (getenv('ROXI_QA_EXPECTED_DC') ?: '2'));
                }
                $startedLegacy = hrtime(true);
                $legacy = MadelineProtoIpcTransfer::forApi($api)->upload(
                    static fn (int $offset, int $length): string => file_get_contents($source, offset: $offset, length: $length),
                    $size, 'application/octet-stream', $name, static function (): void {},
                    new MadelineProtoTransferDeadline(600),
                );
                $legacySeconds = (hrtime(true) - $startedLegacy) / 1e9;
                $this->assertSame('inputFile', $legacy['_']);
                $client = Client::giveInstanceBySession($api->getSessionName());
                $this->assertInstanceOf(Client::class, $client);
                $legacyMedia = \Amp\async(fn () => $client->__call('methodCallAsyncRead', ['messages.uploadMedia', [
                    'peer' => ['_' => 'inputPeerSelf'], 'media' => ['_' => 'inputMediaUploadedDocument', 'file' => $legacy,
                        'mime_type' => 'application/octet-stream',
                        'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $name]]],
                    'cancellation' => new MadelineProtoTransferDeadline(90), 'timeout' => 90,
                ], abs($beforeDc)]))->ignore()->await(new TimeoutCancellation(95));
                $this->assertSame($size, $legacyMedia['document']['size']);
                if (getenv('ROXI_QA_REQUIRE_PAIRED_DC') === '1') {
                    $this->assertSame($beforeDc, $legacyMedia['document']['dc_id']);
                }
                $legacyResult = storage_path('ab-legacy-result');
                MadelineProtoIpcTransfer::forApi($api)->download($legacyMedia, $legacyResult, new MadelineProtoTransferDeadline(180));
                $this->assertSame($digest, hash_file('sha256', $legacyResult));
                unlink($legacyResult);
                fwrite(STDERR, 'QA AB LEGACY '.json_encode(['bytes' => $size, 'seconds' => round($legacySeconds, 3),
                    'bytes_per_second' => round($size / $legacySeconds), 'authorized_dc' => $beforeDc, 'document_dc' => $legacyMedia['document']['dc_id'], 'source_sha256' => $digest, 'sha256' => true], JSON_THROW_ON_ERROR).PHP_EOL);
            } elseif ($mib <= 10 && $authorized !== $partDc) {
                fwrite(STDERR, 'QA AB LEGACY SKIPPED '.json_encode([
                    'reason' => 'MadelineProto legacy uploader uses a different authorized session DC.',
                    'authorized_dc' => abs($authorized), 'required_dc' => abs($partDc),
                ], JSON_THROW_ON_ERROR).PHP_EOL);
            }
            $ingress = app(ManageResumableUpload::class);
            $this->assertLessThanOrEqual($ingress->maxSize(), $size);
            $upload = $ingress->create($owner, new CreateResumableUploadData(
                $size, $connection->id, null, (string) Str::uuid(), '', base64_encode($header), $digest,
            ));
            $qosTransport = null;
            $music = null;
            $musicFuture = null;
            $audioSamples = ['baseline' => [], 'mixed' => [], 'recovered' => []];
            $manager = app(PersonalTelegramRuntimeManager::class);
            $audioRoot = storage_path();
            $offsets = [512 * 1024, 1536 * 1024, 2560 * 1024];
            if ($qos) {
                $qosTransport = new QaQosPartTransport(app(RoxiRuntime::class), $manager);
                $this->app->instance(MadelineProtoPartTransport::class, $qosTransport);
                if ($qosLoad === 'music') {
                    $music = QaConcurrentMusicRange::prepare($api, $audioRoot, distinctRegions: true, targetDc: getenv('ROXI_QA_AUTO_DC') === '1' ? null : abs($partDc));
                    $this->assertSame(abs($partDc), $music['document']['dc_id']);
                    foreach ($offsets as $rangeOffset) {
                        $audioSamples['baseline'][] = QaConcurrentMusicRange::sample($manager, $account, $music, $audioRoot, $rangeOffset);
                    }
                    // Both policies begin with an equally quiet session.
                    \Amp\delay(10.1);
                }
            }
            $worker = app(TelegramQueueConsumer::class);
            $started = hrtime(true);
            $peakRss = QaPipelineBenchmark::rssBytes();
            $daemonPeakRss = 0;
            $proxyConnectionsPeak = 0;
            $daemonSamples = 0;
            $daemonSampler = null;
            if ($mib >= 10) {
                $proxies = $api->getSettings()->getConnection()->getProxies();
                $proxy = $proxies[SocksProxy::class][0] ?? null;
                $this->assertIsArray($proxy);
                $this->assertSame('127.0.0.1', $proxy['address']);
                $this->assertIsInt($proxy['port']);
                $probe = new QaDaemonBenchmark($state.'/session', $proxy['port']);
                $sampleDaemon = static function () use ($probe, &$daemonPeakRss, &$proxyConnectionsPeak, &$daemonSamples): void {
                    $sample = $probe->sample();
                    if ($sample !== null) {
                        $daemonSamples++;
                        $daemonPeakRss = max($daemonPeakRss, $sample['rss_bytes']);
                        $proxyConnectionsPeak = max($proxyConnectionsPeak, $sample['proxy_tcp_connections']);
                    }
                };
                $sampleDaemon();
                $daemonSampler = EventLoop::repeat(1, $sampleDaemon);
            }
            memory_reset_peak_usage();
            $sampler = EventLoop::repeat(0.25, static function () use (&$peakRss): void {
                $peakRss = max($peakRss, QaPipelineBenchmark::rssBytes());
            });
            $firstAck = null;
            $ingressSeconds = null;
            $forwardStarted = null;
            $peakBacklogBytes = 0;
            $maxPartAttemptsSeen = 0;
            $retryTransitions = 0;
            $lastState = $upload->telegram_state;
            $retryKinds = [];
            $deadline = new TimeoutCancellation(5400);
            try {
                for ($offset = 0; $offset < $size; $offset += $part) {
                    $bytes = file_get_contents($source, offset: $offset, length: $part);
                    $this->assertIsString($bytes);
                    $ingress->append($owner, $upload->id, $offset, $bytes);
                    if ($qos) {
                        // Start both workloads from a completely committed source.
                        // Existing pipelined benchmarks remain unchanged.
                        continue;
                    }
                    $forwardStarted ??= hrtime(true);
                    $worker->tick();
                    \Amp\delay(0.05, cancellation: $deadline);
                    $upload->refresh();
                    $peakBacklogBytes = max($peakBacklogBytes, max(0, $upload->offset - $upload->telegram_acked_bytes));
                    if ($upload->telegram_state === 'retrying' && $lastState !== 'retrying') {
                        $retryTransitions++;
                        $kind = $upload->telegram_error ?? 'unknown';
                        $retryKinds[$kind] = ($retryKinds[$kind] ?? 0) + 1;
                    }
                    $lastState = $upload->telegram_state;
                    if (getenv('ROXI_QA_PART_TIMING') === '1') {
                        $maxPartAttemptsSeen = max($maxPartAttemptsSeen, (int) DB::table('resumable_upload_parts')
                            ->where('upload_id', $upload->id)->max('attempts'));
                    }
                    if ($firstAck === null && $upload->telegram_acked_bytes > 0) {
                        $firstAck = ['seconds' => round((hrtime(true) - $started) / 1e9, 3), 'ingress_bytes' => $upload->offset];
                    }
                }
                $ingressSeconds = (hrtime(true) - $started) / 1e9;
                if ($qos) {
                    $peakBacklogBytes = $size;
                    $forwardStarted = hrtime(true);
                    $worker->tick();
                    if ($music !== null) {
                        $musicFuture = \Amp\async(static function () use ($manager, $account, $music, $audioRoot, $offsets): array {
                            $samples = [];
                            foreach ($offsets as $rangeOffset) {
                                $samples[] = QaConcurrentMusicRange::sample($manager, $account, $music, $audioRoot, $rangeOffset);
                            }

                            return $samples;
                        });
                    }
                }
                $lastReported = 0;
                $lastGeneration = $upload->telegram_generation;
                $generationAge = max(60, min(3600, (int) config('resumable-upload.generation_max_age_seconds', 3600)));
                fwrite(STDERR, 'QA GENERATION BUDGET initial '.json_encode(QaPipelineBenchmark::generationBudget($size, 0, 0, $generationAge), JSON_THROW_ON_ERROR).PHP_EOL);
                $lastAck = $upload->telegram_acked_bytes;
                $lastProgress = hrtime(true);
                $lastProbe = 0;
                $stallProbe = null;
                do {
                    $worker->tick();
                    \Amp\delay(0.25, cancellation: $deadline);
                    $upload->refresh();
                    $peakBacklogBytes = max($peakBacklogBytes, max(0, $upload->offset - $upload->telegram_acked_bytes));
                    if ($upload->telegram_state === 'retrying' && $lastState !== 'retrying') {
                        $retryTransitions++;
                        $kind = $upload->telegram_error ?? 'unknown';
                        $retryKinds[$kind] = ($retryKinds[$kind] ?? 0) + 1;
                    }
                    $lastState = $upload->telegram_state;
                    if (getenv('ROXI_QA_PART_TIMING') === '1') {
                        $maxPartAttemptsSeen = max($maxPartAttemptsSeen, (int) DB::table('resumable_upload_parts')
                            ->where('upload_id', $upload->id)->max('attempts'));
                    }
                    if ($firstAck === null && $upload->telegram_acked_bytes > 0) {
                        $firstAck = ['seconds' => round((hrtime(true) - $started) / 1e9, 3), 'ingress_bytes' => $upload->offset];
                    }
                    if ($upload->telegram_generation !== $lastGeneration) {
                        $lastGeneration = $upload->telegram_generation;
                        $lastReported = 0;
                        fwrite(STDERR, "QA generation changed to {$lastGeneration}; contiguous progress reset.\n");
                    }
                    if ($upload->telegram_acked_bytes - $lastReported >= 2 * 1024 * 1024) {
                        $lastReported = $upload->telegram_acked_bytes;
                        fwrite(STDERR, "QA large ACK {$lastReported}/{$size} bytes\n");
                        if ($upload->telegram_started_at !== null && $mib >= 50) {
                            $age = max(0, now()->getTimestamp() - $upload->telegram_started_at->getTimestamp());
                            fwrite(STDERR, 'QA GENERATION BUDGET '.json_encode([
                                'generation' => $lastGeneration,
                                ...QaPipelineBenchmark::generationBudget($size, $lastReported, $age, $generationAge),
                            ], JSON_THROW_ON_ERROR).PHP_EOL);
                        }
                    }
                    if ($upload->telegram_acked_bytes !== $lastAck) {
                        $lastAck = $upload->telegram_acked_bytes;
                        $lastProgress = hrtime(true);
                    }
                    // Snapshot after 60s without contiguous progress, at most
                    // once per 120s. Only run during a stall, not normal transfer.
                    if ($stallProbe?->isComplete()) {
                        $stallProbe->await();
                        $stallProbe = null;
                    }
                    if ($upload->telegram_state !== 'failed' && $stallProbe === null
                        && hrtime(true) - $lastProgress >= 60_000_000_000
                        && hrtime(true) - $lastProbe >= 120_000_000_000) {
                        $lastProbe = hrtime(true);
                        $stallProbe = \Amp\async(fn () => $session->probeNetwork('stall'));
                    }
                    if ($upload->telegram_state === 'failed') {
                        break;
                    }
                } while ($upload->telegram_state !== 'parts_ready' || ! $worker->isDrained());
            } finally {
                $forwardEnded = hrtime(true);
                EventLoop::cancel($sampler);
                if (isset($stallProbe)) {
                    $stallProbe->await();
                }
                if ($daemonSampler !== null) {
                    EventLoop::cancel($daemonSampler);
                }
                if ($musicFuture !== null) {
                    $audioSamples['mixed'] = $musicFuture->await();
                }
            }
            $seconds = ($forwardEnded - ($forwardStarted ?? $started)) / 1e9;
            $endToEndSeconds = ($forwardEnded - $started) / 1e9;
            if ($upload->telegram_state !== 'parts_ready') {
                fwrite(STDERR, 'QA LARGE FAILED '.json_encode([
                    'state' => $upload->telegram_state, 'error' => $upload->telegram_error,
                    'received_bytes' => $upload->offset, 'acknowledged_bytes' => $upload->telegram_acked_bytes,
                    'generation' => $upload->telegram_generation, 'attempts' => $upload->telegram_attempts,
                    'forward_seconds' => round($seconds, 3), 'daemon_samples' => $daemonSamples,
                    'sampled_daemon_rss_peak_bytes' => $daemonSamples > 0 ? $daemonPeakRss : null,
                    'sampled_daemon_proxy_tcp_peak' => $daemonSamples > 0 ? $proxyConnectionsPeak : null,
                ], JSON_THROW_ON_ERROR).PHP_EOL);
            }
            $this->assertSame('parts_ready', $upload->telegram_state, $upload->telegram_error ?? 'Large forwarding failed.');
            if ($pin !== null) {
                $this->assertSame($partDc, $upload->telegram_dc, 'TUS file parts did not stay on the selected media DC.');
            }
            if ($qosLoad === 'music') {
                foreach ($offsets as $rangeOffset) {
                    $audioSamples['recovered'][] = QaConcurrentMusicRange::sample($manager, $account, $music, $audioRoot, $rangeOffset);
                }
            }
            $this->assertSame($size, $upload->telegram_acked_bytes);
            $this->assertSame($digest, $upload->checksum);
            $this->assertCount(intdiv($size, $part), $upload->telegram_part_digests);
            $this->assertSame($upload->telegram_part_digests, $upload->telegram_source_digests);
            $spool = Storage::disk('local')->path('tus-spool/'.$upload->id.'/payload');
            $stats = stat($spool);
            $this->assertSame($size, $stats['size']);
            $this->assertSame($digest, hash_file('sha256', $spool));
            fwrite(STDERR, 'QA LARGE FORWARD '.json_encode([
                'bytes' => $size, 'parts' => intdiv($size, $part), 'generation' => $upload->telegram_generation, 'parallel_parts' => $parallel,
                'telegram_dc' => $upload->telegram_dc, 'source_sha256' => $digest, 'max_part_attempts_seen' => $maxPartAttemptsSeen,
                'retry_transitions' => $retryTransitions, 'retry_kinds' => $retryKinds,
                'peak_backlog_bytes' => $peakBacklogBytes, 'spool_allocated_bytes' => $stats['blocks'] * 512,
                'media_socket_limit' => QaMtprotoSession::mediaSocketLimit(getenv('ROXI_QA_MEDIA_SOCKET_LIMIT')),
                'ingress_seconds' => round($ingressSeconds, 3), 'end_to_end_seconds' => round($endToEndSeconds, 3), 'first_ack' => $firstAck,
                'forward_seconds' => round($seconds, 3), 'bytes_per_second' => round($size / $seconds),
                'php_peak_bytes' => memory_get_peak_usage(true), 'sampled_caller_rss_bytes' => max($peakRss, QaPipelineBenchmark::rssBytes()),
                'retained_payload_bytes' => $stats['size'], 'allocated_payload_bytes' => $stats['blocks'] * 512,
                'daemon_samples' => $daemonSamples,
                'sampled_daemon_rss_peak_bytes' => $daemonSamples > 0 ? $daemonPeakRss : null,
                'sampled_daemon_proxy_tcp_peak' => $daemonSamples > 0 ? $proxyConnectionsPeak : null,
            ], JSON_THROW_ON_ERROR).PHP_EOL);

            $client = Client::giveInstanceBySession($api->getSessionName());
            $this->assertInstanceOf(Client::class, $client);
            $file = ['_' => $size > 10 * 1024 * 1024 ? 'inputFileBig' : 'inputFile',
                'id' => $upload->telegram_file_id, 'parts' => intdiv($size, $part), 'name' => $upload->filename];
            if ($file['_'] === 'inputFile') {
                $file['md5_checksum'] = md5_file($source);
            }
            $deadline = new MadelineProtoTransferDeadline(90);
            $media = \Amp\async(fn () => $client->__call('methodCallAsyncRead', ['messages.uploadMedia', [
                'peer' => ['_' => 'inputPeerSelf'], 'media' => ['_' => 'inputMediaUploadedDocument', 'file' => $file,
                    'mime_type' => 'application/octet-stream',
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $upload->filename]]],
                'cancellation' => $deadline, 'timeout' => 90,
            ], abs($upload->telegram_dc)]))->ignore()->await(new TimeoutCancellation(95));
            $this->assertSame('messageMediaDocument', $media['_']);
            $this->assertSame($size, $media['document']['size']);
            if ($pin !== null) {
                $this->assertSame(abs($partDc), $media['document']['dc_id'], 'Telegram did not create the document on the requested DC.');
            }
            $result = storage_path('large-result');
            $downloadStarted = hrtime(true);
            MadelineProtoIpcTransfer::forApi($api)->download($media, $result, new MadelineProtoTransferDeadline(1800));
            $this->assertSame($digest, hash_file('sha256', $result));
            $stream = fopen($result, 'rb');
            $this->assertIsResource($stream);
            $this->assertSame($header, fread($stream, 64));
            $decodedHash = hash_init('sha256');
            for ($offset = 0, $index = 0; $offset < $plainSize; $offset += $chunk, $index++) {
                $length = min($chunk, $plainSize - $offset);
                $payload = fread($stream, $length + 16);
                $decoded = openssl_decrypt(substr($payload, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, pack('NNN', 0, 0, $index), substr($payload, -16), $header.pack('N', $index));
                $this->assertIsString($decoded);
                hash_update($decodedHash, $decoded);
            }
            fclose($stream);
            $this->assertSame(hash_final($plainHash), hash_final($decodedHash));
            $this->assertDatabaseCount('files', 0);
            $this->assertDatabaseCount('file_operations', 0);
            $ingress->terminate($owner, $upload->id);
            $this->assertFileDoesNotExist($spool);
            $this->assertDatabaseCount('resumable_uploads', 0);
            $this->assertDatabaseCount('resumable_upload_parts', 0);
            fwrite(STDERR, 'QA LARGE VERIFIED '.json_encode(['bytes' => $size, 'download_and_verify_seconds' => round((hrtime(true) - $downloadStarted) / 1e9, 3), 'sha256' => true, 'decrypt' => true, 'cleanup' => true], JSON_THROW_ON_ERROR).PHP_EOL);
            if ($qos) {
                fwrite(STDERR, 'QA MUSIC QOS '.json_encode([
                    'mode' => $qosMode, 'load' => $qosLoad, 'source_sha256' => $digest,
                    'windows' => $qosTransport->windows, 'ranges' => $audioSamples,
                    'forward_started_ns' => $forwardStarted, 'forward_ended_ns' => $forwardEnded,
                    'audio_document_dc' => $music['document']['dc_id'] ?? null,
                    'audio_pattern' => $music === null ? null : 'distinct-pcm-v2',
                ], JSON_THROW_ON_ERROR).PHP_EOL);
            }
        } catch (\Throwable $error) {
            $session->probeNetwork('failure');
            throw $error;
        } finally {
            $session->restoreTransport();
        }
    }

    public function test_pipeline_worker_commits_real_telegram_parts_before_full_ingress(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '5' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account worker pipeline QA required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $plain = getenv('ROXI_QA_PLAIN') === '1';
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_encrypted' => ! $plain,
            'resumable-upload.allow_plaintext' => $plain, 'resumable-upload.forward_enabled' => true,
            'resumable-upload.part_timeout_seconds' => 180]);
        $session = new QaMtprotoSession($state);
        $changeRoute = getenv('ROXI_QA_ROUTE_CHANGE') === '1';
        $expiry = getenv('ROXI_QA_EXPIRY') === '1';
        $interrupt = getenv('ROXI_QA_WORKER_INTERRUPT') === '1';
        $repeated = getenv('ROXI_QA_REPEATED') === '1';
        $outage = getenv('ROXI_QA_OUTAGE') === '1';
        $lock = null;
        $previousLock = RoxiEventHandler::$lock;
        try {
            if ($interrupt) {
                config(['resumable-upload.part_timeout_seconds' => 90, 'resumable-upload.auto_reconnect_enabled' => true]);
                if ($outage) {
                    config(['resumable-upload.max_part_attempts' => 2]);
                }
                $lock = new WorkerLock('native-pipeline-interruption-qa', 600);
                $this->assertTrue($lock->acquire());
                RoxiEventHandler::$lock = $lock;
            }
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null,
                interruptDirection: ($changeRoute || $interrupt) ? 'upload' : null, fixtureBytes: 3145745);
            $api = $session->personalApi();
            $self = (int) $api->getSelf()['id'];
            $owner = User::factory()->create();
            $account = TelegramAccount::factory()->forUser($owner)->create(['status' => TelegramAccountStatus::Connected]);
            $connection = TelegramConnection::factory()->connected()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Personal, 'chat_id' => $self, 'encryption_mode' => $plain ? 'none' : 'contents',
            ]);
            $sessionName = app(PersonalTelegramRuntimeManager::class)->sessionNameFor($account);
            $factory = new class($api, $sessionName) extends MadelineProtoFactory
            {
                public function __construct(private readonly API $api, private readonly string $allowed) {}

                public int $restarts = 0;

                public function restartPersonal(API $api, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
                {
                    if ($session !== $this->allowed || $api !== $this->api) {
                        throw new \RuntimeException('Unexpected QA reconnect session.');
                    }
                    parent::restartPersonal($api, $api->getSessionName(), $expectedSelf, $deadline, $activity, $assertOwnership);
                    $this->restarts++;
                }

                public function makePersonal(array $config, string $session): API
                {
                    if ($session !== $this->allowed) {
                        throw new \RuntimeException('Unexpected personal QA session.');
                    }

                    return $this->api;
                }
            };
            $this->app->instance(PersonalTelegramSessionClient::class, new MadelineProtoPersonalTelegramSessionClient($factory));
            $this->app->forgetInstance(PersonalTelegramRuntimeManager::class);
            $this->app->forgetInstance(TelegramQueueConsumer::class);

            $part = PipelinedUploadSpool::PART_BYTES;
            $header = null;
            if ($plain) {
                $bytes = random_bytes($part + 17);
            } else {
                $plaintext = random_bytes($part + 17 - 80);
                $salt = random_bytes(32);
                $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
                $key = hash_hkdf('sha256', random_bytes(32), 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", $salt);
                $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 12), $tag, $header.pack('N', 0));
                $this->assertIsString($encrypted);
                $bytes = $header.$encrypted.$tag;
            }
            $this->assertSame($part + 17, strlen($bytes));
            $ingress = app(ManageResumableUpload::class);
            $upload = $ingress->create($owner, new CreateResumableUploadData(
                strlen($bytes), $connection->id, null, (string) Str::uuid(), '', $header === null ? null : base64_encode($header), $plain ? null : hash('sha256', $bytes),
            ));
            $ingress->append($owner, $upload->id, 0, substr($bytes, 0, $part));
            $worker = app(TelegramQueueConsumer::class);
            $started = hrtime(true);
            if ($interrupt) {
                $session->armPersonalFault();
            }
            $deadline = new TimeoutCancellation(480);
            $pendingId = null;
            $pendingDigest = null;
            $failedAttempts = [];
            $resumed = false;
            do {
                $worker->tick();
                while (! $worker->isDrained()) {
                    \Amp\delay(0.1, cancellation: $deadline);
                }
                $upload->refresh();
                if ($outage && ! $resumed && $upload->telegram_state === 'failed') {
                    $this->assertSame(2, $upload->telegram_attempts);
                    $this->assertContains($upload->telegram_error, ['timeout', 'network']);
                    $this->assertSame(2, $session->interruptionCount());
                    $this->assertSame($pendingId, $upload->telegram_file_id);
                    $this->assertSame($pendingDigest, $upload->telegram_pending_digest);
                    $this->assertSame(0, $upload->telegram_acked_bytes);
                    $this->assertSame($part, $upload->offset);
                    $this->assertNull($upload->telegram_lease_token);
                    $this->assertNull($upload->telegram_available_at);
                    $this->assertSame(1, $factory->restarts);
                    $expiry = $upload->expires_at;
                    for ($i = 0; $i < 3; $i++) {
                        $worker->tick();
                        \Amp\delay(1, cancellation: $deadline);
                        $this->assertTrue($worker->isDrained());
                    }
                    $this->assertSame(2, $upload->fresh()->telegram_attempts);
                    $this->assertSame(1, $factory->restarts);
                    $upload = $ingress->retryForwarding($owner, $upload->id);
                    $this->assertSame($pendingId, $upload->telegram_file_id);
                    $this->assertSame($pendingDigest, $upload->telegram_pending_digest);
                    $this->assertSame($part, $upload->offset);
                    $this->assertSame(0, $upload->telegram_attempts);
                    $this->assertTrue($expiry->equalTo($upload->expires_at));
                    $resumed = true;
                    fwrite(STDERR, "QA retry budget exhausted; explicit owner resume retained source and checkpoint.\n");

                    continue;
                }
                if ($upload->telegram_acked_bytes === $part || $upload->telegram_state === 'failed' || ! $interrupt) {
                    break;
                }
                if ($upload->telegram_state === 'retrying' && $pendingId === null) {
                    $this->assertContains($upload->telegram_error, ['timeout', 'network']);
                    $this->assertTrue($session->interruptionObserved());
                    $pendingId = $upload->telegram_file_id;
                    $pendingDigest = $upload->telegram_pending_digest;
                    $this->assertIsInt($pendingId);
                    $this->assertSame(hash('sha256', substr($bytes, 0, $part)), $pendingDigest);
                    $this->assertSame(0, $upload->telegram_acked_bytes);
                    $this->assertSame($part, $upload->offset);
                    $this->assertNull($upload->telegram_lease_token);
                    fwrite(STDERR, "QA durable retry checkpoint verified; awaiting automatic reconnect.\n");
                }
                if ($repeated && $upload->telegram_state === 'retrying' && in_array($upload->telegram_error, ['timeout', 'network'], true)
                    && ! isset($failedAttempts[$upload->telegram_attempts])) {
                    $attempt = $upload->telegram_attempts;
                    $failedAttempts[$attempt] = true;
                    $this->assertSame($pendingId, $upload->telegram_file_id);
                    $this->assertSame($pendingDigest, $upload->telegram_pending_digest);
                    $this->assertSame(0, $upload->telegram_acked_bytes);
                    $this->assertSame($part, $upload->offset);
                    $this->assertNull($upload->telegram_lease_token);
                    $this->assertSame($attempt, $session->interruptionCount());
                    $this->assertNotNull($upload->telegram_available_at);
                    $this->assertGreaterThanOrEqual(5 * 2 ** ($attempt - 1) - 1, now()->diffInSeconds($upload->telegram_available_at, false));
                    fwrite(STDERR, "QA retry attempt $attempt: durable checkpoint and backoff verified.\n");
                    if ($attempt === 1) {
                        $session->armPersonalFault();
                    }
                }
                \Amp\delay(1, cancellation: $deadline);
            } while (true);
            $this->assertSame($part, $upload->telegram_acked_bytes, $upload->telegram_error ?? 'Part not acknowledged.');
            $this->assertSame('receiving', $upload->state);
            $this->assertSame($part, $upload->offset);
            $id = $upload->telegram_file_id;
            $this->assertIsInt($id);
            $this->assertLessThan(0, $upload->telegram_dc);
            if ($interrupt) {
                $session->confirmPersonalRecovery();
                if ($repeated) {
                    $this->assertSame($outage ? [1] : [1, 2], array_keys($failedAttempts));
                    if ($outage) {
                        $this->assertTrue($resumed);
                    }
                    $this->assertSame(2, $session->interruptionCount());
                    $this->assertSame(0, $upload->telegram_attempts);
                }
                $this->assertTrue($session->interruptionRecovered());
                if ($pendingId !== null) {
                    $this->assertSame($pendingId, $upload->telegram_file_id);
                    $this->assertSame([$pendingDigest], $upload->telegram_part_digests);
                    $this->assertSame(1, $upload->telegram_generation);
                    $this->assertSame($repeated ? 2 : 1, $factory->restarts);
                    fwrite(STDERR, "QA automatic reconnect and identical pending part replay verified.\n");
                }
            }
            $oldRoute = $upload->telegram_route;
            $oldGeneration = $upload->telegram_generation;
            if ($changeRoute) {
                $session->switchPipelineRoute();
                $upload->refresh();
                $this->assertSame($id, $upload->telegram_file_id);
                $this->assertSame($part, $upload->telegram_acked_bytes);
                $this->assertSame($part, $upload->offset);
                $this->assertSame($oldRoute, $upload->telegram_route);
            }
            fwrite(STDERR, 'QA worker first real ACK before final ingress, seconds='.round((hrtime(true) - $started) / 1e9, 2).PHP_EOL);

            // Recreate coordinator/consumer; its next part is determined
            // solely by the persisted checkpoint, not process-local state.
            $this->app->forgetInstance(TelegramQueueConsumer::class);
            $ingress->append($owner, $upload->id, $part, substr($bytes, $part));
            $worker = app(TelegramQueueConsumer::class);
            $deadline = new TimeoutCancellation(360);
            do {
                $worker->tick();
                while (! $worker->isDrained()) {
                    \Amp\delay(0.1, cancellation: $deadline);
                }
                $upload->refresh();
                if (in_array($upload->telegram_state, ['parts_ready', 'failed'], true) || ! $changeRoute) {
                    break;
                }
                \Amp\delay(0.5, cancellation: $deadline);
            } while (true);
            $this->assertSame('parts_ready', $upload->telegram_state, $upload->telegram_error ?? 'Part not acknowledged.');
            if ($changeRoute) {
                $this->assertNotSame($id, $upload->telegram_file_id);
                $this->assertNotSame($oldRoute, $upload->telegram_route);
                $this->assertSame($oldGeneration + 1, $upload->telegram_generation);
                $this->assertSame(hash('sha256', substr($bytes, 0, $part)), $upload->telegram_source_digests[0]);
                $id = $upload->telegram_file_id;
                fwrite(STDERR, "QA route changed: new Telegram generation, retained ingress and source digest.\n");
            } else {
                $this->assertSame($id, $upload->telegram_file_id);
            }
            $this->assertSame(strlen($bytes), $upload->telegram_acked_bytes);
            $this->assertSame([hash('sha256', substr($bytes, 0, $part)), hash('sha256', substr($bytes, $part))], $upload->telegram_part_digests);

            if ($expiry) {
                // Use the minimum supported local age, real wall-clock time,
                // and actual Telegram ACKs; never edit a persisted timestamp.
                config(['resumable-upload.generation_max_age_seconds' => 60]);
                $original = $upload->fresh();
                $this->assertSame('received', $original->state);
                $this->assertSame($original->length, $original->offset);
                $this->assertNotNull($original->telegram_started_at);
                $deadline = new TimeoutCancellation(75);
                while ($original->telegram_started_at->gt(now()->subSeconds(60))) {
                    \Amp\delay(0.5, cancellation: $deadline);
                }
                fwrite(STDERR, "QA natural local generation expiry reached; replaying fully committed source.\n");
                $this->app->forgetInstance(TelegramQueueConsumer::class);
                $worker = app(TelegramQueueConsumer::class);
                $deadline = new TimeoutCancellation(300);
                do {
                    $worker->tick();
                    while (! $worker->isDrained()) {
                        \Amp\delay(0.1, cancellation: $deadline);
                    }
                    $upload->refresh();
                    if ($upload->telegram_state === 'failed' || ($upload->telegram_state === 'parts_ready'
                        && $upload->telegram_generation > $original->telegram_generation)) {
                        break;
                    }
                    \Amp\delay(0.5, cancellation: $deadline);
                } while (true);
                $this->assertSame('parts_ready', $upload->telegram_state, $upload->telegram_error ?? 'Expired generation replay failed.');
                $this->assertSame($original->telegram_generation + 1, $upload->telegram_generation);
                $this->assertSame('generation_expired', $upload->telegram_generation_reason);
                $this->assertNotSame($original->telegram_file_id, $upload->telegram_file_id);
                $this->assertSame($original->telegram_route, $upload->telegram_route);
                $this->assertSame($original->telegram_self_id, $upload->telegram_self_id);
                $this->assertSame($original->offset, $upload->offset);
                $this->assertSame($original->checksum, $upload->checksum);
                $this->assertSame($original->telegram_source_digests, $upload->telegram_source_digests);
                $this->assertSame($original->telegram_part_digests, $upload->telegram_part_digests);
                $this->assertSame($original->length, $upload->telegram_acked_bytes);
                $this->assertTrue($original->expires_at->equalTo($upload->expires_at));
                $id = $upload->telegram_file_id;
                fwrite(STDERR, "QA real generation replay completed without any new ingress.\n");
            }

            // Verify server-side reassembly with uploadMedia only. No chat
            // message, no file/operation row, no production finalization.
            $client = Client::giveInstanceBySession($api->getSessionName());
            $this->assertInstanceOf(Client::class, $client);
            $deadline = new MadelineProtoTransferDeadline(90);
            $media = \Amp\async(fn () => $client->__call('methodCallAsyncRead', ['messages.uploadMedia', [
                'peer' => ['_' => 'inputPeerSelf'], 'media' => ['_' => 'inputMediaUploadedDocument',
                    'file' => ['_' => 'inputFile', 'id' => $id, 'parts' => 2, 'name' => $upload->filename, 'md5_checksum' => md5($bytes)],
                    'mime_type' => 'application/octet-stream',
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $upload->filename]]],
                'cancellation' => $deadline, 'timeout' => 90,
            ], abs($upload->telegram_dc)]))->ignore()->await(new TimeoutCancellation(95));
            $this->assertSame('messageMediaDocument', $media['_']);
            $session->download($media, storage_path('worker-pipeline-result'));
            $this->assertSame(hash('sha256', $bytes), hash_file('sha256', storage_path('worker-pipeline-result')));
            $this->assertSame(hash('sha256', $bytes), $upload->fresh()->checksum);
            $this->assertDatabaseCount('files', 0);
            $this->assertDatabaseCount('file_operations', 0);
            $ingress->terminate($owner, $upload->id);
            $this->assertDatabaseCount('resumable_uploads', 0);
            fwrite(STDERR, 'QA worker checkpoint and remote SHA-256 verified; '.($plain ? 'plaintext' : 'ciphertext')."; no publication.\n");
        } finally {
            try {
                $session->restoreTransport();
            } finally {
                RoxiEventHandler::$lock = $previousLock;
                $lock?->release();
            }
        }
    }

    public function test_pipeline_worker_reconciles_real_publication(): void
    {
        if (getenv('ROXI_QA_PIPELINE') !== '6' || getenv('ROXI_QA_TRANSPORT') !== 'live'
            || getenv('ROXI_QA_PERSONAL') !== '1') {
            $this->markTestSkipped('Explicit disposable-account worker pipeline QA required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || $state === '' || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session missing or prior cleanup unresolved.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_encrypted' => true,
            'resumable-upload.allow_plaintext' => false, 'resumable-upload.forward_enabled' => true,
            'resumable-upload.part_timeout_seconds' => 300, 'resumable-upload.publication_enabled' => false]);
        $session = new QaMtprotoSession($state);
        $lock = null;
        $previousLock = RoxiEventHandler::$lock;
        $record = null;
        $upload = null;
        $journal = $state.'/pending.json';
        try {
            $interrupt = getenv('ROXI_QA_INTERRUPT_DIRECTION') === 'upload';
            if ($interrupt) {
                config(['resumable-upload.part_timeout_seconds' => 90, 'resumable-upload.auto_reconnect_enabled' => true]);
                $lock = new WorkerLock('native-pipeline-reconnect-qa', 600);
                $this->assertTrue($lock->acquire());
                RoxiEventHandler::$lock = $lock;
            }
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null,
                interruptDirection: $interrupt ? 'upload' : null, fixtureBytes: 3145745);
            $api = $session->personalApi();
            $this->assertFalse(PersonalSessionFence::daemonStopped($api->getSessionName()),
                'The actual MadelineProto daemon must hold its vendor session lock.');
            $self = (int) $api->getSelf()['id'];
            $owner = User::factory()->create();
            $account = TelegramAccount::factory()->forUser($owner)->create(['status' => TelegramAccountStatus::Connected]);
            $connection = TelegramConnection::factory()->connected()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Personal, 'chat_id' => $self, 'encryption_mode' => 'contents',
            ]);
            $sessionName = app(PersonalTelegramRuntimeManager::class)->sessionNameFor($account);
            $factory = new class($api, $sessionName, $session) extends MadelineProtoFactory
            {
                public int $restarts = 0;

                public function __construct(private readonly API $api, private readonly string $allowed, private readonly QaMtprotoSession $qa) {}

                public function restartPersonal(API $api, string $session, int $expectedSelf, MadelineProtoTransferDeadline $deadline, PersonalSessionActivity $activity, callable $assertOwnership): void
                {
                    if ($session !== $this->allowed || $api !== $this->qa->personalApi()) {
                        throw new \RuntimeException('Unexpected QA reconnect session.');
                    }
                    parent::restartPersonal($api, $api->getSessionName(), $expectedSelf, $deadline, $activity, $assertOwnership);
                    $this->restarts++;
                    fwrite(STDERR, "QA automatic exclusive reconnect verified fresh IPC startup and identity.\n");
                }

                public function makePersonal(array $config, string $session): API
                {
                    if ($session !== $this->allowed) {
                        throw new \RuntimeException('Unexpected personal QA session.');
                    }

                    return $this->api;
                }
            };
            $this->app->instance(PersonalTelegramSessionClient::class, new MadelineProtoPersonalTelegramSessionClient($factory));
            $this->app->forgetInstance(PersonalTelegramRuntimeManager::class);
            $this->app->forgetInstance(TelegramQueueConsumer::class);

            $part = PipelinedUploadSpool::PART_BYTES;
            $plaintext = random_bytes($part + 17 - 80);
            $salt = random_bytes(32);
            $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
            $key = hash_hkdf('sha256', random_bytes(32), 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", $salt);
            $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 12), $tag, $header.pack('N', 0));
            $this->assertIsString($encrypted);
            $bytes = $header.$encrypted.$tag;
            $this->assertSame($part + 17, strlen($bytes));
            $ingress = app(ManageResumableUpload::class);
            $upload = $ingress->create($owner, new CreateResumableUploadData(
                strlen($bytes), $connection->id, null, (string) Str::uuid(), '', base64_encode($header), hash('sha256', $bytes),
            ));
            $ingress->append($owner, $upload->id, 0, substr($bytes, 0, $part));
            $worker = app(TelegramQueueConsumer::class);
            $started = hrtime(true);
            if ($interrupt) {
                $session->armPersonalFault();
            }
            $deadline = new TimeoutCancellation(480);
            $restarted = false;
            $pendingId = null;
            $pendingDigest = null;
            do {
                $worker->tick();
                while (! $worker->isDrained()) {
                    \Amp\delay(0.1, cancellation: $deadline);
                }
                $upload->refresh();
                if ($upload->telegram_acked_bytes === $part || $upload->telegram_state === 'failed' || ! $interrupt) {
                    break;
                }
                if ($upload->telegram_state === 'retrying' && ! $restarted) {
                    $this->assertContains($upload->telegram_error, ['timeout', 'network']);
                    $this->assertTrue($session->interruptionObserved());
                    $pendingId = $upload->telegram_file_id;
                    $pendingDigest = $upload->telegram_pending_digest;
                    $this->assertIsInt($pendingId);
                    $this->assertSame(hash('sha256', substr($bytes, 0, $part)), $pendingDigest);
                    $this->assertSame(0, $upload->telegram_acked_bytes);
                    $this->assertSame($part, $upload->offset);
                    $this->assertNull($upload->telegram_lease_token);
                    $restarted = true;
                    fwrite(STDERR, "QA durable retry checkpoint; awaiting automatic reconnect.\n");
                }
                \Amp\delay(1, cancellation: $deadline);
            } while (true);
            $this->assertSame($part, $upload->telegram_acked_bytes, $upload->telegram_error ?? 'Part not acknowledged.');
            if ($interrupt) {
                $session->confirmPersonalRecovery();
                $this->assertTrue($session->interruptionObserved());
                $this->assertTrue($session->interruptionRecovered());
                if ($restarted) {
                    $this->assertSame($pendingId, $upload->telegram_file_id);
                    $this->assertSame([$pendingDigest], $upload->telegram_part_digests);
                    $this->assertSame(1, $upload->telegram_generation);
                    $this->assertSame(1, $factory->restarts);
                }
            }
            $this->assertSame('receiving', $upload->state);
            $this->assertSame($part, $upload->offset);
            $id = $upload->telegram_file_id;
            $this->assertIsInt($id);
            $this->assertLessThan(0, $upload->telegram_dc);
            fwrite(STDERR, 'QA worker first real ACK before final ingress, seconds='.round((hrtime(true) - $started) / 1e9, 2).PHP_EOL);

            // Recreate coordinator/consumer; its next part is determined
            // solely by the persisted checkpoint, not process-local state.
            $this->app->forgetInstance(TelegramQueueConsumer::class);
            $ingress->append($owner, $upload->id, $part, substr($bytes, $part));
            $worker = app(TelegramQueueConsumer::class);
            $worker->tick();
            $deadline = new TimeoutCancellation(210);
            while (! $worker->isDrained()) {
                \Amp\delay(0.1, cancellation: $deadline);
            }
            $upload->refresh();
            $this->assertSame('parts_ready', $upload->telegram_state, $upload->telegram_error ?? 'Part not acknowledged.');
            $this->assertSame($id, $upload->telegram_file_id);
            $this->assertSame(strlen($bytes), $upload->telegram_acked_bytes);
            $this->assertSame([hash('sha256', substr($bytes, 0, $part)), hash('sha256', substr($bytes, $part))], $upload->telegram_part_digests);

            // The real transport is wrapped only at the RPC response boundary.
            // Write a durable external cleanup journal before any possible send.
            $record = ['personal_qa' => true, 'native_pipeline_qa' => true, 'account_id' => $self,
                'name' => $upload->filename, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                'random_id' => null, 'message_id' => null, 'marker' => 'RoxiFile transfer: '.$upload->id];
            $handle = fopen($journal, 'x');
            if ($handle === false) {
                throw new \RuntimeException('QA journal already exists.');
            }
            chmod($journal, 0600);
            $encoded = json_encode($record, JSON_THROW_ON_ERROR);
            $this->assertSame(strlen($encoded), fwrite($handle, $encoded));
            $this->assertTrue(fflush($handle) && fsync($handle));
            fclose($handle);
            $transport = new class(app(RoxiRuntime::class), app(PersonalTelegramRuntimeManager::class), $journal) extends MadelineProtoPartTransport
            {
                public array $calls = [];

                public function __construct(RoxiRuntime $runtime, PersonalTelegramRuntimeManager $personal, private readonly string $journal)
                {
                    parent::__construct($runtime, $personal);
                }

                public function publication(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
                {
                    return parent::publication($connection, function ($self, $dc, $route, $rpc) use ($operation) {
                        return $operation($self, $dc, $route, function ($method, $args, $target) use ($rpc) {
                            $this->calls[] = $method;
                            if ($method !== 'messages.sendMedia') {
                                $response = $rpc($method, $args, $target);
                                if (in_array($method, ['messages.search', 'messages.getHistory'], true)) {
                                    $row = ResumableUpload::query()->sole();
                                    $messages = $response['messages'] ?? [];
                                    $exact = array_values(array_filter($messages, fn ($m) => ($m['message'] ?? null) === 'RoxiFile transfer: '.$row->id));
                                    fwrite(STDERR, 'QA '.$method.' results='.count($messages).', exact marker='.count($exact).', outgoing='.count(array_filter($exact, fn ($m) => ($m['out'] ?? false) === true)).PHP_EOL);
                                }

                                return $response;
                            }
                            $row = ResumableUpload::query()->sole();
                            if ($row->publication_started_at === null || $row->publication_random_id !== $args['random_id']) {
                                throw new \RuntimeException('Unsafe live publication.');
                            }
                            $record = json_decode(file_get_contents($this->journal), true, flags: JSON_THROW_ON_ERROR);
                            $record['random_id'] = $args['random_id'];
                            $record['document_id'] = $row->publication_document_id;
                            $this->saveJournal($record);
                            $response = $rpc($method, $args, $target);
                            // Capture a cleanup hint externally, never expose it
                            // to the application or its reconciliation state.
                            $ids = [];
                            foreach ($response['updates'] ?? [] as $update) {
                                if (($update['_'] ?? null) === 'updateMessageID' && ($update['random_id'] ?? null) === $args['random_id']) {
                                    $ids[] = $update['id'];
                                }
                            }
                            if (($response['_'] ?? null) === 'updateShortSentMessage') {
                                $ids[] = $response['id'];
                            }
                            if (count(array_unique($ids)) === 1 && is_int($ids[0]) && $ids[0] > 0) {
                                $record['message_id'] = $ids[0];
                                $this->saveJournal($record);
                            }
                            fwrite(STDERR, "QA real sendMedia response received; simulating lost application response.\n");
                            throw new TimeoutException('QA discarded real publication response.');
                        });
                    }, $deadline);
                }

                private function saveJournal(array $record): void
                {
                    $temporary = tempnam(dirname($this->journal), 'journal-');
                    $handle = fopen($temporary, 'wb');
                    chmod($temporary, 0600);
                    $encoded = json_encode($record, JSON_THROW_ON_ERROR);
                    if (fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle) || ! fsync($handle)) {
                        fclose($handle);
                        throw new \RuntimeException('QA write-ahead journal failed.');
                    }
                    fclose($handle);
                    if (! rename($temporary, $this->journal)) {
                        throw new \RuntimeException('QA journal replacement failed.');
                    }
                    $dir = fopen(dirname($this->journal), 'r');
                    if (! fsync($dir)) {
                        fclose($dir);
                        throw new \RuntimeException('QA journal directory sync failed.');
                    }
                    fclose($dir);
                }
            };
            $this->app->instance(MadelineProtoPartTransport::class, $transport);
            config(['resumable-upload.publication_enabled' => true]);
            $action = app(ForwardResumableUploadPart::class);
            $claim = $action->claim();
            $this->assertTrue($claim['publication']);
            $action->forward($claim);
            $upload->refresh();
            $this->assertSame('reconciling', $upload->telegram_state, $upload->telegram_error ?? '');
            $this->assertNotNull($upload->publication_started_at);
            $this->assertDatabaseCount('files', 0);
            $this->assertSame(['messages.uploadMedia', 'messages.sendMedia'], $transport->calls);
            $random = $upload->publication_random_id;
            $session->restartPipelineIpc();
            fwrite(STDERR, "QA dedicated IPC restarted; reconciling without resend.\n");
            $action = app(ForwardResumableUploadPart::class);
            $until = hrtime(true) + 360_000_000_000;
            do {
                $claim = $action->claim();
                if ($claim !== null) {
                    $action->forward($claim);
                }
                $upload->refresh();
                if (in_array($upload->telegram_state, ['published', 'needs_review', 'failed'], true)) {
                    break;
                }
                \Amp\delay(1);
            } while (hrtime(true) < $until);
            $this->assertSame('published', $upload->telegram_state, $upload->telegram_error ?? '');
            $this->assertSame($random, $upload->publication_random_id);
            $this->assertSame(1, count(array_filter($transport->calls, fn ($method) => $method === 'messages.sendMedia')));
            $this->assertContains('messages.search', $transport->calls);
            $this->assertDatabaseCount('files', 1);
            $this->assertDatabaseCount('file_operations', 1);
            $this->assertNull($action->claim());
            $file = File::query()->sole();
            $this->assertSame($upload->id, $file->uuid);
            $this->assertSame($upload->publication_message_id, $file->telegram_message_id);
            $record = json_decode(file_get_contents($journal), true, flags: JSON_THROW_ON_ERROR);
            $record['message_id'] = $file->telegram_message_id;
            $this->writePersonalJournal($journal, $record);
            $this->assertPersonalMessage($session, $record);
            $message = $api->messages->getMessages(id: [$file->telegram_message_id])['messages'][0];
            $this->assertSame($record['marker'], $message['message']);
            $this->assertSame($record['document_id'], $message['media']['document']['id']);
            $history = $api->messages->getHistory(peer: ['_' => 'inputPeerSelf'], limit: 100);
            $matches = array_filter($history['messages'] ?? [], fn ($m) => ($m['message'] ?? null) === $record['marker']);
            $this->assertCount(1, $matches);
            $session->download($message['media'], storage_path('worker-publication-result'));
            $downloaded = file_get_contents(storage_path('worker-publication-result'));
            $this->assertSame($bytes, $downloaded);
            $this->assertSame($plaintext, openssl_decrypt(substr($downloaded, 64, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 12), substr($downloaded, -16), $header.pack('N', 0)));
            $this->artisan('files:cleanup-resumable-uploads')->assertSuccessful();
            $this->assertSame('cleaned', $ingress->head($owner, $upload->id)->state);
            $this->assertDirectoryDoesNotExist(Storage::disk('local')->path('tus-spool/'.$upload->id));
            $ingress->terminate($owner, $upload->id);
            $this->assertDatabaseCount('resumable_uploads', 0);
            $this->assertDatabaseCount('files', 1);
            if ($interrupt) {
                // Publication response was deliberately lost. Preserve the
                // durable uncertainty marker even after successful reconciliation.
                $this->assertSame("active\n", file_get_contents($sessionName.'.roxi-activity'));
            }
            fwrite(STDERR, "QA real publication reconciled once; exact ciphertext, decrypted plaintext and spool cleanup verified.\n");
        } finally {
            try {
                if ($record !== null && is_file($journal)) {
                    $record = json_decode(file_get_contents($journal), true, flags: JSON_THROW_ON_ERROR);
                    if ($upload !== null && $upload->fresh()?->publication_started_at === null && $record['random_id'] === null) {
                        unlink($journal);
                    } elseif (is_int($record['message_id'] ?? null) && $record['message_id'] > 0) {
                        $api = $session->personalApi();
                        $this->assertPersonalMessage($session, $record);
                        $message = $api->messages->getMessages(id: [$record['message_id']])['messages'][0];
                        $this->assertSame($record['marker'], $message['message']);
                        $this->assertSame($record['document_id'], $message['media']['document']['id']);
                        $api->messages->deleteMessages(id: [$record['message_id']], revoke: false, floodWaitLimit: 5);
                        $this->assertPersonalMessageDeleted($api, $record['message_id'], $record['account_id']);
                        unlink($journal);
                        fwrite(STDERR, "QA exact remote fixture deletion verified.\n");
                    } else {
                        fwrite(STDERR, "Uncertain QA publication; private journal retained for review.\n");
                    }
                }
            } finally {
                try {
                    $session->restoreTransport();
                } finally {
                    RoxiEventHandler::$lock = $previousLock;
                    $lock?->release();
                }
            }
        }
    }

    public function test_personal_ipc_roundtrip_recovers_a_real_tcp_interruption(): void
    {
        if (getenv('ROXI_QA_PERSONAL') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live') {
            $this->markTestSkipped('Explicit disposable-account personal QA fixture required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        $direction = getenv('ROXI_QA_INTERRUPT_DIRECTION');
        if (! is_string($state) || ! in_array($direction, ['upload', 'download'], true) || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated personal QA session missing or prior cleanup unresolved.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['telegram.worker.max_attempts' => 3, 'telegram.worker.transfer_attempt_timeout_seconds' => 75]);
        Queue::fake([TelegramOperationJob::class]);
        $session = new QaMtprotoSession($state);
        $journal = $state.'/pending.json';
        $upload = null;
        $client = null;
        $sessionName = null;
        $record = null;
        $journalOwned = false;
        try {
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, interruptDirection: $direction);
            $api = $session->personalApi();
            $accountId = (int) $api->getSelf()['id'];
            $owner = User::factory()->create();
            $account = TelegramAccount::factory()->forUser($owner)->create(['status' => TelegramAccountStatus::Connected]);
            $connection = TelegramConnection::factory()->connected()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id,
                'method' => TelegramMethod::Personal, 'chat_id' => null, 'encryption_mode' => 'contents_and_metadata',
            ]);
            // Only replace the factory's persistence/bootstrap boundary: use the
            // already verified dedicated Memory session, never production PostgreSQL.
            $sessionName = app(PersonalTelegramRuntimeManager::class)->sessionNameFor($account);
            $factory = new class($api, $sessionName) extends MadelineProtoFactory
            {
                public function __construct(private readonly API $api, private readonly string $allowed) {}

                public function makePersonal(array $config, string $session): API
                {
                    if ($session !== $this->allowed) {
                        throw new \RuntimeException('Unexpected personal QA session.');
                    }

                    return $this->api;
                }
            };
            $client = new MadelineProtoPersonalTelegramSessionClient($factory);
            $this->app->instance(PersonalTelegramSessionClient::class, $client);
            $this->app->forgetInstance(PersonalTelegramRuntimeManager::class);
            $this->app->forgetInstance(StorageManager::class);

            $name = (string) Str::uuid();
            $plaintext = random_bytes(1048593);
            $salt = random_bytes(32);
            $header = 'ROXIF001'.$salt.pack('JJNN', strlen($plaintext), $connection->id, 1048576, 0);
            $key = hash_hkdf('sha256', random_bytes(32), 32, "roxifile:vault:1:{$owner->id}:{$connection->id}:contents:1", $salt);
            $bytes = $header;
            foreach (str_split($plaintext, 1048576) as $index => $chunk) {
                $ciphertext = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, str_repeat("\0", 8).pack('N', $index), $tag, $header.pack('N', $index));
                $this->assertIsString($ciphertext);
                $bytes .= $ciphertext.$tag;
            }
            $file = File::factory()->create([
                'user_id' => $owner->id, 'telegram_account_id' => $account->id, 'telegram_connection_id' => $connection->id,
                'name' => $name, 'original_name' => $name, 'extension' => null, 'mime_type' => 'application/octet-stream',
                'file_type' => FileType::Other, 'size' => strlen($bytes), 'checksum' => hash('sha256', $bytes),
                'encryption_header' => base64_encode($header),
            ]);
            $path = 'telegram-upload/'.$name;
            Storage::disk('local')->put($path, $bytes);
            $operationAttributes = [
                'user_id' => $owner->id, 'file_id' => $file->id,
                'telegram_account_id' => $account->id, 'telegram_connection_id' => $connection->id,
                'reserved_temp_bytes' => $file->size,
            ];
            $randomId = random_int(1, PHP_INT_MAX);
            $upload = FileOperation::factory()->create([...$operationAttributes, 'operation' => FileOperationType::Upload, 'metadata' => [
                'temp_path' => $path, 'upload_source' => 'staged', 'random_id' => $randomId,
            ]]);

            // Write-ahead record before any possible publication. A crash or
            // ambiguous send blocks future QA; never guess an ID for cleanup.
            $record = ['personal_qa' => true, 'account_id' => $accountId, 'name' => $name, 'size' => strlen($bytes), 'sha256' => $file->checksum, 'random_id' => $randomId, 'message_id' => null];
            $handle = fopen($journal, 'x');
            if ($handle === false) {
                throw new \RuntimeException('Personal QA journal already exists.');
            }
            $journalOwned = true;
            try {
                chmod($journal, 0600);
                $encoded = json_encode($record, JSON_THROW_ON_ERROR);
                $this->assertSame(strlen($encoded), fwrite($handle, $encoded));
                fflush($handle);
            } finally {
                fclose($handle);
            }

            if ($direction === 'upload') {
                $session->armPersonalFault();
            }
            (new TelegramOperationJob($upload->id))->handle(app(TelegramOperationProcessor::class));
            $this->driveEligibleRetries($upload);
            $this->assertSame(FileOperationStatus::Completed, $upload->fresh()->status, $upload->fresh()->error ?? '');
            $file->refresh();
            $this->assertSame($randomId, $upload->fresh()->metadata['random_id']);
            $this->assertSame(0, $upload->fresh()->reserved_temp_bytes);
            Storage::disk('local')->assertMissing($path);
            $this->assertGreaterThan(0, $file->telegram_message_id);
            $record['message_id'] = $file->telegram_message_id;
            $this->writePersonalJournal($journal, $record);
            $this->assertPersonalMessage($session, $record);
            if ($direction === 'upload') {
                $session->confirmPersonalRecovery();
            }

            if ($direction === 'download') {
                $session->armPersonalFault();
            }
            $download = FileOperation::factory()->create([...$operationAttributes, 'operation' => FileOperationType::Download]);
            (new TelegramOperationJob($download->id))->handle(app(TelegramOperationProcessor::class));
            $this->driveEligibleRetries($download);
            $download->refresh();
            $this->assertSame(FileOperationStatus::Completed, $download->status, $download->error ?? '');
            $received = Storage::disk('local')->get($download->metadata['downloaded_path']);
            $this->assertSame(hash('sha256', $bytes), hash('sha256', $received));
            $this->assertSame($bytes, $received);
            Storage::disk('local')->delete($download->metadata['downloaded_path']);
            if ($direction === 'download') {
                $session->confirmPersonalRecovery();
            }
            fwrite(STDERR, "Personal QA upload and download completed with matching SHA-256.\n");
        } finally {
            try {
                if ($journalOwned && $record !== null && is_file($journal) && $upload !== null) {
                    $upload->refresh();
                    $id = $upload->metadata['upload_result']['message_id'] ?? null;
                    if (is_int($id) && $id > 0) {
                        $record['message_id'] = $id;
                        $this->writePersonalJournal($journal, $record);
                        $this->assertPersonalMessage($session, $record);
                        $client->delete($sessionName, $id);
                        $this->assertPersonalMessageDeleted($session->personalApi(), $id, $record['account_id']);
                        $this->assertFalse($client->exists($sessionName, $id));
                        unlink($journal);
                        fwrite(STDERR, "Personal QA remote fixture deletion verified.\n");
                    } elseif (empty($upload->metadata['send_started_at'])) {
                        unlink($journal);
                    } else {
                        throw new \RuntimeException('Unknown personal QA send outcome; private recovery journal retained.');
                    }
                }
            } finally {
                $session->restoreTransport();
            }
        }
    }

    public function test_personal_qa_cleanup_removes_only_the_confirmed_journal_message(): void
    {
        if (getenv('ROXI_QA_PERSONAL') !== 'cleanup' || getenv('ROXI_QA_TRANSPORT') !== 'live') {
            $this->markTestSkipped('Explicit personal QA recovery required.');
        }

        $state = getenv('ROXI_QA_SESSION_ROOT');
        $session = new QaMtprotoSession($state);
        $journal = $state.'/pending.json';
        if (! is_file($journal) || is_link($journal) || (fileperms($journal) & 0777) !== 0600 || fileowner($journal) !== posix_geteuid()) {
            throw new \RuntimeException('Private personal QA journal required.');
        }
        $record = json_decode(file_get_contents($journal), true, flags: JSON_THROW_ON_ERROR);
        $processPublication = ($record['native_pipeline_qa'] ?? false) === true
            && ($record['name'] ?? null) === 'opaque-'.str_repeat('a', 32)
            && ($record['size'] ?? null) === 1048689
            && is_int($record['random_id'] ?? null) && $record['random_id'] !== 0
            && is_int($record['document_id'] ?? null) && $record['document_id'] !== 0
            && preg_match('/^RoxiFile transfer: [a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $record['marker'] ?? '');
        if (($record['personal_qa'] ?? false) !== true || ! is_int($record['account_id'] ?? null)
            || ! is_int($record['message_id'] ?? null) || $record['message_id'] < 1
            || (! $processPublication && ! preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $record['name'] ?? ''))
            || ! is_int($record['size'] ?? null) || (! in_array($record['size'], [1048689, 524305], true) || ($record['size'] === 524305 && ($record['native_pipeline_qa'] ?? false) !== true))
            || ! preg_match('/^[a-f0-9]{64}$/D', $record['sha256'] ?? '')) {
            throw new \RuntimeException('Unknown or invalid personal QA journal; manual review required.');
        }
        $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null);
        $api = $session->personalApi();
        $this->assertSame($record['account_id'], $api->getSelf()['id']);
        $id = $record['message_id'];
        if (! $this->personalMessageAbsent($api, $id, $record['account_id'])) {
            $this->assertPersonalMessage($session, $record);
            if (($record['native_pipeline_qa'] ?? false) === true) {
                $message = $api->messages->getMessages(id: [$id])['messages'][0];
                $this->assertSame($record['marker'], $message['message']);
                $this->assertSame($record['document_id'], $message['media']['document']['id']);
                // Never delete a journalled native publication solely on a name or message ID.
                $download = storage_path('qa-cleanup-'.bin2hex(random_bytes(12)));
                try {
                    $session->download($message['media'], $download);
                    $this->assertSame($record['sha256'], hash_file('sha256', $download));
                } finally {
                    if (is_file($download)) {
                        unlink($download);
                    }
                }
            }
            $result = $api->messages->deleteMessages(id: [$id], revoke: false, floodWaitLimit: 5);
            $this->assertSame('messages.affectedMessages', $result['_'] ?? null);
            fwrite(STDERR, 'Personal QA local-delete acknowledgement; pts_count='.(int) ($result['pts_count'] ?? -1)."\n");
        }
        $this->assertPersonalMessageDeleted($api, $id, $record['account_id']);
        $this->assertTrue(unlink($journal));
        fwrite(STDERR, "Personal QA remote fixture deletion verified.\n");
    }

    private function personalMessageAbsent(API $api, int $id, int $accountId): bool
    {
        $result = $api->messages->getMessages(id: [$id], floodWaitLimit: 5);
        $messages = $result['messages'] ?? null;
        if (! is_array($messages) || count($messages) !== 1 || ($messages[0]['id'] ?? null) !== $id) {
            throw new \RuntimeException('Personal QA message lookup did not explicitly confirm its identity.');
        }

        $message = $messages[0];
        if (($message['_'] ?? null) === 'messageEmpty') {
            return true;
        }

        // Telegram may replace a deleted Saved Messages document with a
        // history-clear service marker, rather than a messageEmpty result.
        $peer = $message['peer_id'] ?? null;
        $peer = is_array($peer) ? ($peer['user_id'] ?? null) : $peer;

        return $peer === $accountId && ($message['_'] ?? null) === 'messageService'
            && ($message['action']['_'] ?? null) === 'messageActionHistoryClear'
            && empty($message['media']) && empty($message['message']);
    }

    private function assertPersonalMessageDeleted(API $api, int $id, int $accountId): void
    {
        $absent = false;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $absent = $this->personalMessageAbsent($api, $id, $accountId);
            if ($absent) {
                break;
            }
            \Amp\delay(1);
        }
        $this->assertTrue($absent, 'Personal QA remote deletion not confirmed; recovery journal retained.');
    }

    private function writePersonalJournal(string $journal, array $record): void
    {
        $encoded = json_encode($record, JSON_THROW_ON_ERROR);
        $temporary = tempnam(dirname($journal), 'journal-');
        if ($temporary === false) {
            throw new \RuntimeException('Could not write personal QA recovery journal.');
        }
        try {
            chmod($temporary, 0600);
            $this->assertSame(strlen($encoded), file_put_contents($temporary, $encoded));
            $this->assertTrue(rename($temporary, $journal));
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function assertPersonalMessage(QaMtprotoSession $session, array $record): void
    {
        $result = $session->personalApi()->messages->getMessages(id: [$record['message_id']]);
        $message = $result['messages'][0] ?? [];
        $peer = $message['peer_id'] ?? null;
        $peer = is_array($peer) ? ($peer['user_id'] ?? null) : $peer;
        $document = $message['media']['document'] ?? [];
        $names = array_values(array_filter($document['attributes'] ?? [], fn (array $attr): bool => ($attr['_'] ?? '') === 'documentAttributeFilename'));
        $this->assertSame($record['message_id'], $message['id'] ?? null);
        $this->assertSame($record['account_id'], $peer);
        $this->assertCount(1, $names);
        $this->assertSame($record['name'], $names[0]['file_name'] ?? null);
        $this->assertSame($record['size'], $document['size'] ?? null);
        $this->assertSame('application/octet-stream', $document['mime_type'] ?? null);
    }

    private function runBrowserScenario(array $chats, QaMtprotoRuntime $runtime, ?QaMtprotoSession $session, int $plaintextSize, bool $exerciseFaults, bool $allowReupload, bool $syntheticReupload, bool $syntheticStagedRetry): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $users = compact('sender', 'recipient');
        $connections = [];
        $identities = [];
        $sessions = [];
        foreach ($users as $role => $user) {
            $connections[$role] = TelegramConnection::factory()->group()->create([
                'user_id' => $user->id, 'method' => 'invite', 'chat_username' => null,
                'chat_id' => $chats[$role], 'chat_type' => 'channel',
            ]);
            $identities[$role] = [...app(OfflineScope::class)->forUser($user), 'userId' => $user->id, 'connectionId' => $connections[$role]->id];
            $sessions[$role] = Str::random(40);
        }
        $this->authenticate($sender, $identities['sender']['account'], $sessions['sender']);
        $this->getJson('/encrypted-grants')->assertNotFound();
        config(['encrypted-sharing.test_candidate' => true, 'telegram.contents_encryption_enabled' => true]);
        RequireEncryptedGrantCandidate::enforce();
        $process = proc_open(['node', base_path('tests/Live/encrypted-sharing-browser.mjs')], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/qa-browser.log'), 'w'],
        ], $pipes, base_path(), [
            'PATH' => getenv('PATH'), 'HOME' => getenv('HOME'), 'TMPDIR' => getenv('TMPDIR'),
            'ROXI_SHARING_QA_ROOT' => base_path(), 'CHROME_BIN' => getenv('CHROME_BIN'),
        ]);
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 120);
        $finished = false;
        $expiryGrantId = null;
        $expiryChecked = false;
        $failedDownloadChecked = false;
        $replayChecked = false;
        $failedUploadId = null;
        $failedFileId = null;
        $failedChecksum = null;
        $retryDenied = false;
        try {
            $this->send($pipes[0], ['identities' => $identities, 'live' => $session !== null, 'plaintextSize' => $plaintextSize, 'exerciseFaults' => $exerciseFaults, 'allowReupload' => $allowReupload]);
            for ($step = 0; $step < 200; $step++) {
                $line = fgets($pipes[1], 8 * 1024 * 1024);
                $this->assertNotFalse($line, 'Browser harness exited or timed out.');
                $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($message['type'] ?? null) === 'done') {
                    $this->assertSame(true, $message['passed'] ?? false, $message['error'] ?? 'Browser checks failed.');
                    $finished = true;
                    break;
                }
                $this->assertSame('request', $message['type'] ?? null);
                $role = $message['role'] ?? '';
                $this->assertArrayHasKey($role, $users);
                $this->assertSame($identities[$role]['account'], $message['scope'] ?? null);
                $method = $message['method'] ?? '';
                $path = $message['path'] ?? '';
                $this->assertContains($method, ['GET', 'POST', 'PUT', 'DELETE']);
                $this->assertMatchesRegularExpression('~^/(?:file-operations/\d+/retry|settings/sharing-devices/(?:challenge|confirm)|settings/trusted-recipients/(?:card|status)|telegram/connections/\d+/encryption|files/upload|files/\d+/(?:prepare-download|download)(?:\?operation_id=\d+)?|encrypted-grants(?:/source/\d+|/destinations|/library-copy|/received(?:\?page=\d+)?|/[a-f0-9-]{36}(?:/(?:challenge|access)/(?:prepare|status|key|download))?)?)$~D', $path);
                $this->authenticate($users[$role], $identities[$role]['account'], $sessions[$role]);
                // Advance only the isolated Laravel clock after a genuine
                // challenge was issued for the second, short-lived grant.
                $expireNow = $exerciseFaults && $expiryGrantId !== null
                    && $path === '/encrypted-grants/'.$expiryGrantId.'/access/key';
                if ($expireNow) {
                    $expires = DB::table('encrypted_file_grants')->where('id', $expiryGrantId)->value('expires_at');
                    $this->travelTo(Carbon::parse($expires)->addSecond());
                    // Password confirmation is not the reason for denial.
                    $this->authenticate($users[$role], $identities[$role]['account'], $sessions[$role]);
                    $this->assertDatabaseHas('encrypted_grant_challenges', ['id' => $message['body']['challenge_id']]);
                    $this->assertTrue(now()->lt(Carbon::parse(DB::table('encrypted_grant_challenges')->where('id', $message['body']['challenge_id'])->value('expires_at'))));
                }
                if (preg_match('~^/file-operations/(\d+)/retry$~D', $path, $retryMatch)) {
                    $this->assertTrue($allowReupload);
                    $this->assertSame('sender', $role);
                    $this->assertSame('POST', $method);
                    $this->assertSame($failedUploadId, (int) $retryMatch[1]);
                }
                $body = $message['body'] ?? [];
                if (isset($body['file'])) {
                    $bytes = base64_decode($body['file']['bytes'], true);
                    $this->assertIsString($bytes);
                    $this->assertLessThanOrEqual(QaMtprotoRuntime::MAX_FIXTURE_BYTES, strlen($bytes));
                    $body['file'] = UploadedFile::fake()->createWithContent($body['file']['name'], $bytes);
                    $response = $this->post($path, $body, ['Accept' => 'application/json']);
                } else {
                    $response = $this->json($method, $path, $body);
                }
                if ($expireNow) {
                    $response->assertNotFound();
                    $this->assertDatabaseHas('encrypted_file_grants', ['id' => $expiryGrantId, 'download_count' => 0]);
                    $this->assertDatabaseHas('encrypted_grant_challenges', ['id' => $body['challenge_id']]);
                    $expiryChecked = true;
                    $this->travelBack();
                }
                if ($exerciseFaults && $path === '/encrypted-grants' && $method === 'POST' && $response->baseResponse->isSuccessful() && DB::table('encrypted_file_grants')->count() === 2) {
                    $expiryGrantId = $response->json('id');
                    $this->assertIsString($expiryGrantId);
                }
                if ($response->getStatusCode() === 202 && ($session !== null || $syntheticStagedRetry)) {
                    $retryOperation = null;
                    if (in_array($path, ['/files/upload', '/encrypted-grants/library-copy'], true) || str_ends_with($path, '/prepare-download')) {
                        $retryOperation = FileOperation::query()->findOrFail($response->json('operation_id'));
                    } elseif (str_ends_with($path, '/access/prepare')) {
                        $grantId = explode('/', $path)[2];
                        $sourceId = DB::table('encrypted_file_grants')->where('id', $grantId)->value('file_id');
                        $retryOperation = FileOperation::query()->where('file_id', $sourceId)->where('operation', 'download')->latest('id')->firstOrFail();
                    }
                    if ($retryOperation !== null) {
                        $this->driveEligibleRetries($retryOperation);
                    }
                }
                if ($exerciseFaults && str_ends_with($path, '/access/prepare') && ! $failedDownloadChecked) {
                    $response->assertAccepted();
                    $failed = FileOperation::query()->where('operation', 'download')->latest('id')->firstOrFail();
                    $this->assertSame('failed', $failed->status->value);
                    $this->assertSame(0, $failed->reserved_temp_bytes);
                    $this->assertSame(1, $runtime->injectedFailures());
                    $this->assertEmpty(Storage::disk('local')->files('telegram-download'));
                    $this->assertSame(0, (int) DB::table('encrypted_file_grants')->value('download_count'));
                    $failedDownloadChecked = true;
                }
                if ($exerciseFaults && str_ends_with($path, '/access/download') && $response->getStatusCode() === 404) {
                    $this->assertDatabaseMissing('encrypted_grant_challenges', ['id' => $body['challenge_id']]);
                    $this->assertSame(0, (int) DB::table('encrypted_file_grants')->value('download_count'));
                    $replayChecked = true;
                }
                // Retry a stream only after a proven pre-send failure. The
                // upload bridge does not retain a source for operation retry.
                if (preg_match('~^/file-operations/(\d+)/retry$~D', $path, $retryMatch)) {
                    $this->assertTrue($allowReupload);
                    $this->assertSame('sender', $role);
                    $this->assertSame($failedUploadId, (int) $retryMatch[1]);
                    $response->assertUnprocessable();
                    $retryDenied = true;
                }
                if (in_array($path, ['/files/upload', '/encrypted-grants/library-copy'], true) && $response->getStatusCode() === 202) {
                    $operation = FileOperation::query()->findOrFail($response->json('operation_id'));
                    if ($allowReupload && $path === '/files/upload' && $failedUploadId === null && $operation->status->value === 'failed') {
                        $this->assertTrue($syntheticReupload || $session?->interruptionObserved(), 'No deliberate live cut observed; refusing retry of unrelated network failure.');
                        $this->assertSame('worker_bridge', $operation->metadata['upload_source']);
                        $this->assertEmpty($operation->metadata['send_started_at'] ?? null);
                        $this->assertEmpty($operation->metadata['upload_result'] ?? null);
                        $this->assertEmpty($operation->metadata['temp_path'] ?? null);
                        $this->assertSame(0, $operation->reserved_temp_bytes);
                        $this->assertSame('failed', $operation->file?->status->value);
                        $this->assertNull($operation->file?->telegram_message_id);
                        $this->assertDatabaseCount('files', 1);
                        $failedUploadId = $operation->id;
                        $failedFileId = $operation->file_id;
                        $failedChecksum = $operation->file->checksum;
                    } else {
                        $this->assertSame('completed', $operation->status->value, 'QA upload did not complete: '.($operation->error ?? 'no worker error recorded'));
                        $this->assertSame('uploaded', $operation->file?->status->value);
                        if ($path === '/files/upload' && $failedUploadId !== null) {
                            $this->assertTrue($retryDenied);
                            $this->assertNotSame($failedUploadId, $operation->id);
                            $this->assertNotSame($failedFileId, $operation->file_id);
                            $this->assertSame($failedChecksum, $operation->file->checksum);
                            $this->assertDatabaseCount('files', 2);
                            $this->assertSame(1, File::query()->where('status', 'uploaded')->count());
                        }
                    }
                }
                $base = $response->baseResponse;
                $content = match (true) {
                    $base instanceof BinaryFileResponse => file_get_contents($base->getFile()->getPathname()),
                    $base instanceof StreamedResponse => $response->streamedContent(),
                    default => $base->getContent(),
                };
                $this->send($pipes[0], [
                    'status' => $response->getStatusCode(), 'contentType' => $response->headers->get('Content-Type', 'application/json'),
                    'body' => base64_encode((string) $content),
                ]);
            }
            $this->assertTrue($finished, 'Browser did not finish within the request budget.');
        } finally {
            $this->travelBack();
            fclose($pipes[0]);
            fclose($pipes[1]);
            for ($attempt = 0; $attempt < 50 && proc_get_status($process)['running']; $attempt++) {
                usleep(100_000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }

        $this->assertDatabaseCount('sharing_devices', 2);
        $this->assertDatabaseCount('sharing_contact_cards', 2);
        $reuploaded = $failedUploadId !== null;
        $this->assertDatabaseCount('files', $reuploaded ? 3 : 2);
        $this->assertDatabaseCount('encrypted_file_grants', $exerciseFaults ? 2 : 1);
        $this->assertDatabaseHas('encrypted_file_grants', ['download_count' => 1, 'signed_envelope' => '']);
        $this->assertDatabaseCount('encrypted_grant_challenges', 0);
        $source = File::where('user_id', $sender->id)->where('status', 'uploaded')->sole();
        if ($reuploaded) {
            $this->assertTrue($retryDenied);
            $this->assertDatabaseHas('files', ['id' => $failedFileId, 'status' => 'failed', 'telegram_message_id' => null]);
            $this->assertDatabaseHas('file_operations', ['id' => $failedUploadId, 'status' => 'failed', 'reserved_temp_bytes' => 0]);
        }
        if ($syntheticReupload) {
            $this->assertTrue($reuploaded);
        }
        if ($syntheticStagedRetry) {
            $this->assertDatabaseHas('file_operations', ['file_id' => $source->id, 'operation' => 'upload', 'status' => 'completed', 'attempts' => 2, 'reserved_temp_bytes' => 0]);
            $this->assertDatabaseHas('file_operations', ['file_id' => $source->id, 'operation' => 'download', 'status' => 'failed', 'attempts' => 2, 'reserved_temp_bytes' => 0]);
            $this->assertEmpty(Storage::disk('local')->files('telegram-upload'));
        }
        $copy = File::where('user_id', $recipient->id)->firstOrFail();
        $this->assertSame('uploaded', $source->status->value);
        $this->assertSame('uploaded', $copy->status->value);
        $this->assertNotSame($source->checksum, $copy->checksum);
        $this->assertNotSame($source->encryption_header, $copy->encryption_header);
        $this->assertNotSame($source->original_name, $copy->original_name);
        foreach ([$source, $copy] as $file) {
            $this->assertSame('application/octet-stream', $file->mime_type);
            $this->assertNotNull($file->metadata['protected_metadata']);
            $this->assertSame($file->checksum, $runtime->downloadedDigest($file->telegram_chat_id));
            $this->assertStringNotContainsString('private-qa.txt', $file->original_name);
        }
        $this->assertSame(4, FileOperation::query()->where('status', 'completed')->count());
        $this->assertSame(($exerciseFaults ? 5 : 4) + (int) $reuploaded, FileOperation::query()->count());
        $this->assertSame(($exerciseFaults ? 1 : 0) + (int) $reuploaded, FileOperation::query()->where('status', 'failed')->count());
        $this->assertSame($exerciseFaults ? 1 : 0, $runtime->injectedFailures());
        if ($exerciseFaults) {
            $this->assertTrue($failedDownloadChecked);
            $this->assertTrue($replayChecked);
            $this->assertTrue($expiryChecked);
            $this->assertDatabaseHas('encrypted_file_grants', ['id' => $expiryGrantId, 'download_count' => 0, 'signed_envelope' => '']);
        }
        foreach ([$source, $copy] as $file) {
            $this->assertSame(64 + $plaintextSize + max(1, (int) ceil($plaintextSize / 1048576)) * 16, $file->size);
        }
        if (getenv('ROXI_QA_BRIDGE_CANCEL') === '1') {
            $this->assertLiveBridgeCancellation($copy, $runtime);
        } elseif (getenv('ROXI_QA_DIRECT_STREAM') === '1') {
            $this->assertLiveDirectStream($copy);
        }
        config(['encrypted-sharing.test_candidate' => false]);
        $this->getJson('/encrypted-grants')->assertNotFound();
    }

    public function test_live_bridge_cancellation_fixture(): void
    {
        if (getenv('ROXI_QA_BRIDGE_CANCEL') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'live') {
            $this->markTestSkipped('Dedicated live bridge fixture required.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || file_exists($state.'/pending.json')) {
            throw new \RuntimeException('Dedicated QA session or cleanup required.');
        }
        $session = new QaMtprotoSession($state);
        $runtime = null;
        try {
            // One synthetic encrypted block plus header/tag, spanning two
            // transport verification blocks; no second publication is needed.
            $plainSize = 524288;
            $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: $plainSize + 80);
            $chats = $session->destinations();
            Storage::disk('local')->makeDirectory('telegram-download');
            $runtime = new QaMtprotoRuntime($session, $chats, $state.'/pending.json', realpath(Storage::disk('local')->path('telegram-download')));
            $this->app->instance(RoxiRuntime::class, $runtime);
            $owner = User::factory()->create();
            $connection = TelegramConnection::factory()->group()->create([
                'user_id' => $owner->id, 'method' => 'invite', 'chat_username' => null,
                'chat_id' => $chats['sender'], 'chat_type' => 'channel',
            ]);
            $name = (string) Str::uuid();
            $header = 'ROXIF001'.random_bytes(32).pack('JJNN', $plainSize, $connection->id, 1048576, 0);
            $cipher = openssl_encrypt(str_repeat('R', $plainSize), 'aes-256-gcm', random_bytes(32), OPENSSL_RAW_DATA, random_bytes(12), $tag, $header);
            $this->assertIsString($cipher);
            $bytes = $header.$cipher.$tag;
            $size = strlen($bytes);
            $this->assertSame($plainSize + 80, $size);
            $uploaded = $runtime->uploadFromCallable(static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
                $size, 'application/octet-stream', $name, static fn () => null, false);
            $result = $runtime->methodCallAsyncRead('messages.sendMedia', [
                'peer' => $chats['sender'],
                'media' => ['_' => 'inputMediaUploadedDocument', 'file' => $uploaded, 'mime_type' => 'application/octet-stream',
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $name]]],
                'random_id' => random_int(1, PHP_INT_MAX), 'message' => 'QA', 'entities' => [],
            ]);
            $file = File::factory()->uploaded()->create([
                'user_id' => $owner->id, 'telegram_connection_id' => $connection->id, 'telegram_account_id' => $connection->telegram_account_id,
                'telegram_chat_id' => $chats['sender'], 'telegram_message_id' => $result['id'], 'name' => $name,
                'mime_type' => 'application/octet-stream', 'size' => $size, 'checksum' => hash('sha256', $bytes),
                'encryption_header' => base64_encode($header),
            ]);
            $integrity = app(PreparedDownloadIntegrity::class);
            FileOperation::factory()->create([
                'user_id' => $owner->id, 'file_id' => $file->id, 'operation' => 'upload', 'status' => 'completed',
                'metadata' => ['integrity_manifest' => $integrity->fromUploadedBlocks($file, array_map(
                    static fn (string $block): string => hash('sha256', $block), str_split($bytes, PreparedDownloadIntegrity::BLOCK_BYTES),
                ))],
                'reserved_temp_bytes' => 0,
            ]);
            $this->assertLiveBridgeCancellation($file, $runtime, $bytes);
        } finally {
            try {
                $runtime?->cleanup();
            } finally {
                $session->restoreTransport();
            }
        }
    }

    private function assertLiveBridgeCancellation(File $file, QaMtprotoRuntime $runtime, ?string $expected = null): void
    {
        if ($expected === null) {
            $operation = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')
                ->where('status', 'completed')->sole();
            $expected = Storage::disk('local')->get($operation->metadata['downloaded_path']);
        }
        $this->assertSame($file->checksum, hash('sha256', $expected));
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $old = config('telegram.worker.upload_bridge_address');
        config(['telegram.worker.upload_bridge_address' => $address]);
        $server = app(TelegramUploadStreamServer::class);
        $server->start();
        $headers = function (?string $range = null) use ($file, $address): string {
            $expires = time() + 55;
            $token = TelegramDownloadStreamToken::create($file->id, $file->user_id, $expires);

            return "GET /files/{$file->id}/content HTTP/1.1\r\nHost: {$address}\r\nConnection: close\r\nX-Roxi-Download-User: {$file->user_id}\r\nX-Roxi-Download-Expires: {$expires}\r\nX-Roxi-Download-Capability: {$token}\r\n".($range === null ? '' : "Range: {$range}\r\n")."\r\n";
        };
        try {
            $socket = \Amp\Socket\connect($address);
            try {
                $socket->write($headers());
                $received = '';
                $deadline = new TimeoutCancellation(90);
                while (! str_contains($received, "\r\n\r\n") || strlen(explode("\r\n\r\n", $received, 2)[1]) < 32) {
                    $chunk = $socket->read($deadline);
                    $this->assertNotNull($chunk);
                    $received .= $chunk;
                }
                [$head, $bytes] = explode("\r\n\r\n", $received, 2);
                $this->assertStringStartsWith('HTTP/1.1 200', $head);
                $this->assertSame(substr($expected, 0, strlen($bytes)), $bytes);
                $this->assertLessThan($file->size, strlen($bytes));
            } finally {
                $socket->close();
            }
            $deadline = microtime(true) + 25;
            while ($runtime->streamSettlements === [] && microtime(true) < $deadline) {
                \Amp\delay(0.1);
            }
            $this->assertSame(['cancelled'], $runtime->streamSettlements, 'Actual remote RPC did not settle on client disconnect.');
            $socket = \Amp\Socket\connect($address);
            try {
                $socket->write($headers('bytes=-9'));
                $received = '';
                $deadline = new TimeoutCancellation(90);
                while (($chunk = $socket->read($deadline)) !== null) {
                    $received .= $chunk;
                }
                [$head, $bytes] = explode("\r\n\r\n", $received, 2);
                $this->assertStringStartsWith('HTTP/1.1 206', $head);
                $this->assertSame(substr($expected, -9), $bytes);
            } finally {
                $socket->close();
            }
            $this->assertSame(['cancelled', 'completed'], $runtime->streamSettlements);
            fwrite(STDERR, "PASS live MTProto over actual Amp HTTP socket: client disconnect, remote RPC settlement, next verified range.\n");
        } finally {
            $server->stop();
            config(['telegram.worker.upload_bridge_address' => $old]);
        }
    }

    private function assertLiveDirectStream(File $file): void
    {
        $operation = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')
            ->where('status', 'completed')->sole();
        $expected = Storage::disk('local')->get($operation->metadata['downloaded_path']);
        $this->assertSame($file->checksum, hash('sha256', $expected));
        $manifest = app(PreparedDownloadIntegrity::class)->manifest($file);
        $this->assertSame($file->checksum, $manifest['sha256']);
        $this->assertCount(3, $manifest['blocks']);
        $handler = new TelegramDownloadStreamRequestHandler(app(StorageManager::class));
        $block = PreparedDownloadIntegrity::BLOCK_BYTES;
        foreach ([[null, 0, $file->size - 1], ['bytes=7-17', 7, 17], ['bytes='.($block - 7).'-'.($block + 7), $block - 7, $block + 7], ['bytes=-9', $file->size - 9, $file->size - 1]] as [$range,$start,$end]) {
            $expires = time() + 60;
            $request = new Request(\Mockery::mock(\Amp\Http\Server\Driver\Client::class), 'GET',
                new Uri('http://127.0.0.1/files/'.$file->id.'/content'), [
                    'X-Roxi-Download-User' => (string) $file->user_id,
                    'X-Roxi-Download-Expires' => (string) $expires,
                    'X-Roxi-Download-Capability' => TelegramDownloadStreamToken::create($file->id, $file->user_id, $expires),
                    ...($range === null ? [] : ['Range' => $range]),
                ]);
            $response = $handler->handleRequest($request);
            $this->assertSame($range === null ? 200 : 206, $response->getStatus());
            $this->assertSame((string) ($end - $start + 1), $response->getHeader('content-length'));
            if ($range !== null) {
                $this->assertSame("bytes {$start}-{$end}/{$file->size}", $response->getHeader('content-range'));
            }
            $this->assertSame(substr($expected, $start, $end - $start + 1), \Amp\ByteStream\buffer($response->getBody()));
        }
        fwrite(STDERR, "PASS verified full, prefix, cross-block and suffix ranges against live Telegram ciphertext.\n");
    }

    /** Deliver only the same operation at its real scheduled retry time. */
    private function driveEligibleRetries(FileOperation $operation): void
    {
        $operation->refresh();
        $limit = (int) config('telegram.worker.max_attempts');
        for ($delivery = 1; $delivery < $limit && $operation->status->value === 'retrying'; $delivery++) {
            $this->assertNotNull($operation->available_at);
            $this->assertNull($operation->lease_token);
            $this->assertEmpty($operation->metadata['send_started_at'] ?? null);
            $this->assertEmpty($operation->metadata['upload_result'] ?? null);
            $attempts = $operation->attempts;
            $randomId = $operation->metadata['random_id'] ?? null;
            $file = $operation->file;
            $this->assertNotNull($file);
            $this->assertSame($file->size, $operation->reserved_temp_bytes);
            if ($operation->operation->value === 'upload') {
                $this->assertSame('staged', $operation->metadata['upload_source']);
                $this->assertNull($file->telegram_message_id);
                $path = $operation->metadata['temp_path'];
                $this->assertSame($file->checksum, hash_file('sha256', Storage::disk('local')->path($path)));
            } else {
                $this->assertSame('download', $operation->operation->value);
                $this->assertEmpty($operation->metadata['downloaded_path'] ?? null);
                $this->assertSame(0, (int) DB::table('encrypted_file_grants')->where('file_id', $file->id)->sum('download_count'));
            }
            $seconds = max(0, $operation->available_at->getTimestamp() - time());
            $this->assertLessThanOrEqual(60, $seconds, 'QA will not shorten a Telegram wait.');
            fwrite(STDERR, "QA operation {$operation->operation->value} retry ".($attempts + 1)." after {$seconds}s.\n");
            \Amp\delay($seconds + 0.1);
            (new TelegramOperationJob($operation->id))->handle(app(TelegramOperationProcessor::class));
            $operation->refresh();
            $this->assertSame($attempts + 1, $operation->attempts);
            $this->assertSame($file->id, $operation->file_id);
            $this->assertSame($randomId, $operation->metadata['random_id'] ?? null);
        }
        $this->assertNotSame('retrying', $operation->status->value, 'QA retry budget exhausted without a terminal result.');
    }

    private function authenticate(User $user, string $scope, string $sessionId): void
    {
        session()->setId($sessionId);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->withHeader('X-Roxifile-Sharing-Scope', $scope)
            ->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        session()->save();
    }

    private function send($pipe, array $message): void
    {
        $line = json_encode($message, JSON_THROW_ON_ERROR)."\n";
        $this->assertSame(strlen($line), fwrite($pipe, $line));
        fflush($pipe);
    }
}
