<?php

namespace App\Console\Commands;

use App\Domains\Telegram\Actions\RecordTransferMetrics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class TelegramTransferMetricsCommand extends Command
{
    protected $signature = 'telegram:transfer-metrics {--prune}';

    protected $description = 'Sample worker transfer metrics or prune expired history';

    public function handle(RecordTransferMetrics $metrics): int
    {
        // A running scheduler can load this command before deployment has
        // applied its additive migration. Do not fail a scheduler tick.
        if (! Schema::hasTable('telegram_transfer_metrics')) {
            $this->warn('Transfer metrics migration has not been applied.');

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            $this->info('Pruned '.$metrics->prune().' samples.');
        } else {
            $metrics->handle();
        }

        return self::SUCCESS;
    }
}
