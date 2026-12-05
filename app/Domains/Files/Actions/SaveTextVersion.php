<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\ChangeFileVersionData;
use App\Domains\Files\Data\SaveTextVersionData;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Files\Enums\FileOperationType;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveTextVersion
{
    public const MAX_BYTES = 256 * 1024;

    private const EXTENSIONS = ['txt', 'md', 'markdown', 'json', 'csv', 'tsv', 'log', 'ini', 'conf', 'toml', 'yaml', 'yml', 'xml', 'html', 'htm', 'css', 'js', 'ts', 'jsx', 'tsx', 'php', 'py', 'rs', 'sh', 'bash', 'sql', 'vue', 'go', 'c', 'h', 'cpp', 'java', 'rb'];

    public function __construct(private readonly UploadFile $uploads, private readonly ManageFileVersions $versions) {}

    /** @return array{operation_id:int,file_id:int|null,status:string,published:bool} */
    public function reserve(User $user, File $file, SaveTextVersionData $data): array
    {
        $size = (int) $data->file->getSize();
        $path = $data->file->getRealPath();
        if (! $data->file->isValid() || $size < 1 || $size > self::MAX_BYTES || ! is_string($path)) {
            $this->invalid();
        }
        $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($bytes) || strlen($bytes) !== $size || ! mb_check_encoding($bytes, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $bytes)) {
            $this->invalid();
        }
        $checksum = hash('sha256', $bytes);
        unset($bytes);

        return DB::transaction(function () use ($user, $file, $data, $checksum): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = FileOperation::query()->where('user_id', $user->id)->where('operation', FileOperationType::Upload)
                ->where('metadata->text_edit->request_id', $data->requestId)->first();
            if ($existing !== null) {
                $edit = $existing->metadata['text_edit'];
                abort_unless($edit['base_file_id'] === $file->id && $edit['revision'] === $data->expectedRevision &&
                    $edit['base_checksum'] === $data->expectedChecksum && $edit['checksum'] === $checksum &&
                    ($existing->metadata['original_name'] ?? null) === $data->file->getClientOriginalName(), 409);

                return $this->receipt($existing);
            }

            $base = File::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($file->id);
            $history = $this->versions->history($user, $base);
            abort_unless($history['revision'] === $data->expectedRevision && $history['current_file_id'] === $base->id &&
                $base->checksum === $data->expectedChecksum, 409, __('Version history changed. Refresh and try again.'));
            if (! $history['can_append'] || ! $this->editable($base) || $checksum === $base->checksum ||
                $data->file->getClientOriginalName() !== $base->name) {
                $this->invalid();
            }
            if ($base->directory_id !== null) {
                Directory::query()->where('user_id', $user->id)->where('purging', false)->lockForUpdate()->findOrFail($base->directory_id);
            }
            $operation = $this->uploads->handle($user, new UploadFileData($data->file, $base->connection, $base->directory_id),
                onReserved: function (FileOperation $operation) use ($data, $base, $checksum): void {
                    $operation->update(['metadata' => [...$operation->metadata, 'text_edit' => [
                        'request_id' => $data->requestId, 'base_file_id' => $base->id, 'base_checksum' => $data->expectedChecksum,
                        'revision' => $data->expectedRevision, 'checksum' => $checksum,
                    ]]]);
                }, forceRetainSource: true);

            return $this->receipt($operation);
        });
    }

    /** @return array{operation_id:int,file_id:int|null,status:string,published:bool} */
    public function publish(User $user, File $file, int $operationId): array
    {
        return DB::transaction(function () use ($user, $file, $operationId): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $operation = FileOperation::query()->where('user_id', $user->id)->where('operation', FileOperationType::Upload)
                ->lockForUpdate()->findOrFail($operationId);
            $edit = $operation->metadata['text_edit'] ?? null;
            abort_unless(is_array($edit) && $edit['base_file_id'] === $file->id, 404);
            abort_unless($operation->status === FileOperationStatus::Completed && $operation->file_id !== null, 409);
            if (isset($edit['published_revision'])) {
                return $this->receipt($operation);
            }
            $base = File::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($file->id);
            $target = File::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($operation->file_id);
            abort_unless($base->checksum === $edit['base_checksum'] && $target->checksum === $edit['checksum'], 409);
            $history = $this->versions->change($user, $base, new ChangeFileVersionData($target->id, $edit['revision'], $base->id, 'append'));
            $edit['published_revision'] = $history['revision'];
            $operation->update(['metadata' => [...$operation->metadata, 'text_edit' => $edit]]);

            return $this->receipt($operation);
        });
    }

    private function editable(File $file): bool
    {
        return $file->size > 0 && $file->size <= self::MAX_BYTES &&
            is_string($file->checksum) && preg_match('/^[a-f0-9]{64}$/D', $file->checksum) &&
            (str_starts_with($file->mime_type, 'text/') || in_array($file->mime_type, ['application/json', 'application/xml', 'application/javascript', 'application/x-httpd-php', 'application/x-sh', 'application/x-shellscript', 'application/x-yaml'], true)) &&
            in_array(strtolower(pathinfo($file->name, PATHINFO_EXTENSION)), self::EXTENSIONS, true) &&
            ! preg_match('~[\x00-\x1f\x7f/\\\\]~u', $file->name);
    }

    /** @return array{operation_id:int,file_id:int|null,status:string,published:bool} */
    private function receipt(FileOperation $operation): array
    {
        return ['operation_id' => $operation->id, 'file_id' => $operation->file_id, 'status' => $operation->status->value,
            'published' => isset($operation->metadata['text_edit']['published_revision'])];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file' => __('Only supported non-empty UTF-8 text files up to 256 KiB can be edited.')]);
    }
}
