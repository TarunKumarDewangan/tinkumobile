<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Full database backup as a plain, restorable SQL file (gzip): every table's
 * CREATE statement followed by its rows as INSERTs — the same shape as
 * mysqldump, so it imports with phpMyAdmin, `mysql`, or `php artisan
 * backup:restore`. Every statement sits on its own line (newlines inside
 * values are escaped), which is what lets backup:restore replay it line by line.
 */
class DatabaseBackupService
{
    /** Throwaway tables that don't need to come back after a restore. */
    private const SKIP_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    private const ROWS_PER_SELECT = 1000;
    private const ROWS_PER_INSERT = 200;

    public function dir(): string
    {
        $dir = storage_path('app/private/backups');
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        return $dir;
    }

    /**
     * Write the backup. Returns ['path', 'tables', 'rows', 'bytes'].
     */
    public function create(?string $path = null): array
    {
        $conn = DB::connection();
        if ($conn->getDriverName() !== 'mysql') {
            throw new \RuntimeException('Database backup needs MySQL/MariaDB (this connection is ' . $conn->getDriverName() . ').');
        }
        $pdo = $conn->getPdo();
        $dbName = $conn->getDatabaseName();
        // Read TIMESTAMP columns in UTC — the file says SET time_zone='+00:00',
        // so reading them in the server's local zone would shift every time on restore.
        $prevTz = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
        $pdo->exec("SET time_zone = '+00:00'");
        $path ??= $this->dir() . '/tinkumobile-backup-' . now('Asia/Kolkata')->format('Y-m-d_His') . '.sql.gz';

        $gz = gzopen($path, 'wb6');
        if (!$gz) throw new \RuntimeException("Cannot write {$path}");

        $w = fn(string $s) => gzwrite($gz, $s);
        $w("-- TinkuMobile full database backup\n");
        $w("-- Database: {$dbName} | Created: " . now('Asia/Kolkata')->format('d-m-Y H:i:s') . " IST\n");
        $w("-- Restore: import into an EMPTY database (phpMyAdmin Import, or: gunzip < file.sql.gz | mysql -u USER -p DBNAME)\n");
        $w("SET NAMES utf8mb4;\n");
        $w("SET FOREIGN_KEY_CHECKS=0;\n");
        $w("SET UNIQUE_CHECKS=0;\n");
        $w("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        $w("SET time_zone='+00:00';\n");

        $tables = collect(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
            ->map(fn($r) => array_values((array) $r)[0])
            ->reject(fn($t) => in_array($t, self::SKIP_TABLES, true))
            ->values();

        $totalRows = 0;
        foreach ($tables as $table) {
            $q = '`' . str_replace('`', '``', $table) . '`';
            $create = (array) DB::selectOne("SHOW CREATE TABLE {$q}");
            $createSql = $create['Create Table'] ?? array_values($create)[1];
            $w("\nDROP TABLE IF EXISTS {$q};\n");
            $w(preg_replace('/\s*\n\s*/', ' ', $createSql) . ";\n");

            $columns = DB::select("SHOW COLUMNS FROM {$q}");
            $names = array_map(fn($c) => $c->Field, $columns);
            $binary = array_map(fn($c) => (bool) preg_match('/blob|binary/i', $c->Type), $columns);
            $pk = array_values(array_map(fn($c) => $c->Field, array_filter($columns, fn($c) => $c->Key === 'PRI')));
            $order = $pk ? ' ORDER BY ' . implode(', ', array_map(fn($c) => "`{$c}`", $pk)) : '';
            $colList = implode(', ', array_map(fn($c) => '`' . str_replace('`', '``', $c) . '`', $names));

            $offset = 0;
            $batch = [];
            while (true) {
                $rows = $pdo->query("SELECT * FROM {$q}{$order} LIMIT " . self::ROWS_PER_SELECT . " OFFSET {$offset}")
                    ->fetchAll(\PDO::FETCH_NUM);
                if (!$rows) break;
                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($row as $i => $v) {
                        if ($v === null) $vals[] = 'NULL';
                        elseif ($binary[$i]) $vals[] = $v === '' ? "''" : '0x' . bin2hex($v);
                        else $vals[] = $pdo->quote((string) $v);
                    }
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= self::ROWS_PER_INSERT) {
                        $w("INSERT INTO {$q} ({$colList}) VALUES " . implode(',', $batch) . ";\n");
                        $batch = [];
                    }
                }
                $totalRows += count($rows);
                $offset += self::ROWS_PER_SELECT;
                if (count($rows) < self::ROWS_PER_SELECT) break;
            }
            if ($batch) $w("INSERT INTO {$q} ({$colList}) VALUES " . implode(',', $batch) . ";\n");
        }

        $w("\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- end of backup\n");
        gzclose($gz);
        $pdo->exec('SET time_zone = ' . $pdo->quote($prevTz));

        return ['path' => $path, 'tables' => $tables->count(), 'rows' => $totalRows, 'bytes' => filesize($path)];
    }

    /**
     * Telegram bots can send files up to 50 MB. Split a bigger backup into
     * pieces (rejoin with: cat file.part1 file.part2 ... > file.sql.gz).
     */
    public function split(string $path, int $maxBytes = 45 * 1024 * 1024): array
    {
        if (filesize($path) <= $maxBytes) return [$path];
        $parts = [];
        $in = fopen($path, 'rb');
        $n = 1;
        while (!feof($in)) {
            $chunk = fread($in, $maxBytes);
            if ($chunk === '' || $chunk === false) break;
            $part = "{$path}.part{$n}";
            file_put_contents($part, $chunk);
            $parts[] = $part;
            $n++;
        }
        fclose($in);
        return $parts;
    }

    /**
     * A short fingerprint of the data: MySQL's CHECKSUM of every backed-up table.
     * Same fingerprint = nothing changed since, so a fresh backup can be skipped.
     * Login tokens are left out (they change on every request).
     */
    public function fingerprint(): string
    {
        $tables = collect(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
            ->map(fn($r) => array_values((array) $r)[0])
            ->reject(fn($t) => in_array($t, self::SKIP_TABLES, true) || $t === 'personal_access_tokens')
            ->values();
        if ($tables->isEmpty()) return '';
        $list = $tables->map(fn($t) => '`' . str_replace('`', '``', $t) . '`')->implode(', ');
        $rows = DB::select("CHECKSUM TABLE {$list}");
        return md5(collect($rows)->map(fn($r) => $r->Table . ':' . $r->Checksum)->implode('|'));
    }

    private function statePath(): string
    {
        return $this->dir() . '/last-backup.json';
    }

    /** What the last successful backup was: ['at' (ISO), 'file', 'mb', 'tables', 'rows', 'sent', 'fingerprint'] or null. */
    public function lastBackup(): ?array
    {
        $f = $this->statePath();
        if (!is_file($f)) return null;
        $data = json_decode((string) file_get_contents($f), true);
        return is_array($data) ? $data : null;
    }

    public function rememberBackup(array $state): void
    {
        file_put_contents($this->statePath(), json_encode($state, JSON_PRETTY_PRINT));
    }

    /** Keep only the newest $keep backups on the server. */
    public function prune(int $keep = 7): void
    {
        $files = glob($this->dir() . '/tinkumobile-backup-*.sql.gz') ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
            foreach (glob($old . '.part*') ?: [] as $p) @unlink($p);
        }
    }

    /**
     * Replay a backup made by create() into the current database.
     * Returns the number of statements run.
     */
    public function restore(string $path): int
    {
        $pdo = DB::connection()->getPdo();
        $in = gzopen($path, 'rb');
        if (!$in) throw new \RuntimeException("Cannot read {$path}");
        $count = 0;
        $stmt = '';
        while (!gzeof($in)) {
            $line = gzgets($in);
            if ($line === false) break;
            $stmt .= $line;
            // statements end with ";\n"; a line that doesn't is a very long line read in pieces
            if (!str_ends_with($stmt, "\n")) continue;
            $trim = trim($stmt);
            $stmt = '';
            if ($trim === '' || str_starts_with($trim, '--')) continue;
            $pdo->exec($trim);
            $count++;
        }
        gzclose($in);
        return $count;
    }
}
