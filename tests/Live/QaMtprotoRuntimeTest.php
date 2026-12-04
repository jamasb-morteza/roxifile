<?php

namespace Tests\Live;

use danog\MadelineProto\Stream\MTProtoTransport\AbridgedStream;
use danog\MadelineProto\Stream\MTProtoTransport\IntermediateStream;
use danog\MadelineProto\Stream\Proxy\SocksProxy;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QaMtprotoRuntimeTest extends TestCase
{
    private const SENDER = -1000000000101;

    private const RECIPIENT = -1000000000102;

    private const NAME = '11111111-2222-4333-8444-555555555555';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/qa-adapter-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->root) as $entry) {
            if ($entry->isFile()) {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function test_dc2_profile_has_a_distinct_fixed_private_root(): void
    {
        $this->assertSame('/home/test/.local/share/roxifile-sharing-qa', QaMtprotoSession::profileRoot('/home/test', 'default'));
        $this->assertSame('/home/test/.local/share/roxifile-sharing-qa-dc2', QaMtprotoSession::profileRoot('/home/test', 'dc2'));
        $this->expectException(RuntimeException::class);
        QaMtprotoSession::profileRoot('/home/test', '../default');
    }

    private function runtime(QaMtprotoClient $client): QaMtprotoRuntime
    {
        return new QaMtprotoRuntime($client, [self::SENDER, self::RECIPIENT], $this->root.'/pending.json', $this->root);
    }

    private function fixture(): string
    {
        return 'ROXIF001'.random_bytes(72);
    }

    private function arguments(array $upload, int $chat = self::SENDER): array
    {
        return [
            'peer' => $chat,
            'media' => [
                '_' => 'inputMediaUploadedDocument', 'file' => $upload, 'mime_type' => 'application/octet-stream',
                'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => self::NAME]],
            ],
            'random_id' => 12345,
            'message' => 'never forward the app URL',
        ];
    }

    private function upload(QaMtprotoRuntime $runtime, string $bytes): array
    {
        return $runtime->uploadFromCallable(static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
            strlen($bytes), 'application/octet-stream', self::NAME, static fn (float $p) => null, false);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_qa_proxy_uses_only_loopback_socks5_without_direct_retry(): void
    {
        $connection = QaMtprotoSession::networkSettings(2080);
        $this->assertSame([
            SocksProxy::class => [
                ['address' => '127.0.0.1', 'port' => 2080],
            ],
        ], $connection->getProxies());
        $this->assertFalse($connection->getRetry());
        $this->assertFalse($connection->getIpv6());
        $this->assertSame(5.0, $connection->getTimeout());
        $this->assertSame(1, $connection->getMaxMediaSocketCount());
        $this->assertSame(AbridgedStream::class, $connection->getProtocol());
        $alternative = QaMtprotoSession::networkSettings(2080, 'intermediate');
        $this->assertSame(IntermediateStream::class, $alternative->getProtocol());
        $this->assertSame($connection->getProxies(), $alternative->getProxies());
        $this->assertFalse($alternative->getRetry());
        $this->expectException(RuntimeException::class);
        QaMtprotoSession::networkSettings(65536);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_media_socket_limit_is_bounded_and_preserves_proxy(): void
    {
        $this->assertSame(1, QaMtprotoSession::mediaSocketLimit(false));
        foreach ([1, 2, 4, 8] as $limit) {
            $this->assertSame($limit, QaMtprotoSession::mediaSocketLimit((string) $limit));
            $connection = QaMtprotoSession::networkSettings(2080, 'abridged', $limit);
            $this->assertSame($limit, $connection->getMaxMediaSocketCount());
            $this->assertFalse($connection->getRetry());
            $this->assertSame(QaMtprotoSession::networkSettings(2080)->getProxies(), $connection->getProxies());
        }
        foreach (['0', '-1', '3', '9', '02', '4.0'] as $invalid) {
            try {
                QaMtprotoSession::mediaSocketLimit($invalid);
                $this->fail('Invalid limit accepted.');
            } catch (RuntimeException $error) {
                $this->assertSame('Invalid QA media socket limit.', $error->getMessage());
            }
        }
    }

    public function test_daemon_tcp_measurement_counts_only_owned_established_proxy_sockets(): void
    {
        $table = implode("\n", [
            '0: 0100007F:ABCD 0100007F:0820 01 00000000:00000000 00:00000000 00000000 1000 0 42',
            '1: 0100007F:ABCE 0100007F:0820 01 00000000:00000000 00:00000000 00000000 1000 0 43',
            '2: 0100007F:ABCF 0100007F:0820 06 00000000:00000000 00:00000000 00000000 1000 0 44',
            '3: 0100007F:ABD0 0100007F:0821 01 00000000:00000000 00:00000000 00000000 1000 0 45',
            '4: 0100007F:ABD1 0100007F:0820 01 00000000:00000000 00:00000000 00000000 1000 0 46',
        ]);
        $this->assertSame(2, QaDaemonBenchmark::countProxyConnections($table, [42 => true, 43 => true, 44 => true, 45 => true], 2080));
        $this->assertSame(0, QaDaemonBenchmark::countProxyConnections($table, [], 2080));
    }

    public function test_comparison_route_requires_an_explicit_distinct_port(): void
    {
        $this->assertNull(QaMtprotoSession::comparisonProxyPort(false, 2080));
        $this->assertNull(QaMtprotoSession::comparisonProxyPort('', 2080));
        $this->assertSame(2081, QaMtprotoSession::comparisonProxyPort('2081', 2080));
        $this->assertSame(65535, QaMtprotoSession::comparisonProxyPort('65535', 2080));
        foreach (['2080', '0', '65536', '02081', '127.0.0.1:2081', '2081abc'] as $invalid) {
            try {
                QaMtprotoSession::comparisonProxyPort($invalid, 2080);
                $this->fail('Invalid or identical proxy port was accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Comparison requires a different', $error->getMessage());
            }
        }
    }

    public function test_generation_budget_is_per_generation_and_does_not_invent_rates(): void
    {
        $size = 100 * 1024 * 1024;
        $initial = QaPipelineBenchmark::generationBudget($size, 0, 0, 3600);
        $this->assertSame(29128, $initial['required_bytes_per_second']);
        $this->assertNull($initial['observed_bytes_per_second']);
        $this->assertNull($initial['fits_estimate']);
        $slow = QaPipelineBenchmark::generationBudget($size, 15 * 1024 * 1024, 1024, 3600);
        $this->assertSame(15360, $slow['observed_bytes_per_second']);
        $this->assertFalse($slow['fits_estimate']);
        $fast = QaPipelineBenchmark::generationBudget($size, 50 * 1024 * 1024, 1200, 3600);
        $this->assertTrue($fast['fits_estimate']);
        $this->assertSame(1200, $fast['projected_remaining_seconds']);
        $expired = QaPipelineBenchmark::generationBudget($size, 1024, 3601, 3600);
        $this->assertNull($expired['required_bytes_per_second']);
        $this->assertFalse($expired['fits_estimate']);
        $this->assertTrue(QaPipelineBenchmark::generationBudget($size, $size, 3500, 3600)['fits_estimate']);
    }

    public function test_large_fixture_attempt_budget_is_bounded_and_small_budget_is_preserved(): void
    {
        $this->assertSame(75, QaMtprotoSession::attemptSeconds(0));
        $this->assertSame(75, QaMtprotoSession::attemptSeconds(1048593));
        $this->assertSame(180, QaMtprotoSession::attemptSeconds(3145745));
        $this->expectException(RuntimeException::class);
        QaMtprotoSession::attemptSeconds(QaMtprotoRuntime::MAX_FIXTURE_BYTES + 1);
    }

    public function test_only_created_ciphertext_can_be_downloaded_and_cleaned(): void
    {
        $client = new QaSyntheticMtprotoClient;
        $runtime = $this->runtime($client);
        $bytes = $this->fixture();
        $upload = $this->upload($runtime, $bytes);
        $result = $runtime->methodCallAsyncRead('messages.sendMedia', $this->arguments($upload));
        $id = $result['id'];
        $this->assertFileExists($this->root.'/pending.json');

        $media = $runtime->getMessages(self::SENDER, [$id])['messages'][0]['media'];
        $runtime->downloadToFile($media, $this->root.'/download');
        $this->assertSame($bytes, file_get_contents($this->root.'/download'));
        $this->assertSame(hash('sha256', $bytes), $runtime->downloadedDigest(self::SENDER));

        $runtime->cleanup();
        $this->assertSame('messageEmpty', $client->messages(self::SENDER, [$id])['messages'][0]['_']);
        $this->assertFileDoesNotExist($this->root.'/pending.json');
    }

    public function test_foreign_chat_and_unknown_message_are_rejected_before_network(): void
    {
        $client = $this->createMock(QaMtprotoClient::class);
        $client->expects($this->once())->method('upload')->willReturn(['id' => 1]);
        $client->expects($this->never())->method('send');
        $client->expects($this->never())->method('messages');
        $client->expects($this->never())->method('delete');
        $runtime = $this->runtime($client);
        $upload = $this->upload($runtime, $this->fixture());
        foreach ([
            fn () => $runtime->methodCallAsyncRead('messages.sendMedia', $this->arguments($upload, -1000000000999)),
            fn () => $runtime->methodCallAsyncRead('channels.deleteMessages', $this->arguments($upload)),
            fn () => $runtime->getMessages(self::RECIPIENT, [1]),
            fn () => $runtime->deleteMessages(self::SENDER, [1]),
        ] as $call) {
            try {
                $call();
                $this->fail('Unexpected QA access was permitted.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFileDoesNotExist($this->root.'/pending.json');
    }

    public function test_plaintext_is_rejected_without_transport_upload(): void
    {
        $client = $this->createMock(QaMtprotoClient::class);
        $client->expects($this->never())->method('upload');
        $runtime = $this->runtime($client);
        $this->expectException(RuntimeException::class);
        $this->upload($runtime, str_repeat('plaintext', 10));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_workspace_fixture_is_exact_and_cleanup_is_confirmed(): void
    {
        putenv('APP_ENV=testing');
        putenv('ROXI_QA_WORKSPACE=1');
        putenv('ROXI_QA_REAL_SERVICES=1');
        $client = new QaSyntheticMtprotoClient;
        $runtime = $this->runtime($client);
        $bytes = QaMtprotoRuntime::WORKSPACE_BYTES;
        $name = QaMtprotoRuntime::WORKSPACE_NAME;

        foreach ([['wrong.txt', $bytes], [$name, str_repeat('x', strlen($bytes))]] as [$filename, $payload]) {
            try {
                $runtime->uploadFromCallable(static fn (int $offset, int $length): string => substr($payload, $offset, $length),
                    strlen($payload), 'text/plain', $filename, static fn (float $p) => null, false);
                $this->fail('Unexpected plaintext was accepted.');
            } catch (RuntimeException) {
                $this->assertFileDoesNotExist($this->root.'/pending.json');
            }
        }

        $upload = $runtime->uploadFromCallable(static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
            strlen($bytes), 'text/plain', $name, static fn (float $p) => null, false);
        $arguments = $this->arguments($upload);
        $arguments['media']['mime_type'] = 'text/plain';
        $arguments['media']['attributes'][0]['file_name'] = $name;
        $id = $runtime->methodCallAsyncRead('messages.sendMedia', $arguments)['id'];
        $media = $runtime->getMessages(self::SENDER, [$id])['messages'][0]['media'];
        $runtime->downloadToFile($media, $this->root.'/download');
        $this->assertSame($bytes, file_get_contents($this->root.'/download'));
        $this->assertSame(hash('sha256', $bytes), $runtime->downloadedDigest(self::SENDER));
        $runtime->methodCallAsyncRead('messages.editMessage', [
            'peer' => self::SENDER, 'id' => $id,
            'message' => 'Path: QA restricted/'.$name, 'entities' => [], 'no_webpage' => true,
        ]);
        $this->assertSame('RoxiFile QA fixed fixture moved', $client->messages(self::SENDER, [$id])['messages'][0]['message']);
        $runtime->cleanup();
        $this->assertSame('messageEmpty', $client->messages(self::SENDER, [$id])['messages'][0]['_']);
        $this->assertFileDoesNotExist($this->root.'/pending.json');
    }

    public function test_unknown_send_keeps_private_journal_and_never_guesses_a_delete(): void
    {
        $client = $this->createMock(QaMtprotoClient::class);
        $client->method('upload')->willReturn(['id' => 1]);
        $client->expects($this->once())->method('send')->willThrowException(new RuntimeException('Unknown network result'));
        $client->expects($this->never())->method('delete');
        $runtime = $this->runtime($client);
        try {
            $runtime->methodCallAsyncRead('messages.sendMedia', $this->arguments($this->upload($runtime, $this->fixture())));
            $this->fail('Expected network failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Unknown network result', $error->getMessage());
        }
        $record = json_decode(file_get_contents($this->root.'/pending.json'), true);
        $this->assertSame(self::SENDER, $record['pending']['chat']);
        $this->assertSame(0600, fileperms($this->root.'/pending.json') & 0777);
        $this->expectException(RuntimeException::class);
        $runtime->cleanup();
    }

    public function test_public_shared_or_wrongly_named_channel_is_rejected(): void
    {
        $chat = ['_' => 'channel', 'id' => self::SENDER, 'creator' => true, 'broadcast' => true, 'title' => QaMtprotoSession::TITLES['sender']];
        QaMtprotoSession::assertChannel(self::SENDER, 'sender', $chat, ['participants_count' => 1]);
        foreach ([
            [array_replace($chat, ['username' => 'public_name']), ['participants_count' => 1]],
            [$chat, ['participants_count' => 2]],
            [array_replace($chat, ['creator' => false]), ['participants_count' => 1]],
            [array_replace($chat, ['title' => 'Other channel']), ['participants_count' => 1]],
        ] as [$candidate, $full]) {
            try {
                QaMtprotoSession::assertChannel(self::SENDER, 'sender', $candidate, $full);
                $this->fail('Unexpected destination accepted.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
