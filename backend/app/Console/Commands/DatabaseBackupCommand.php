<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackupService;
use App\Services\TelegramService;
use Illuminate\Console\Command;

/**
 * Nightly full database backup → Telegram channel.
 * The file is a gzip'd SQL dump that restores the database exactly as it was
 * (phpMyAdmin Import, `mysql`, or `php artisan backup:restore`).
 */
class DatabaseBackupCommand extends Command
{
    protected $signature = 'backup:database {--no-send : only write the file on the server, don\'t send it to Telegram}';

    protected $description = 'Full restorable database backup, sent to the Telegram channel';

    public function handle(DatabaseBackupService $backup, TelegramService $telegram): int
    {
        $started = microtime(true);
        try {
            $info = $backup->create();
        } catch (\Throwable $e) {
            $this->error('Backup failed: ' . $e->getMessage());
            $telegram->sendToOwner("⚠️ *Database backup FAILED*\n" . $e->getMessage());
            return self::FAILURE;
        }

        $mb = number_format($info['bytes'] / 1048576, 2);
        $name = basename($info['path']);
        $this->info("Backup written: {$name} ({$mb} MB, {$info['tables']} tables, {$info['rows']} rows)");

        if (!$this->option('no-send')) {
            $parts = $backup->split($info['path']);
            $when = now('Asia/Kolkata')->format('d-m-Y h:i A');
            $sentAll = true;
            foreach ($parts as $i => $part) {
                $label = count($parts) > 1 ? ' (part ' . ($i + 1) . ' of ' . count($parts) . ')' : '';
                $caption = "🗄️ TinkuMobile full backup{$label}\n"
                    . "📅 {$when} IST\n"
                    . "📦 {$info['tables']} tables, {$info['rows']} rows, {$mb} MB\n"
                    . (count($parts) > 1
                        ? "Join the parts first: cat {$name}.part1 {$name}.part2 … > {$name}\n"
                        : '')
                    . "♻️ Restore into an EMPTY database: phpMyAdmin → Import this file, or php artisan backup:restore {$name} --force";
                $ok = $telegram->sendFileToChannel($part, basename($part), $caption);
                $sentAll = $sentAll && $ok;
                $this->line(($ok ? 'Sent ' : 'FAILED to send ') . basename($part));
            }
            foreach ($parts as $part) {
                if ($part !== $info['path']) @unlink($part);
            }
            if (!$sentAll) {
                $telegram->sendToOwner("⚠️ *Database backup made but could not be sent to Telegram.*\nIt is on the server: storage/app/private/backups/{$name}");
            }
        }

        $backup->prune(7);
        $this->info('Done in ' . round(microtime(true) - $started, 1) . 's');
        return self::SUCCESS;
    }
}
