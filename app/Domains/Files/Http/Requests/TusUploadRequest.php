<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Services\PipelinedUploadSpool;
use Illuminate\Foundation\Http\FormRequest;

class TusUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function requireProtocol(): void
    {
        abort_unless(config('resumable-upload.enabled'), 404);
        abort_unless($this->header('Tus-Resumable') === '1.0.0', 412);
    }

    public function toDto(): CreateResumableUploadData
    {
        $this->requireProtocol();
        abort_if($this->header('Upload-Defer-Length') !== null || $this->header('Upload-Concat') !== null
            || $this->header('Content-Encoding') !== null, 400);
        abort_if($this->boundedBody(0) !== '', 400);
        $length = $this->unsigned($this->header('Upload-Length'));
        abort_if($length === 0, 400, 'A nonempty file is required.');
        $raw = $this->header('Upload-Metadata', '');
        abort_if(strlen($raw) > 4096, 400);
        $metadata = [];
        foreach (explode(',', $raw) as $entry) {
            $parts = explode(' ', $entry, 2);
            $key = $parts[0];
            abort_if(count($parts) !== 2 || ! in_array($key, ['connection_id', 'directory_id', 'filename'], true) || array_key_exists($key, $metadata), 400);
            $value = base64_decode($parts[1], true);
            abort_if($value === false || base64_encode($value) !== $parts[1], 400);
            $metadata[$key] = $value;
        }
        $connection = $this->unsigned($metadata['connection_id'] ?? null);
        $directory = isset($metadata['directory_id']) ? $this->unsigned($metadata['directory_id']) : null;
        $name = $metadata['filename'] ?? '';
        abort_if($connection === 0 || $directory === 0 || $name === '' || strlen($name) > 255 || ! mb_check_encoding($name, 'UTF-8')
            || preg_match('~[\x00-\x1f\x7f/\\\\]~', $name) || in_array($name, ['.', '..'], true), 400);

        return new CreateResumableUploadData($length, $connection, $directory, $name, $raw);
    }

    public function requireEmptyBody(): void
    {
        $this->requireProtocol();
        abort_if($this->header('Content-Encoding') !== null, 400);
        $this->boundedBody(0);
    }

    public function offset(): int
    {
        return $this->unsigned($this->header('Upload-Offset'));
    }

    public function chunk(): string
    {
        $this->requireProtocol();
        abort_unless($this->header('Content-Type') === 'application/offset+octet-stream', 415);
        abort_if($this->header('Content-Encoding') !== null || $this->header('Upload-Concat') !== null, 400);

        $bytes = $this->boundedBody(PipelinedUploadSpool::MAX_CHUNK_BYTES);
        $checksum = $this->header('Upload-Checksum');
        if ($checksum !== null) {
            $parts = explode(' ', $checksum, 2);
            abort_unless(count($parts) === 2 && in_array($parts[0], ['sha1', 'sha256'], true), 400);
            $expected = base64_decode($parts[1], true);
            abort_unless(is_string($expected) && base64_encode($expected) === $parts[1]
                && strlen($expected) === ($parts[0] === 'sha1' ? 20 : 32), 400);
            abort_unless(hash_equals($expected, hash($parts[0], $bytes, true)), 460);
        }

        return $bytes;
    }

    private function unsigned(?string $value): int
    {
        abort_unless(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,18})$/D', $value) && (string) (int) $value === $value, 400);

        return (int) $value;
    }

    private function boundedBody(int $limit): string
    {
        $length = $this->header('Content-Length');
        if ($length !== null) {
            abort_if($this->unsigned($length) > $limit, $limit === 0 ? 400 : 413);
        }
        $stream = $this->getContent(true);
        $bytes = stream_get_contents($stream, $limit + 1);
        abort_if($bytes === false, 400);
        abort_if(strlen($bytes) > $limit, $limit === 0 ? 400 : 413);
        abort_if($length !== null && strlen($bytes) !== (int) $length, 400);

        return $bytes;
    }
}
