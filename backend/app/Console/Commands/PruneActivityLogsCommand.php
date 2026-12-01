<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\ActivityLog;

class PruneActivityLogsCommand extends Command
{
    protected $signature = 'activitylogs:prune';

    protected $description = 'Delete activity log entries older than 6 months';

    public function handle()
    {
        $deleted = ActivityLog::where('created_at', '<', now()->subMonths(6))->delete();

        $this->info("Pruned {$deleted} activity log entries older than 6 months.");
    }
}
