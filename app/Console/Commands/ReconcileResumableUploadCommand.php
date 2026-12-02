<?php

namespace App\Console\Commands;

use App\Domains\Files\Actions\ManageResumableUpload;
use Illuminate\Console\Command;

class ReconcileResumableUploadCommand extends Command
{
    protected $signature = 'files:reconcile-resumable-upload {upload : UUID of a needs_review native upload}';

    protected $description = 'Schedule bounded read-only reconciliation of an uncertain publication; never resend or discard it';

    public function handle(ManageResumableUpload $uploads): int
    {
        $id = $this->argument('upload');
        if (! is_string($id) || ! $uploads->requestPublicationReconciliation($id)) {
            $this->error('Upload is not eligible for reconciliation or candidate flags are disabled.');

            return self::FAILURE;
        }
        $this->info('Read-only publication reconciliation queued for the Telegram worker.');

        return self::SUCCESS;
    }
}
