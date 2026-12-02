<?php

namespace Tests\Live;

use RuntimeException;

/** Bounded QA-only checkpoint. Production will use PostgreSQL and fenced leases. */
final class QaPipelinePartCheckpoint
{
    /** @param array{file_id: int, dc: int, size: int, account: int, acknowledged: array<int, string>} $state */
    private function __construct(private readonly string $path, private array $state) {}

    public static function create(string $path, int $account, int $dc, int $size): self
    {
        if ($account <= 0 || $dc === 0 || $size <= 0 || file_exists($path)) {
            throw new RuntimeException('Invalid new part checkpoint.');
        }
        $checkpoint = new self($path, ['file_id' => random_int(1, PHP_INT_MAX), 'dc' => $dc, 'size' => $size, 'account' => $account, 'acknowledged' => []]);
        $checkpoint->persist();

        return $checkpoint;
    }

    public static function reopen(string $path, int $account, int $dc): self
    {
        $state = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($state) || ! is_int($state['file_id'] ?? null) || $state['file_id'] <= 0
            || ! is_int($state['size'] ?? null) || $state['size'] <= 0
            || ! is_array($state['acknowledged'] ?? null)
            || ($state['account'] ?? null) !== $account || ($state['dc'] ?? null) !== $dc) {
            throw new RuntimeException('Part checkpoint session/DC mismatch.');
        }

        return new self($path, $state);
    }

    public function fileId(): int
    {
        return $this->state['file_id'];
    }

    public function acknowledged(int $part, string $bytes): bool
    {
        if (! isset($this->state['acknowledged'][$part])) {
            return false;
        }
        if (! hash_equals($this->state['acknowledged'][$part], hash('sha256', $bytes))) {
            throw new RuntimeException('Acknowledged bytes changed.');
        }

        return true;
    }

    public function markAcknowledged(int $part, string $bytes): void
    {
        $this->request($part, $bytes);
        $this->state['acknowledged'][$part] = hash('sha256', $bytes);
        $this->persist();
    }

    /** @return array{method: string, args: array<string, mixed>} */
    public function request(int $part, string $bytes): array
    {
        $size = $this->state['size'];
        $parts = intdiv($size - 1, 524288) + 1;
        if ($part < 0 || $part >= $parts || strlen($bytes) !== min(524288, $size - $part * 524288)) {
            throw new RuntimeException('Invalid part length/index.');
        }
        $this->acknowledged($part, $bytes);
        $big = $size > 10 * 1024 * 1024;
        $args = ['file_id' => $this->fileId(), 'file_part' => $part, 'bytes' => $bytes];
        if ($big) {
            $args['file_total_parts'] = $parts;
        }

        return ['method' => $big ? 'upload.saveBigFilePart' : 'upload.saveFilePart', 'args' => $args];
    }

    private function persist(): void
    {
        $temporary = $this->path.'.next';
        $file = fopen($temporary, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Cannot write QA checkpoint.');
        }
        try {
            $json = json_encode($this->state, JSON_THROW_ON_ERROR);
            if (! chmod($temporary, 0600) || fwrite($file, $json) !== strlen($json) || ! fflush($file) || ! fsync($file)) {
                throw new RuntimeException('Cannot sync QA checkpoint.');
            }
            fclose($file);
            if (! rename($temporary, $this->path)) {
                throw new RuntimeException('Cannot publish QA checkpoint.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
