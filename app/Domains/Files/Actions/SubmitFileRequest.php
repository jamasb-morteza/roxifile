<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Data\SubmitFileRequestData;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Telegram\Enums\TelegramMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SubmitFileRequest
{
    public function __construct(private readonly ManageFileRequests $requests, private readonly UploadFile $uploads) {}

    public function resolve(string $token, bool $lock = false): object
    {
        $row = DB::table('file_requests')->where('token_hash', hash('sha256', $token))->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_if($row === null || $row->revoked_at !== null || now()->gte(Carbon::parse($row->expires_at)), 404);
        $this->requests->destination($row);

        return $row;
    }

    public function authorized(object $row, Request $request): bool
    {
        if ($row->password_hash === null) {
            return true;
        }
        $grant = $request->session()->get('file_request_grants.'.$row->id);

        return is_array($grant) && ($grant['until'] ?? 0) > now()->timestamp
            && hash_equals(hash('sha256', $row->password_hash), $grant['fingerprint'] ?? '');
    }

    public function unlock(string $token, Request $request, string $password): void
    {
        $row = $this->resolve($token);
        if ($row->password_hash === null || strlen($password) > 72 || ! Hash::check($password, $row->password_hash)) {
            throw ValidationException::withMessages(['password' => __('Incorrect share password.')]);
        }
        $request->session()->put('file_request_grants.'.$row->id, ['until' => now()->addHour()->timestamp, 'fingerprint' => hash('sha256', $row->password_hash)]);
    }

    public function maximumBytes(object $row): int
    {
        [, , $source] = $this->requests->destination($row);

        return max(0, min($this->perFileLimit($row, $source->method), $row->max_total_bytes - $row->submitted_bytes));
    }

    private function perFileLimit(object $row, TelegramMethod $method): int
    {
        return min((int) $row->max_file_bytes, (int) config('telegram.storage.max_upload_kib', 204800) * 1024,
            $method === TelegramMethod::Bot ? 20 * 1024 ** 2 : PHP_INT_MAX);
    }

    private function assertLimits(object $row, int $size, TelegramMethod $method): void
    {
        $max = $this->perFileLimit($row, $method);
        if ($row->submission_count >= $row->max_files || $size > $max || $size > $row->max_total_bytes - $row->submitted_bytes) {
            throw ValidationException::withMessages(['file' => __('This file exceeds the remaining request limits.')]);
        }
    }

    public function submit(string $token, Request $request, SubmitFileRequestData $data): array
    {
        $row = $this->resolve($token);
        abort_unless($this->authorized($row, $request), 403);
        [$owner, $directory, $connection] = $this->requests->destination($row);
        $size = (int) $data->file->getSize();
        $filename = $data->file->getClientOriginalName();
        if ($size < 1 || mb_strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filename)) {
            throw ValidationException::withMessages(['file' => __('Select a nonempty file with a valid filename.')]);
        }
        $this->assertLimits($row, $size, $connection->method);
        $receipt = bin2hex(random_bytes(32));

        $operation = $this->uploads->handle($owner, new UploadFileData($data->file, $connection, $directory->id),
            authorizeReservation: function () use ($token, $request, $row, $directory, $connection, $size): void {
                // UploadFile holds the owner lock before this callback. Revoke, edit and reservation serialize on that lock.
                $current = $this->resolve($token, true);
                abort_unless($this->authorized($current, $request), 403);
                [, $target, $source] = $this->requests->destination($current);
                abort_unless($current->id === $row->id && $target->id === $directory->id && $source->id === $connection->id, 409);
                $this->assertLimits($current, $size, $source->method);
            },
            onReserved: function (FileOperation $operation) use ($row, $data, $size, $filename, $receipt): void {
                DB::table('file_requests')->where('id', $row->id)->update([
                    'submission_count' => DB::raw('submission_count + 1'),
                    'submitted_bytes' => DB::raw('submitted_bytes + '.(int) $size), 'updated_at' => now(),
                ]);
                DB::table('file_request_submissions')->insert([
                    'file_request_id' => $row->id, 'file_id' => $operation->file_id, 'file_operation_id' => $operation->id,
                    'receipt_hash' => hash('sha256', $receipt), 'sender_name' => $data->senderName,
                    'filename' => $filename, 'size' => $size, 'created_at' => now(),
                ]);
            },
        );

        return ['receipt' => $receipt, 'status' => $operation->status->value];
    }

    public function status(string $token, string $receipt, Request $request): array
    {
        $row = $this->resolve($token);
        abort_unless($this->authorized($row, $request), 403);
        $submission = DB::table('file_request_submissions as s')->leftJoin('file_operations as o', fn ($join) => $join->on('o.id', '=', 's.file_operation_id')->where('o.user_id', $row->user_id))
            ->where('s.file_request_id', $row->id)->where('s.receipt_hash', hash('sha256', $receipt))->first(['o.status', 'o.progress']);
        abort_if($submission === null, 404);

        return ['status' => $submission->status ?? 'unavailable', 'progress' => (int) ($submission->progress ?? 0)];
    }
}
