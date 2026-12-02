<?php

namespace Tests\Live;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QaPipelinePartCheckpointTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/roxi-pipeline-checkpoint-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->root) as $entry) {
            unlink($entry->getPathname());
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function test_reopened_checkpoint_preserves_id_and_only_accepts_identical_acknowledged_bytes(): void
    {
        $path = $this->root.'/checkpoint';
        $bytes = random_bytes(524288);
        $checkpoint = QaPipelinePartCheckpoint::create($path, 12, 4, strlen($bytes) + 1);
        $id = $checkpoint->fileId();
        $checkpoint->markAcknowledged(0, $bytes);
        unset($checkpoint);

        $checkpoint = QaPipelinePartCheckpoint::reopen($path, 12, 4);

        $this->assertSame($id, $checkpoint->fileId());
        $this->assertTrue($checkpoint->acknowledged(0, $bytes));
        $this->assertFalse($checkpoint->acknowledged(1, 'a'));
        $this->assertSame(['method' => 'upload.saveFilePart', 'args' => ['file_id' => $id, 'file_part' => 1, 'bytes' => 'a']], $checkpoint->request(1, 'a'));
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->expectExceptionMessage('Acknowledged bytes changed.');
        $checkpoint->request(0, str_repeat('x', 524288));
    }

    public function test_account_and_data_center_mismatch_are_rejected(): void
    {
        $path = $this->root.'/checkpoint';
        QaPipelinePartCheckpoint::create($path, 12, 4, 1);
        foreach ([[13, 4], [12, 2]] as [$account, $dc]) {
            try {
                QaPipelinePartCheckpoint::reopen($path, $account, $dc);
                $this->fail('Foreign checkpoint accepted.');
            } catch (RuntimeException $error) {
                $this->assertSame('Part checkpoint session/DC mismatch.', $error->getMessage());
            }
        }
    }

    public function test_big_file_request_uses_exact_total_parts_and_rejects_short_nonfinal_part(): void
    {
        $checkpoint = QaPipelinePartCheckpoint::create($this->root.'/checkpoint', 12, 4, 10 * 1024 * 1024 + 17);

        $this->assertSame(['method' => 'upload.saveBigFilePart', 'args' => [
            'file_id' => $checkpoint->fileId(), 'file_part' => 20, 'bytes' => str_repeat('a', 17), 'file_total_parts' => 21,
        ]], $checkpoint->request(20, str_repeat('a', 17)));
        $this->expectExceptionMessage('Invalid part length/index.');
        $checkpoint->markAcknowledged(0, 'not a full part');
    }
}
