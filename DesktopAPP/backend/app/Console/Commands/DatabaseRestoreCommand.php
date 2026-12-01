<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restore a backup made by backup:database into the CURRENT database.
 * Every table in the backup is dropped and recreated with the backed-up rows,
 * so this replaces today's data with the backup's. Dry run unless --force.
 */
class DatabaseRestoreCommand extends Command
{
    protected $signature = 'backup:restore {file : backup file name (in storage/app/private/backups) or full path} {--force : actually restore}';

    protected $description = 'Restore a full database backup (replaces the current data)';

    public function handle(DatabaseBackupService $backup): int
    {
        $file = $this->argument('file');
        $path = is_file($file) ? $file : $backup->dir() . '/' . basename($file);
        if (!is_file($path)) {
            $this->error("Backup not found: {$file}");
            $this->line('Backups on this server:');
            foreach (glob($backup->dir() . '/tinkumobile-backup-*.sql.gz') ?: [] as $f) $this->line('  ' . basename($f));
            return self::FAILURE;
        }

        $db = DB::connection()->getDatabaseName();
        $this->warn("This will REPLACE all data in database '{$db}' with the backup " . basename($path) . '.');
        if (!$this->option('force')) {
            $this->line('Dry run — nothing changed. Add --force to restore.');
            return self::SUCCESS;
        }

        $n = $backup->restore($path);
        $this->info("Restored: {$n} statements run.");
        return self::SUCCESS;
    }
}
