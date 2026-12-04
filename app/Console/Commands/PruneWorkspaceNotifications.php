<?php

namespace App\Console\Commands;

use App\Domains\Files\Notifications\WorkspaceActivityNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneWorkspaceNotifications extends Command
{
    protected $signature = 'workspaces:prune-notifications';

    protected $description = 'Retire a bounded batch of workspace notifications older than 90 days';

    public function handle(): int
    {
        $cutoff = now()->subDays(90);
        $ids = DB::table('notifications')->where('type', WorkspaceActivityNotification::TYPE)
            ->where('created_at', '<', $cutoff)->orderBy('created_at')->orderBy('id')->limit(1000)->pluck('id');
        $count = DB::table('notifications')->where('type', WorkspaceActivityNotification::TYPE)
            ->where('created_at', '<', $cutoff)->whereIn('id', $ids)->delete();
        $this->info("Retired {$count} expired workspace notifications.");

        return self::SUCCESS;
    }
}
