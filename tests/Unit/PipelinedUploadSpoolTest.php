<?php

namespace Tests\Unit;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use App\Domains\Files\Services\PipelinedUploadSpool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

final class PipelinedUploadSpoolTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = sys_get_temp_dir().'/roxi-spool-test-'.bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->path)) {
            foreach (new \FilesystemIterator($this->path) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($this->path);
        }
        parent::tearDown();
    }

    public function test_reader_waits_for_commit_without_blocking_producer_and_reads_final_short_part(): void
    {
        $part = PipelinedUploadSpool::PART_BYTES;
        $first = random_bytes($part);
        $last = random_bytes(17);
        $writer = PipelinedUploadSpool::create($this->path, $part + 17);
        $reader = PipelinedUploadSpool::open($this->path);
        $deadline = new TimeoutCancellation(3);
        $writer->append(0, $first);
        $pending = async(fn () => $reader->read($part, $part, $deadline));
        delay(0.1);
        $this->assertFalse($pending->isComplete());
        $this->assertSame($first, $reader->read(0, $part, $deadline));
        $this->assertSame(['length' => $part + 17, 'offset' => $part], $reader->checkpoint());

        $writer->append($part, $last);

        $this->assertSame($last, $pending->await($deadline));
        $this->assertSame($part + 17, $reader->checkpoint()['offset']);
    }

    public function test_reopened_writer_replaces_uncommitted_tail_without_rewriting_committed_prefix(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 8);
        $writer->append(0, 'abcd');
        file_put_contents($this->path.'/payload', 'uncommitted', FILE_APPEND);

        $reopened = PipelinedUploadSpool::open($this->path);
        $this->assertSame(4, $reopened->checkpoint()['offset']);
        $reopened->append(4, 'efgh');

        $this->assertSame('abcdefgh', $reopened->read(0, 8, new TimeoutCancellation(1)));
        $this->assertSame('abcdefgh', file_get_contents($this->path.'/payload'));
    }

    public function test_stale_writer_cannot_append_twice(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 8);
        $writer->append(0, 'abcd');
        try {
            PipelinedUploadSpool::open($this->path)->append(0, 'efgh');
            $this->fail('Stale offset accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Spool offset conflict.', $error->getMessage());
        }

        $this->assertSame(4, $writer->checkpoint()['offset']);
        $this->assertSame('abcd', file_get_contents($this->path.'/payload'));
    }

    public function test_writer_lock_rejects_competing_append(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 4);
        $lock = fopen($this->path.'/writer.lock', 'r+b');
        flock($lock, LOCK_EX);
        try {
            $writer->append(0, 'abcd');
            $this->fail('Competing writer accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Spool writer is busy.', $error->getMessage());
        } finally {
            fclose($lock);
        }
        $this->assertSame(0, $writer->checkpoint()['offset']);
    }

    public function test_oversized_chunk_cannot_advance_offset(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 4);
        try {
            $writer->append(0, 'abcde');
            $this->fail('Oversized chunk accepted.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Chunk exceeds declared length.', $error->getMessage());
        }
        $this->assertSame(0, $writer->checkpoint()['offset']);
    }

    public function test_waiting_reader_is_cancellable(): void
    {
        $reader = PipelinedUploadSpool::create($this->path, 4);

        $this->expectException(CancelledException::class);
        $reader->read(0, 4, new TimeoutCancellation(0.05));
    }

    public function test_hardlinked_spool_payload_is_rejected_without_changing_original_bytes(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 8);
        $writer->append(0, 'abcd');
        $alias = $this->path.'/fixture-alias';
        link($this->path.'/payload', $alias);
        try {
            foreach ([
                fn () => PipelinedUploadSpool::open($this->path),
                fn () => $writer->append(4, 'efgh'),
                fn () => $writer->read(0, 4, new TimeoutCancellation(1)),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Hardlinked payload accepted.');
                } catch (RuntimeException $error) {
                    $this->assertSame('Unsafe spool file.', $error->getMessage());
                }
            }
            $this->assertSame('abcd', file_get_contents($alias));
            $this->assertSame(4, $writer->checkpoint()['offset']);
        } finally {
            unlink($alias);
        }
        $this->assertSame(8, $writer->append(4, 'efgh'));
    }

    public function test_replaced_symlink_and_insecure_checkpoint_are_rejected_after_open(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 8);
        $writer->append(0, 'abcd');
        rename($this->path.'/payload', $this->path.'/fixture-original');
        symlink($this->path.'/fixture-original', $this->path.'/payload');
        try {
            $writer->append(4, 'efgh');
            $this->fail('Symlink accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Unsafe spool file.', $error->getMessage());
        }
        $this->assertSame('abcd', file_get_contents($this->path.'/fixture-original'));
        chmod($this->path.'/checkpoint', 0644);
        $this->expectExceptionMessage('Unsafe spool file.');
        $writer->checkpoint();
    }

    public function test_oversized_checkpoint_is_rejected(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 8);
        file_put_contents($this->path.'/checkpoint', str_repeat(' ', 257), FILE_APPEND);
        $this->expectExceptionMessage('Invalid spool checkpoint.');
        $writer->checkpoint();
    }

    public function test_missing_committed_range_fails_closed(): void
    {
        $writer = PipelinedUploadSpool::create($this->path, 4);
        $writer->append(0, 'abcd');
        file_put_contents($this->path.'/payload', 'ab');

        $this->expectExceptionMessage('Committed spool range is truncated.');
        $writer->read(0, 4, new TimeoutCancellation(1));
    }
}
