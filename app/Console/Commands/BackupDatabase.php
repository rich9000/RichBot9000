<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class BackupDatabase extends Command
{
    protected $signature = 'db:backup
                            {--restore= : Restore from a backup file (.sql.gz for MySQL/PostgreSQL, or .sqlite.gz)}
                            {--connection= : Database connection name}
                            {--path= : Backup directory (defaults to config database.backups.path)}
                            {--force : Skip confirmation when restoring}';

    protected $description = 'Back up the database to a directory outside the webroot, or restore from a backup file';

    public function handle(): int
    {
        $connection = $this->option('connection') ?: Config::get('database.default');
        $config = Config::get("database.connections.{$connection}");

        if (! is_array($config)) {
            $this->error("Unknown database connection [{$connection}].");

            return self::FAILURE;
        }

        $backupDir = $this->resolveBackupDirectory();

        if ($restorePath = $this->option('restore')) {
            return $this->restore($connection, $config, $backupDir, $this->resolveBackupFile($restorePath, $backupDir));
        }

        return $this->backup($connection, $config, $backupDir);
    }

    protected function backup(string $connection, array $config, string $backupDir): int
    {
        $this->ensureBackupDirectory($backupDir);

        $driver = $config['driver'] ?? null;
        $filename = $this->buildBackupFilename($config, $driver);
        $destination = $backupDir.DIRECTORY_SEPARATOR.$filename;

        $this->info("Backing up [{$connection}] ({$driver})…");

        match ($driver) {
            'mysql', 'mariadb' => $this->backupMysql($config, $destination),
            'pgsql' => $this->backupPgsql($config, $destination),
            'sqlite' => $this->backupSqlite($config, $destination),
            default => throw new RuntimeException("Unsupported database driver [{$driver}] for backup."),
        };

        $size = File::size($destination);
        $this->info('Backup written: '.$destination);
        $this->line('Size: '.$this->formatBytes($size));
        $this->comment('Restore with: php artisan db:backup --restore='.escapeshellarg($destination));

        return self::SUCCESS;
    }

    protected function restore(string $connection, array $config, string $backupDir, string $backupFile): int
    {
        if (! is_file($backupFile)) {
            $this->error("Backup file not found: {$backupFile}");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Restore will overwrite the current database. Continue?', false)) {
            $this->warn('Restore cancelled.');

            return self::FAILURE;
        }

        $driver = $config['driver'] ?? null;
        $this->warn("Restoring [{$connection}] from {$backupFile}");

        DB::purge($connection);

        match ($driver) {
            'mysql', 'mariadb' => $this->restoreMysql($config, $backupFile),
            'pgsql' => $this->restorePgsql($config, $backupFile),
            'sqlite' => $this->restoreSqlite($config, $backupFile),
            default => throw new RuntimeException("Unsupported database driver [{$driver}] for restore."),
        };

        $this->info('Restore completed.');

        return self::SUCCESS;
    }

    protected function backupMysql(array $config, string $destination): void
    {
        $this->assertCliAvailable('mysqldump');

        $database = $config['database'] ?? '';
        $host = $config['host'] ?? '127.0.0.1';
        $port = (string) ($config['port'] ?? '3306');
        $username = $config['username'] ?? 'root';
        $password = (string) ($config['password'] ?? '');

        $command = sprintf(
            'mysqldump --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF -h %s -P %s -u %s %s | gzip > %s',
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($database),
            escapeshellarg($destination),
        );

        $result = Process::timeout(3600)
            ->env(['MYSQL_PWD' => $password])
            ->run(['bash', '-c', $command]);

        if (! $result->successful() || ! is_file($destination) || File::size($destination) === 0) {
            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()) ?: 'mysqldump failed.');
        }
    }

    protected function restoreMysql(array $config, string $backupFile): void
    {
        $this->assertCliAvailable('mysql');

        if (! str_ends_with(strtolower($backupFile), '.sql.gz')) {
            throw new RuntimeException('MySQL restore expects a .sql.gz file produced by db:backup.');
        }

        $database = $config['database'] ?? '';
        $host = $config['host'] ?? '127.0.0.1';
        $port = (string) ($config['port'] ?? '3306');
        $username = $config['username'] ?? 'root';
        $password = (string) ($config['password'] ?? '');

        $command = sprintf(
            'gunzip -c %s | mysql -h %s -P %s -u %s %s',
            escapeshellarg($backupFile),
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($database),
        );

        $result = Process::timeout(3600)
            ->env(['MYSQL_PWD' => $password])
            ->run(['bash', '-c', $command]);

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()) ?: 'mysql restore failed.');
        }
    }

    protected function backupPgsql(array $config, string $destination): void
    {
        $this->assertCliAvailable('pg_dump');

        $database = $config['database'] ?? '';
        $host = $config['host'] ?? '127.0.0.1';
        $port = (string) ($config['port'] ?? '5432');
        $username = $config['username'] ?? 'postgres';

        $command = sprintf(
            'pg_dump --clean --if-exists --no-owner --no-acl -h %s -p %s -U %s %s | gzip > %s',
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($database),
            escapeshellarg($destination),
        );

        $result = Process::timeout(3600)
            ->env($this->pgsqlEnv($config))
            ->run(['bash', '-c', $command]);

        if (! $result->successful() || ! is_file($destination) || File::size($destination) === 0) {
            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()) ?: 'pg_dump failed.');
        }
    }

    protected function restorePgsql(array $config, string $backupFile): void
    {
        $this->assertCliAvailable('psql');

        if (! str_ends_with(strtolower($backupFile), '.sql.gz')) {
            throw new RuntimeException('PostgreSQL restore expects a .sql.gz file produced by db:backup.');
        }

        $database = $config['database'] ?? '';
        $host = $config['host'] ?? '127.0.0.1';
        $port = (string) ($config['port'] ?? '5432');
        $username = $config['username'] ?? 'postgres';

        $command = sprintf(
            'gunzip -c %s | psql -h %s -p %s -U %s -d %s -v ON_ERROR_STOP=1',
            escapeshellarg($backupFile),
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($database),
        );

        $result = Process::timeout(3600)
            ->env($this->pgsqlEnv($config))
            ->run(['bash', '-c', $command]);

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()) ?: 'psql restore failed.');
        }
    }

    protected function pgsqlEnv(array $config): array
    {
        $env = [];

        $password = (string) ($config['password'] ?? '');
        if ($password !== '') {
            $env['PGPASSWORD'] = $password;
        }

        $sslmode = $config['sslmode'] ?? null;
        if (is_string($sslmode) && $sslmode !== '') {
            $env['PGSSLMODE'] = $sslmode;
        }

        return $env;
    }

    protected function backupSqlite(array $config, string $destination): void
    {
        $source = $config['database'] ?? '';

        if ($source === ':memory:') {
            throw new RuntimeException('Cannot back up an in-memory SQLite database.');
        }

        if (! is_file($source)) {
            throw new RuntimeException("SQLite database file not found: {$source}");
        }

        $payload = gzencode((string) file_get_contents($source), 9);

        if ($payload === false || file_put_contents($destination, $payload) === false) {
            throw new RuntimeException('Failed to write SQLite backup.');
        }
    }

    protected function restoreSqlite(array $config, string $backupFile): void
    {
        $target = $config['database'] ?? '';

        if ($target === ':memory:') {
            throw new RuntimeException('Cannot restore into an in-memory SQLite database.');
        }

        if (! str_ends_with(strtolower($backupFile), '.sqlite.gz')) {
            throw new RuntimeException('SQLite restore expects a .sqlite.gz file produced by db:backup.');
        }

        $payload = gzdecode((string) file_get_contents($backupFile));

        if ($payload === false) {
            throw new RuntimeException('Failed to read SQLite backup.');
        }

        File::ensureDirectoryExists(dirname($target));

        if (file_put_contents($target, $payload) === false) {
            throw new RuntimeException("Failed to write SQLite database at {$target}");
        }
    }

    protected function resolveBackupDirectory(): string
    {
        $path = $this->option('path') ?: Config::get('database.backups.path');

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Backup path is not configured.');
        }

        $publicRoot = realpath(public_path());

        if ($publicRoot !== false) {
            $candidate = realpath($path) ?: $path;
            $normalizedPublic = rtrim(str_replace('\\', '/', $publicRoot), '/').'/';
            $normalizedCandidate = rtrim(str_replace('\\', '/', $candidate), '/').'/';

            if (str_starts_with($normalizedCandidate, $normalizedPublic)) {
                throw new RuntimeException('Backup directory must be outside the public webroot.');
            }
        }

        return $path;
    }

    protected function resolveBackupFile(string $path, string $backupDir): string
    {
        if ($path !== '' && $path[0] === DIRECTORY_SEPARATOR) {
            return $path;
        }

        if (str_contains($path, DIRECTORY_SEPARATOR) || str_contains($path, '/')) {
            return $path;
        }

        return $backupDir.DIRECTORY_SEPARATOR.$path;
    }

    protected function ensureBackupDirectory(string $backupDir): void
    {
        if (! is_dir($backupDir) && ! mkdir($backupDir, 0750, true) && ! is_dir($backupDir)) {
            throw new RuntimeException("Unable to create backup directory: {$backupDir}");
        }
    }

    protected function buildBackupFilename(array $config, ?string $driver): string
    {
        $database = (string) ($config['database'] ?? 'database');
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $database) ?: 'database';
        $timestamp = now()->format('Y-m-d_His');

        return match ($driver) {
            'mysql', 'mariadb', 'pgsql' => "{$safeName}_{$timestamp}.sql.gz",
            'sqlite' => "{$safeName}_{$timestamp}.sqlite.gz",
            default => "{$safeName}_{$timestamp}.dump",
        };
    }

    protected function assertCliAvailable(string $binary): void
    {
        $result = Process::run(['bash', '-c', 'command -v '.escapeshellarg($binary)]);

        if (! $result->successful()) {
            throw new RuntimeException("Required CLI tool not found: {$binary}");
        }
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 2).' MB';
    }
}
