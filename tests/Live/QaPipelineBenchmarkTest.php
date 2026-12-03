<?php

namespace Tests\Live;

use Amp\TimeoutCancellation;
use App\Domains\Files\Services\PipelinedUploadSpool;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

/** Controlled transport simulation with the actual private spool and real bytes. */
final class QaPipelineBenchmarkTest extends TestCase
{
    private const MIB = 1048576;

    public function test_paired_dc_guard_accepts_only_explicit_authorized_dc(): void
    {
        QaPipelineBenchmark::requirePairedDc(-2, -2);
        QaPipelineBenchmark::requirePairedDc(-4, -4, 4);
        foreach ([[-4, -2, 2], [-2, -4, 4], [-4, -4, 2], [2, -2, 2], [-2, -2, 4], [-3, -3, 3]] as [$authorized, $selected, $expected]) {
            try {
                QaPipelineBenchmark::requirePairedDc($authorized, $selected, $expected);
                $this->fail('Incompatible DC accepted.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('QA paired benchmark refused', $error->getMessage());
            }
        }
    }

    public function test_selected_media_dc_can_differ_from_authorized_session_dc(): void
    {
        QaPipelineBenchmark::requireSelectedMediaDc(-4, -2, 2);
        QaPipelineBenchmark::requireSelectedMediaDc(-2, -2, 2);
        foreach ([[-4, -4, 2], [-2, -4, 2], [4, -2, 2], [-6, -2, 2], [-4, -2, 4]] as [$authorized, $selected, $expected]) {
            try {
                QaPipelineBenchmark::requireSelectedMediaDc($authorized, $selected, $expected);
                $this->fail('Invalid media DC selection accepted.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('QA media DC selection refused', $error->getMessage());
            }
        }
    }

    public function test_seeded_fixture_bytes_are_reproducible_and_label_scoped(): void
    {
        $previous = getenv('ROXI_QA_BENCHMARK_SEED');
        putenv('ROXI_QA_BENCHMARK_SEED='.str_repeat('a', 64));
        try {
            $first = QaPipelineBenchmark::fixtureBytes(4096, 'same-payload');
            $this->assertSame($first, QaPipelineBenchmark::fixtureBytes(4096, 'same-payload'));
            $this->assertNotSame($first, QaPipelineBenchmark::fixtureBytes(4096, 'different-payload'));
            $this->assertSame($first, substr(QaPipelineBenchmark::fixtureBytes(8192, 'same-payload'), 0, 4096));
        } finally {
            if ($previous === false) {
                putenv('ROXI_QA_BENCHMARK_SEED');
            } else {
                putenv('ROXI_QA_BENCHMARK_SEED='.$previous);
            }
        }
    }

    public function test_invalid_benchmark_seed_is_rejected(): void
    {
        $previous = getenv('ROXI_QA_BENCHMARK_SEED');
        putenv('ROXI_QA_BENCHMARK_SEED=not-a-seed');
        try {
            $this->expectException(\InvalidArgumentException::class);
            QaPipelineBenchmark::fixtureBytes(32, 'invalid');
        } finally {
            if ($previous === false) {
                putenv('ROXI_QA_BENCHMARK_SEED');
            } else {
                putenv('ROXI_QA_BENCHMARK_SEED='.$previous);
            }
        }
    }

    public function test_bounded_pipeline_benchmark(): void
    {
        if (getenv('ROXI_QA_PIPELINE_BENCHMARK') !== '1') {
            $this->markTestSkipped('Explicit controlled benchmark opt-in required.');
        }

        $root = sys_get_temp_dir().'/roxi-pipeline-bench-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        try {
            // Fixed rate targets, not claims about the real network.
            // Size, ingress MiB/s, egress MiB/s, ingress chunk, start buffer, high-water mark.
            $cases = [
                'balanced-small-chunk' => [16, 16, 16, 0.5, 0.5, null],
                'balanced-large-chunk' => [16, 16, 16, 4, 4, null],
                'slow-telegram' => [32, 32, 8, 0.5, 0.5, null],
                'slow-telegram-capped' => [32, 32, 8, 0.5, 0.5, 8],
                'slow-ingress' => [32, 8, 32, 0.5, 0.5, null],
                'larger-balanced' => [64, 32, 32, 4, 4, null],
            ];
            foreach ($cases as $label => [$mib, $ingress, $egress, $chunk, $buffer, $watermark]) {
                $source = $root.'/source';
                $file = fopen($source, 'xb');
                $this->assertIsResource($file);
                chmod($source, 0600);
                try {
                    for ($i = 0; $i < $mib * 2; $i++) {
                        $this->assertSame(PipelinedUploadSpool::PART_BYTES, fwrite($file, random_bytes(PipelinedUploadSpool::PART_BYTES)));
                    }
                } finally {
                    fclose($file);
                }
                $digest = hash_file('sha256', $source);
                $results = [];
                foreach (['sequential', 'pipelined'] as $mode) {
                    $path = $root.'/'.$mode;
                    $results[$mode] = $this->measure(
                        $path, $source, $digest, $mib * self::MIB,
                        $ingress * self::MIB, $egress * self::MIB,
                        (int) ($chunk * self::MIB), (int) ($buffer * self::MIB),
                        $mode === 'pipelined',
                        $mode === 'pipelined' && $watermark !== null ? $watermark * self::MIB : null,
                    );
                    $this->removeSpool($path);
                }
                fwrite(STDERR, 'QA CONTROLLED BENCHMARK '.json_encode([
                    'case' => $label, 'size_mib' => $mib, 'ingress_mib_s' => $ingress, 'egress_mib_s' => $egress,
                    'chunk_mib' => $chunk, 'initial_buffer_mib' => $buffer, 'pipeline_backlog_cap_mib' => $watermark,
                    'sequential' => $results['sequential'], 'pipelined' => $results['pipelined'],
                    'reduction_percent' => round(100 * (1 - $results['pipelined']['total_seconds'] / $results['sequential']['total_seconds']), 2),
                ], JSON_THROW_ON_ERROR).PHP_EOL);
                unlink($source);
            }
        } finally {
            foreach (new \FilesystemIterator($root) as $entry) {
                if ($entry->isDir()) {
                    $this->removeSpool($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($root);
        }
    }

    private function measure(string $path, string $source, string $digest, int $size, int $ingressRate, int $egressRate, int $chunk, int $buffer, bool $pipeline, ?int $watermark): array
    {
        $writer = PipelinedUploadSpool::create($path, $size);
        $reader = PipelinedUploadSpool::open($path);
        $deadline = new TimeoutCancellation(60);
        $received = $acknowledged = $peakBacklog = 0;
        $firstAck = $ingressDone = null;
        $waitSeconds = 0.0;
        $peakRss = QaPipelineBenchmark::rssBytes();
        $baseline = memory_get_usage(true);
        memory_reset_peak_usage();
        $start = hrtime(true);
        $elapsed = static fn (): float => (hrtime(true) - $start) / 1e9;
        $sampler = EventLoop::repeat(0.05, static function () use (&$peakRss): void {
            $peakRss = max($peakRss, QaPipelineBenchmark::rssBytes());
        });

        $producer = async(function () use ($writer, $source, $size, $chunk, $ingressRate, $watermark, $deadline, $elapsed, &$received, &$acknowledged, &$peakBacklog, &$ingressDone, &$waitSeconds): void {
            $file = fopen($source, 'rb');
            try {
                while ($received < $size) {
                    $count = min($chunk, $size - $received);
                    $waitStart = $elapsed();
                    while ($watermark !== null && $received - $acknowledged + $count > $watermark) {
                        delay(0.005, cancellation: $deadline);
                    }
                    $waitSeconds += $elapsed() - $waitStart;
                    $bytes = fread($file, $count);
                    if ($bytes === false || strlen($bytes) !== $count) {
                        throw new \RuntimeException('Short benchmark fixture read.');
                    }
                    delay($count / $ingressRate, cancellation: $deadline);
                    $received = $writer->append($received, $bytes);
                    $peakBacklog = max($peakBacklog, $received - $acknowledged);
                }
                $ingressDone = $elapsed();
            } finally {
                fclose($file);
            }
        })->ignore();
        $consumer = async(function () use ($reader, $size, $egressRate, $buffer, $pipeline, $deadline, $elapsed, &$received, &$acknowledged, &$firstAck): string {
            $threshold = $pipeline ? $buffer : $size;
            while ($reader->checkpoint()['offset'] < $threshold) {
                delay(0.005, cancellation: $deadline);
            }
            $hash = hash_init('sha256');
            while ($acknowledged < $size) {
                $bytes = $reader->read($acknowledged, PipelinedUploadSpool::PART_BYTES, $deadline);
                // Simulate the transport and acknowledgement at the specified rate.
                delay(strlen($bytes) / $egressRate, cancellation: $deadline);
                hash_update($hash, $bytes);
                $acknowledged += strlen($bytes);
                $firstAck ??= ['seconds' => round($elapsed(), 3), 'received_bytes' => $received];
            }

            return hash_final($hash);
        })->ignore();

        try {
            [, $actual] = await([$producer, $consumer], $deadline);
            $total = $elapsed();
            $this->assertSame($digest, $actual);
            $this->assertSame($size, $received);
            $this->assertSame($size, $acknowledged);
            $this->assertSame($size, $reader->checkpoint()['offset']);
            $this->assertSame($digest, hash_file('sha256', $path.'/payload'));
            if ($watermark !== null) {
                $this->assertLessThanOrEqual($watermark, $peakBacklog);
            }
            if (! $pipeline) {
                $this->assertSame($size, $firstAck['received_bytes']);
            }
            $stats = stat($path.'/payload');
            $this->assertSame($size, $stats['size']);

            return [
                'total_seconds' => round($total, 3), 'ingress_seconds' => round($ingressDone, 3), 'first_ack' => $firstAck,
                'peak_backlog_bytes' => $peakBacklog, 'backpressure_wait_seconds' => round($waitSeconds, 3),
                'retained_payload_bytes' => $stats['size'], 'allocated_payload_bytes' => $stats['blocks'] * 512,
                'php_baseline_bytes' => $baseline, 'php_peak_bytes' => memory_get_peak_usage(true),
                'sampled_caller_rss_bytes' => max($peakRss, QaPipelineBenchmark::rssBytes()),
            ];
        } finally {
            EventLoop::cancel($sampler);
            foreach ([$producer, $consumer] as $future) {
                if (! $future->isComplete()) {
                    try {
                        $future->await($deadline);
                    } catch (\Throwable) {
                        // Both tasks share the same bounded cancellation.
                    }
                }
            }
        }
    }

    private function removeSpool(string $path): void
    {
        foreach (new \FilesystemIterator($path) as $entry) {
            unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
