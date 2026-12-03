<?php

namespace App\Console\Commands;

use App\Domains\Files\Services\ResumableUploadAdmission;
use Illuminate\Console\Command;

final class ResumableUploadAdmissionCommand extends Command
{
    protected $signature = 'files:tus-admission {action=status : status, pause or resume} {--json : Output aggregate state as JSON}';

    protected $description = 'Control new native TUS reservations without stopping existing transfers or recovery';

    public function handle(ResumableUploadAdmission $admission): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['status', 'pause', 'resume'], true)) {
            $this->error('Expected status, pause or resume.');

            return self::INVALID;
        }
        if ($action !== 'status') {
            $admission->setPaused($action === 'pause');
        }
        $status = $admission->status();
        if ($this->option('json')) {
            $this->line(json_encode($status, JSON_THROW_ON_ERROR));
        } else {
            $this->info('New TUS reservations: '.($status['admission_paused'] ? 'PAUSED' : 'OPEN'));
            $this->line('Drain complete: '.($status['drained'] ? 'yes' : 'no'));
            $this->table(['Metric', 'Count'], array_map(fn ($key) => [$key, $status[$key]], ['pending', 'receiving', 'forwarding', 'uncertain', 'needs_review', 'cleanup', 'active_leases', 'receipts']));
        }

        return self::SUCCESS;
    }
}
