<?php

namespace App\Domains\Files\Services;

use Amp\Cancellation;
use InvalidArgumentException;
use RuntimeException;

use function Amp\delay;

/**
 * FILE-10A local, single-host spool primitive. Only committed bytes may be
 * forwarded. No HTTP routes or user-supplied paths; authorization and quotas
 * belong to the future ingress action. The caller owns the private directory.
 */
final class PipelinedUploadSpool
{
    public const MAX_CHUNK_BYTES = 4 * 1024 * 1024;

    public const PART_BYTES = 512 * 1024;

    private function __construct(private readonly string $directory) {}

    public static function create(string $directory, int $length): self
    {
        if ($length <= 0 || ! str_starts_with($directory, '/') || ! is_dir(dirname($directory))) {
            throw new InvalidArgumentException('Invalid spool length or directory.');
        }
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create private spool.');
        }
        $spool = new self($directory);
        try {
            foreach (['payload', 'writer.lock'] as $name) {
                $file = fopen($directory.'/'.$name, 'x+b');
                if ($file === false) {
                    throw new RuntimeException('Cannot create spool file.');
                }
                try {
                    if (! chmod($directory.'/'.$name, 0600)) {
                        throw new RuntimeException('Cannot protect spool file.');
                    }
                } finally {
                    fclose($file);
                }
            }
            $spool->commit(['length' => $length, 'offset' => 0]);
            $spool->syncDirectory(dirname($directory));

            return $spool;
        } catch (\Throwable $error) {
            foreach (['payload', 'writer.lock', 'checkpoint'] as $name) {
                if (is_file($directory.'/'.$name)) {
                    unlink($directory.'/'.$name);
                }
            }
            rmdir($directory);

            throw $error;
        }
    }

    public static function open(string $directory): self
    {
        clearstatcache(true, $directory);
        if (! is_dir($directory) || is_link($directory) || realpath($directory) !== $directory
            || fileowner($directory) !== posix_geteuid() || (fileperms($directory) & 0777) !== 0700) {
            throw new RuntimeException('Unsafe spool directory.');
        }
        $spool = new self($directory);
        foreach (['payload', 'writer.lock', 'checkpoint'] as $name) {
            $spool->assertPrivateFile($name);
        }
        $spool->checkpoint();

        return $spool;
    }

    /** @return array{length: int, offset: int} */
    public function checkpoint(): array
    {
        $file = $this->openPrivateFile('checkpoint', 'rb', allowCheckpointReplacement: true);
        try {
            $raw = stream_get_contents($file, 257);
        } finally {
            fclose($file);
        }
        if (! is_string($raw) || strlen($raw) > 256) {
            throw new RuntimeException('Invalid spool checkpoint.');
        }
        $state = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($state) || ! is_int($state['length'] ?? null) || ! is_int($state['offset'] ?? null)
            || $state['length'] <= 0 || $state['offset'] < 0 || $state['offset'] > $state['length']) {
            throw new RuntimeException('Invalid spool checkpoint.');
        }

        return ['length' => $state['length'], 'offset' => $state['offset']];
    }

    /**
     * Commit one bounded chunk. A stale offset is rejected, never appended.
     * A process crash before checkpoint publication leaves an uncommitted tail,
     * which the next writer truncates under the same exclusive lock.
     */
    public function append(int $offset, string $bytes): int
    {
        return $this->appendLocked($offset, $bytes, false);
    }

    /**
     * Caller MUST hold the durable upload row lock. Database offset is
     * authoritative; a checkpoint ahead of it is an uncommitted DB tail.
     * Never expose that tail to a consumer before the DB commits.
     */
    public function appendAtDatabaseOffset(int $offset, string $bytes): int
    {
        return $this->appendLocked($offset, $bytes, true);
    }

    private function appendLocked(int $offset, string $bytes, bool $databaseOffset): int
    {
        $count = strlen($bytes);
        if ($count === 0 || $count > self::MAX_CHUNK_BYTES) {
            throw new InvalidArgumentException('Invalid spool chunk size.');
        }
        $lock = $this->openPrivateFile('writer.lock', 'r+b');
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Spool writer is busy.');
            }
            $state = $this->checkpoint();
            if ($offset < 0 || $offset > $state['offset'] || (! $databaseOffset && $offset !== $state['offset'])) {
                throw new RuntimeException('Spool offset conflict.');
            }
            if ($count > $state['length'] - $offset) {
                throw new InvalidArgumentException('Chunk exceeds declared length.');
            }
            $payload = $this->openPrivateFile('payload', 'r+b');
            try {
                $stat = fstat($payload);
                if ($stat === false || $stat['size'] < $offset || ! ftruncate($payload, $offset)
                    || fseek($payload, $offset) !== 0) {
                    throw new RuntimeException('Committed spool bytes are missing.');
                }
                $written = 0;
                while ($written < $count) {
                    $n = fwrite($payload, substr($bytes, $written, 65536));
                    if ($n === false || $n === 0) {
                        throw new RuntimeException('Spool write failed.');
                    }
                    $written += $n;
                }
                if (! fflush($payload) || ! fsync($payload)) {
                    throw new RuntimeException('Cannot sync spool payload.');
                }
            } finally {
                fclose($payload);
            }
            $state['offset'] = $offset + $count;
            $this->commit($state);

            return $state['offset'];
        } finally {
            fclose($lock);
        }
    }

    /** Temporary EOF is not completion. Wait cooperatively for a committed range. */
    public function read(int $offset, int $length, Cancellation $cancellation): string
    {
        $cancellation->throwIfRequested();
        $state = $this->checkpoint();
        if ($offset < 0 || $offset >= $state['length'] || $length <= 0 || $length > self::PART_BYTES) {
            throw new InvalidArgumentException('Invalid spool read range.');
        }
        $length = min($length, $state['length'] - $offset);
        while ($state['offset'] < $offset + $length) {
            delay(0.05, cancellation: $cancellation);
            $state = $this->checkpoint();
        }
        $cancellation->throwIfRequested();
        $payload = $this->openPrivateFile('payload', 'rb');
        try {
            if (fseek($payload, $offset) !== 0) {
                throw new RuntimeException('Cannot seek spool payload.');
            }
            $bytes = stream_get_contents($payload, $length);
            if ($bytes === false || strlen($bytes) !== $length) {
                throw new RuntimeException('Committed spool range is truncated.');
            }

            return $bytes;
        } finally {
            fclose($payload);
        }
    }

    /** @param array{length: int, offset: int} $state */
    private function commit(array $state): void
    {
        $temporary = $this->directory.'/checkpoint-'.bin2hex(random_bytes(12));
        $file = fopen($temporary, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Cannot create checkpoint.');
        }
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR);
            if (! chmod($temporary, 0600) || fwrite($file, $json) !== strlen($json)
                || ! fflush($file) || ! fsync($file)) {
                throw new RuntimeException('Cannot sync checkpoint.');
            }
            fclose($file);
            if (! rename($temporary, $this->directory.'/checkpoint')) {
                throw new RuntimeException('Cannot publish checkpoint.');
            }
            $this->syncDirectory($this->directory);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function syncDirectory(string $path): void
    {
        $directory = fopen($path, 'r');
        if ($directory === false) {
            throw new RuntimeException('Cannot open spool directory for sync.');
        }
        try {
            if (! fsync($directory)) {
                throw new RuntimeException('Cannot sync spool directory.');
            }
        } finally {
            fclose($directory);
        }
    }

    private function assertPrivateFile(string $name): void
    {
        $path = $this->directory.'/'.$name;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (! is_array($stat) || ! $this->privateStat($stat)) {
            throw new RuntimeException('Unsafe spool file.');
        }
    }

    private function privateStat(array $stat): bool
    {
        return ($stat['mode'] & 0177777) === 0100600
            && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1;
    }

    /** @return resource */
    private function openPrivateFile(string $name, string $mode, bool $allowCheckpointReplacement = false)
    {
        $path = $this->directory.'/'.$name;
        // A checkpoint is replaced atomically by the writer; tolerate an
        // inode change by reopening, never by trusting the replacement.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->assertPrivateFile($name);
            $file = @fopen($path, $mode);
            if ($file === false) {
                throw new RuntimeException('Cannot open spool file.');
            }
            $stat = fstat($file);
            clearstatcache(true, $path);
            $current = @lstat($path);
            if (is_array($stat) && is_array($current) && $this->privateStat($stat)
                && $this->privateStat($current) && $stat['ino'] === $current['ino'] && $stat['dev'] === $current['dev']) {
                return $file;
            }
            fclose($file);
            if (! $allowCheckpointReplacement || ! is_array($current) || ! $this->privateStat($current)) {
                break;
            }
        }

        throw new RuntimeException('Unsafe spool file.');
    }
}
