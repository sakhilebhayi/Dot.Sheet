<?php

namespace App\Console\Commands;

use App\Models\BackupPruneProposal;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class RunBackupCommand extends Command
{
    protected $signature = 'ops:backup
        {--retention-days= : How many days of backups to retain}
        {--skip-db : Skip database backup}
        {--skip-files : Skip storage file backup}';

    protected $description = 'Create a timestamped backup scaffold for database and storage files';

    /** Whether this run should have copied the database and did not. */
    private bool $databaseMissing = false;

    public function handle(): int
    {
        $retentionDays = (int) ($this->option('retention-days') ?: config('sheet.backup_retention_days', 14));
        $retentionDays = max(1, $retentionDays);

        $backupRoot = storage_path('app/backups');
        $timestamp = now()->format('Ymd_His');
        $backupPath = $backupRoot.DIRECTORY_SEPARATOR.$timestamp;

        File::ensureDirectoryExists($backupPath);

        $this->info("Creating backup at: {$backupPath}");

        if (! $this->option('skip-files')) {
            $this->backupStorageFiles($backupPath);
        }

        if (! $this->option('skip-db')) {
            $this->backupDatabase($backupPath);
        }

        $this->writeManifest($backupPath);
        $this->pruneOldBackups($backupRoot, $retentionDays);

        $this->newLine();
        if ($this->databaseMissing) {
            $this->error('This backup has NO copy of the database.');

            return self::FAILURE;
        }

        $this->info('Backup process complete.');

        return self::SUCCESS;
    }

    private function backupStorageFiles(string $backupPath): void
    {
        $storageAppPath = storage_path('app');
        $destinationRoot = $backupPath.DIRECTORY_SEPARATOR.'files';

        File::ensureDirectoryExists($destinationRoot);

        $candidateDirs = ['exports', 'imports', 'spreadsheets'];
        $copied = 0;

        foreach ($candidateDirs as $dir) {
            $source = $storageAppPath.DIRECTORY_SEPARATOR.$dir;
            if (! File::isDirectory($source)) {
                continue;
            }

            $destination = $destinationRoot.DIRECTORY_SEPARATOR.$dir;
            File::copyDirectory($source, $destination);
            $copied++;

            $this->line("Copied storage/app/{$dir}");
        }

        if ($copied === 0) {
            $this->warn('No known storage directories found to back up (exports/imports/spreadsheets).');
        }
    }

    private function backupDatabase(string $backupPath): void
    {
        $connectionName = config('database.default');
        $connection = config("database.connections.{$connectionName}");

        if (! is_array($connection)) {
            $this->databaseMissing = true;
            $this->error('Database backup failed: the connection has no settings.');

            return;
        }

        $driver = (string) ($connection['driver'] ?? '');
        $sqlPath = $backupPath.DIRECTORY_SEPARATOR.'database.sql';

        try {
            match ($driver) {
                'mysql', 'mariadb' => $this->runMariadbDump($connection, $backupPath),
                'pgsql' => $this->runPgsqlDump($connection, $sqlPath),
                'sqlite' => $this->copySqliteFile($connection, $backupPath),
                default => throw new RuntimeException("there is no copy method for the database driver [{$driver}]."),
            };
        } catch (Throwable $e) {
            $this->databaseMissing = true;
            $this->error('Database backup failed: '.$e->getMessage());
            // Half a copy must not be taken for a whole one.
            File::delete([$sqlPath, $sqlPath.'.gz', $backupPath.DIRECTORY_SEPARATOR.'database.sqlite']);
        }
    }

    /** The same checked copy a deploy makes: read back to the end, with every table in it, or no copy at all. */
    private function runMariadbDump(array $connection, string $backupPath): void
    {
        $target = $backupPath.DIRECTORY_SEPARATOR.'database.sql.gz';
        $process = new Process([(new PhpExecutableFinder)->find() ?: 'php', base_path('scripts/deploy/mariadb-copy.php')], base_path(), [
            'DEPLOY_PATH' => base_path(),
            'OUT' => $target,
            'DB_CONNECTION' => 'mariadb',
            'DB_DATABASE' => (string) ($connection['database'] ?? ''),
            'DB_USERNAME' => (string) ($connection['username'] ?? ''),
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'DB_HOST' => (string) ($connection['host'] ?? ''),
            'DB_PORT' => (string) ($connection['port'] ?? ''),
            'DB_SOCKET' => (string) ($connection['unix_socket'] ?? ''),
        ]);
        $process->setTimeout(600);
        if ($process->run() !== 0) {
            throw new RuntimeException(trim($process->getErrorOutput()) ?: 'the copy could not be made');
        }

        $this->line('Created database.sql.gz ('.trim($process->getOutput()).' tables, read back to the end)');
    }

    private function runPgsqlDump(array $connection, string $sqlPath): void
    {
        $database = (string) ($connection['database'] ?? '');
        $username = (string) ($connection['username'] ?? '');
        $password = (string) ($connection['password'] ?? '');
        $host = (string) ($connection['host'] ?? '127.0.0.1');
        $port = (string) ($connection['port'] ?? '5432');

        if ($database === '' || $username === '') {
            throw new RuntimeException('the PostgreSQL credentials are incomplete.');
        }

        $command = [
            'pg_dump',
            '--host='.$host,
            '--port='.$port,
            '--username='.$username,
            '--format=plain',
            '--no-owner',
            '--no-privileges',
            '--file='.$sqlPath,
            $database,
        ];

        $process = new Process($command, base_path(), ['PGPASSWORD' => $password]);
        $process->setTimeout(300);
        $process->mustRun();

        $this->line('Created database.sql via pg_dump');
    }

    private function copySqliteFile(array $connection, string $backupPath): void
    {
        $databasePath = (string) ($connection['database'] ?? '');

        if ($databasePath === '') {
            throw new RuntimeException('the SQLite database path is missing.');
        }

        if (! Str::startsWith($databasePath, ['/'])) {
            $databasePath = database_path($databasePath);
        }

        if (! File::exists($databasePath)) {
            throw new RuntimeException('the SQLite database file was not found.');
        }

        $target = $backupPath.DIRECTORY_SEPARATOR.'database.sqlite';

        // SQLite's online backup API gives a consistent copy even while the app
        // is writing. A plain file copy of a live database in write-ahead-log
        // mode can miss recent commits or be torn.
        if (class_exists(\SQLite3::class)) {
            $from = new \SQLite3($databasePath, SQLITE3_OPEN_READONLY);
            $to = new \SQLite3($target);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                throw new RuntimeException('SQLite backup API reported failure.');
            }

            $this->line('Copied SQLite database file (online backup API)');

            return;
        }

        File::copy($databasePath, $target);
        $this->line('Copied SQLite database file');
    }

    private function writeManifest(string $backupPath): void
    {
        $manifest = [
            'created_at' => now()->toIso8601String(),
            'app_env' => config('app.env'),
            'app_url' => config('app.url'),
            'database_connection' => config('database.default'),
            'notes' => 'Backup scaffold generated by ops:backup. Validate restore steps before production use.',
        ];

        File::put(
            $backupPath.DIRECTORY_SEPARATOR.'manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    private function pruneOldBackups(string $backupRoot, int $retentionDays): void
    {
        if (! File::isDirectory($backupRoot)) {
            return;
        }

        $cutoff = now()->subDays($retentionDays)->getTimestamp();

        foreach (File::directories($backupRoot) as $directory) {
            $lastModified = File::lastModified($directory);

            if ($lastModified >= $cutoff) {
                continue;
            }

            $hasPendingProposal = BackupPruneProposal::where('backup_path', $directory)
                ->where('status', 'pending')
                ->exists();

            if ($hasPendingProposal) {
                continue;
            }

            BackupPruneProposal::create([
                'backup_path' => $directory,
                'backup_created_at' => Carbon::createFromTimestamp($lastModified),
                'status' => 'pending',
            ]);

            $this->line('Proposed pruning old backup (awaiting operator approval): '.basename($directory));
        }
    }
}
