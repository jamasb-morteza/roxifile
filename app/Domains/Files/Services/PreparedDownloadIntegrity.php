<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;

final readonly class PreparedDownloadIntegrity
{
    public const BLOCK_BYTES = PipelinedUploadSpool::PART_BYTES;

    public function __construct(private EncryptedFileFormat $encryptedFormat) {}

    /** Bind observations to the exact source, not a filename or a mutable connection setting. */
    public function source(File $file): string
    {
        return hash('sha256', json_encode([
            $file->id, $file->user_id, $file->telegram_connection_id, $file->telegram_account_id,
            $file->telegram_chat_id, $file->telegram_message_id, $file->telegram_media_id,
            $file->telegram_file_id, $file->size, $file->checksum, $file->encryption_header,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{source:string,sha256:string,blocks:list<string>,origin:string}|null */
    public function manifest(File $file): ?array
    {
        $manifest = FileOperation::query()->where('user_id', $file->user_id)->where('file_id', $file->id)
            ->whereIn('operation', [FileOperationType::Upload, FileOperationType::Download])->where('status', FileOperationStatus::Completed)
            ->where('metadata->integrity_manifest->source', $this->source($file))
            ->latest('id')->first()?->metadata['integrity_manifest'] ?? null;

        if (! is_array($manifest) || ($manifest['version'] ?? null) !== 1 || ($manifest['block_bytes'] ?? null) !== self::BLOCK_BYTES
            || ! is_string($manifest['sha256'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $manifest['sha256'])
            || ! is_array($manifest['blocks'] ?? null) || ! array_is_list($manifest['blocks'])
            || count($manifest['blocks']) !== (int) ceil($file->size / self::BLOCK_BYTES)
            || ($manifest['origin'] ?? null) !== ($file->checksum === null ? 'observed' : 'upload')
            || ($file->checksum !== null && ! hash_equals($file->checksum, $manifest['sha256']))) {
            return null;
        }
        foreach ($manifest['blocks'] as $block) {
            if (! is_string($block) || ! preg_match('/^[a-f0-9]{64}$/D', $block)) {
                return null;
            }
        }

        return $manifest;
    }

    /** Establish the original manifest only from trusted, already verified upload bytes/parts. */
    public function fromUploadedBlocks(File $file, mixed $blocks): ?array
    {
        if (! is_string($file->checksum) || ! preg_match('/^[a-f0-9]{64}$/D', $file->checksum)
            || ! is_array($blocks) || ! array_is_list($blocks)
            || count($blocks) !== (int) ceil($file->size / self::BLOCK_BYTES)) {
            return null;
        }
        foreach ($blocks as $block) {
            if (! is_string($block) || ! preg_match('/^[a-f0-9]{64}$/D', $block)) {
                return null;
            }
        }

        return ['version' => 1, 'block_bytes' => self::BLOCK_BYTES, 'source' => $this->source($file), 'sha256' => $file->checksum, 'blocks' => $blocks, 'origin' => 'upload'];
    }

    /** Read one local file in bounded blocks, producing both full and block digests in one pass. */
    public function scan(string $path): array
    {
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path)) {
            throw new DownloadIntegrityException;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new DownloadIntegrityException;
        }
        try {
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] < 0) {
                throw new DownloadIntegrityException;
            }
            $hash = hash_init('sha256');
            $blocks = [];
            $remaining = $stat['size'];
            while ($remaining > 0) {
                $length = min(self::BLOCK_BYTES, $remaining);
                $bytes = stream_get_contents($stream, $length);
                if (! is_string($bytes) || strlen($bytes) !== $length) {
                    throw new DownloadIntegrityException;
                }
                hash_update($hash, $bytes);
                $blocks[] = hash('sha256', $bytes);
                $remaining -= $length;
            }
            if (fread($stream, 1) !== '') {
                throw new DownloadIntegrityException;
            }

            return ['size' => $stat['size'], 'sha256' => hash_final($hash), 'blocks' => $blocks];
        } finally {
            fclose($stream);
        }
    }

    /** Full verification; an observed import digest is never promoted to an original upload checksum. */
    public function assertValid(File $file, string $path, ?array $baseline = null): array
    {
        if ($file->encryption_header !== null) {
            $this->encryptedFormat->assertPreparedCiphertext($file, $path);
            if ($baseline !== null) {
                // The original ciphertext digest has just been verified; the
                // previously validated block manifest describes those bytes.
                return $baseline;
            }
        }

        $measured = $this->scan($path);
        if ($file->size !== $measured['size']
            || ($file->checksum !== null && ! hash_equals($file->checksum, $measured['sha256']))
            || ($baseline !== null && (! hash_equals($baseline['sha256'], $measured['sha256']) || $baseline['blocks'] !== $measured['blocks']))) {
            throw new DownloadIntegrityException;
        }

        return [
            'version' => 1, 'block_bytes' => self::BLOCK_BYTES, 'source' => $this->source($file), 'sha256' => $measured['sha256'], 'blocks' => $measured['blocks'],
            'origin' => $file->checksum === null ? 'observed' : 'upload',
        ];
    }

    /** Only for an explicitly authorized legacy migration observation.
     * This checks structure and transport bytes, not AES-GCM authentication.
     */
    public function observeEncrypted(File $file, string $path, ?string $expectedDigest = null): array
    {
        if ($file->encryption_header === null || $file->telegram_connection_id === null
            || preg_match('/^[a-f0-9]{64}$/D', (string) $file->checksum)
            || $file->trashed() || $file->status !== FileStatus::Uploaded
            || isset($file->metadata['reconciliation']) || ! is_file($path) || is_link($path)) {
            throw new DownloadIntegrityException;
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new DownloadIntegrityException;
        }
        try {
            $header = $this->encryptedFormat->inspectHeader(fread($stream, 64), $file->size, $file->telegram_connection_id);
        } finally {
            fclose($stream);
        }
        $measured = $this->scan($path);
        if ($header !== $file->encryption_header || $measured['size'] !== $file->size
            || ($expectedDigest !== null && ! hash_equals($expectedDigest, $measured['sha256']))) {
            throw new DownloadIntegrityException;
        }

        return ['source' => $this->source($file), 'sha256' => $measured['sha256']];
    }

    /** Local immutable cache identity. Never trust a marker on a different file or source. */
    public function fingerprint(File $file, string $path): ?array
    {
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path) || ($stat = @stat($path)) === false || $stat['size'] !== $file->size) {
            return null;
        }

        return ['source' => $this->source($file), 'dev' => $stat['dev'], 'ino' => $stat['ino'],
            'size' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime']];
    }
}
