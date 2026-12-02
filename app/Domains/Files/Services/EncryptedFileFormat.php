<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Models\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class EncryptedFileFormat
{
    /** Validate the public envelope only; authentication is exclusively the client's responsibility. */
    public function inspect(UploadedFile $file, int $connectionId): string
    {
        $stream = fopen($file->getPathname(), 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'The encrypted upload could not be read.']);
        }
        try {
            $header = fread($stream, 64);
        } finally {
            fclose($stream);
        }

        return $this->inspectHeader($header, (int) $file->getSize(), $connectionId);
    }

    /** Validate the public header against the declared complete ciphertext length. */
    public function inspectHeader(string|false $header, int $length, int $connectionId): string
    {
        if ($header === false || strlen($header) !== 64 || substr($header, 0, 8) !== 'ROXIF001') {
            throw ValidationException::withMessages(['file' => 'A version 1 encrypted file is required.']);
        }
        $fields = unpack('Jsize/Jconnection/Nchunk/Nreserved', substr($header, 40));
        if ($fields === false) {
            throw ValidationException::withMessages(['file' => 'The encrypted file header could not be read.']);
        }
        $size = $fields['size'];
        $chunks = max(1, (int) ceil($size / 1048576));
        if ($size < 0 || $size > 9007199254740991 || $chunks > 0xFFFFFFFF || $fields['connection'] !== $connectionId
            || $fields['chunk'] !== 1048576 || $fields['reserved'] !== 0 || $length !== 64 + $size + $chunks * 16) {
            throw ValidationException::withMessages(['file' => 'The encrypted file header or ciphertext length is invalid.']);
        }

        return base64_encode($header);
    }

    /**
     * Verify stored ciphertext before a worker publishes a prepared download.
     * The expected header and digest come from the original upload, not Telegram.
     * This is transport integrity only; the client still authenticates AES-GCM.
     */
    public function assertPreparedCiphertext(File $file, string $path): void
    {
        if ($file->encryption_header === null) {
            return;
        }

        $expected = base64_decode($file->encryption_header, true);
        if (! is_string($expected) || strlen($expected) !== 64 || substr($expected, 0, 8) !== 'ROXIF001'
            || base64_encode($expected) !== $file->encryption_header
            || ! is_string($file->checksum) || ! preg_match('/^[a-f0-9]{64}$/D', $file->checksum)
            || $file->size < 80 || ! is_file($path)) {
            throw new \RuntimeException('Encrypted download integrity verification failed.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Encrypted download integrity verification failed.');
        }

        try {
            $stat = fstat($stream);
            if (! $stat || $stat['size'] !== $file->size || fread($stream, 64) !== $expected || ! rewind($stream)) {
                throw new \RuntimeException('Encrypted download integrity verification failed.');
            }
            $hash = hash_init('sha256');
            $read = hash_update_stream($hash, $stream, $file->size + 1);
            if ($read !== $file->size || ! hash_equals($file->checksum, hash_final($hash))) {
                throw new \RuntimeException('Encrypted download integrity verification failed.');
            }
        } finally {
            fclose($stream);
        }
    }
}
