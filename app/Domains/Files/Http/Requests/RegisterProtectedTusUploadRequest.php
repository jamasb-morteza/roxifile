<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\CreateResumableUploadData;
use Illuminate\Foundation\Http\FormRequest;

class RegisterProtectedTusUploadRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        abort_unless(config('resumable-upload.enabled') && config('resumable-upload.allow_encrypted'), 404);
        abort_unless($this->header('Tus-Resumable') === '1.0.0', 412);
        abort_unless($this->isJson(), 415);
        abort_if($this->header('Content-Encoding') !== null || $this->header('Upload-Defer-Length') !== null
            || $this->header('Upload-Concat') !== null, 400);
        $length = $this->header('Content-Length');
        if ($length !== null) {
            abort_unless(preg_match('/^(0|[1-9][0-9]{0,18})$/D', $length) && (string) (int) $length === $length, 400);
            abort_if((int) $length > 128 * 1024, 413);
        }
        $bytes = $this->getContent();
        abort_if(strlen($bytes) > 128 * 1024, 413);
        abort_if($length !== null && strlen($bytes) !== (int) $length, 400);
        // Reject malformed JSON or a top-level list before field validation.
        try {
            $decoded = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400);
        }
        abort_unless($decoded instanceof \stdClass, 400);

        abort_if($this->query->count() !== 0 || array_diff(array_keys($this->json()->all()), [
            'length', 'connection_id', 'directory_id', 'filename', 'encryption_header', 'expected_sha256', 'protected_metadata', 'plaintext_mime',
        ]) !== [], 400);
    }

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'length' => ['required', 'integer', 'min:80'],
            'connection_id' => ['required', 'integer', 'min:1'],
            'directory_id' => ['nullable', 'integer', 'min:1'],
            'filename' => ['required', 'string', 'max:255', 'not_regex:~[\x00-\x1f\x7f/\\\\]~'],
            'encryption_header' => ['required', 'string', 'size:88'],
            'expected_sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'protected_metadata' => ['nullable', 'array:version,salt,iv,ciphertext'],
            'protected_metadata.version' => ['required_with:protected_metadata', 'integer', 'in:1'],
            'protected_metadata.salt' => ['required_with:protected_metadata', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/D'],
            'protected_metadata.iv' => ['required_with:protected_metadata', 'string', 'regex:/^[A-Za-z0-9+\/]{16}$/D'],
            'protected_metadata.ciphertext' => ['required_with:protected_metadata', 'string', 'min:24', 'max:100000', 'regex:/^[A-Za-z0-9+\/]+={0,2}$/D'],
            'plaintext_mime' => ['nullable', 'string', 'max:255', 'regex:/^[a-zA-Z0-9!#$&^_.+\-]+\/[a-zA-Z0-9!#$&^_.+\-]+$/D'],
        ];
    }

    public function toDto(): CreateResumableUploadData
    {
        $data = $this->validated();
        $name = $data['filename'];
        abort_if(strlen($name) > 255 || ! mb_check_encoding($name, 'UTF-8') || in_array($name, ['.', '..'], true), 400);
        $metadata = $data['protected_metadata'] ?? null;
        if ($metadata !== null) {
            $metadata['version'] = (int) $metadata['version'];
            foreach (['salt', 'iv', 'ciphertext'] as $field) {
                $decoded = base64_decode($metadata[$field], true);
                abort_unless(is_string($decoded) && base64_encode($decoded) === $metadata[$field], 422);
            }
        }

        return new CreateResumableUploadData(
            length: (int) $data['length'], connectionId: (int) $data['connection_id'],
            directoryId: isset($data['directory_id']) ? (int) $data['directory_id'] : null,
            filename: $name, metadata: '', encryptionHeader: $data['encryption_header'],
            expectedSha256: $data['expected_sha256'], protectedMetadata: $metadata,
            plaintextMime: $data['plaintext_mime'] ?? null,
        );
    }
}
