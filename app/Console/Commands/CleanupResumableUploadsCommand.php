<?php

namespace App\Console\Commands;

use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Models\ResumableUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CleanupResumableUploadsCommand extends Command
{
    protected $signature = 'files:cleanup-resumable-uploads';

    protected $description = 'Retire expired and orphaned resumable ingress reservations';

    public function handle(ManageResumableUpload $uploads): int
    {
        $failed = 0;
        ResumableUpload::query()->where(function ($query): void {
            $query->where('state', 'retiring')->orWhere('expires_at', '<=', now())
                ->orWhereNotExists(fn ($q) => $q->selectRaw('1')->from('users')->whereColumn('users.id', 'resumable_uploads.user_id')->whereNull('deletion_requested_at'))
                ->orWhereNotExists(fn ($q) => $q->selectRaw('1')->from('telegram_connections')->whereColumn('telegram_connections.id', 'resumable_uploads.telegram_connection_id')->whereNull('deleted_at'));
        })->eachById(function (ResumableUpload $upload) use ($uploads, &$failed): void {
            try {
                $uploads->expire($upload->id);
            } catch (Throwable $error) {
                $failed++;
                Log::warning('Resumable upload cleanup failed.', ['upload_id' => $upload->id, 'exception_type' => $error::class]);
            }
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
