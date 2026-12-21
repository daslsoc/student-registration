<?php

namespace App\Services;

use App\Exceptions\YearEndBackupException;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Takes the pre-roll-over backup: a mysqldump of the family tables and the same
 * CSV the admin download produces. Bound in the container so tests can fake it.
 *
 * Writes {database}-{stamp}.sql and families-{stamp}.csv into $directory,
 * both chmod 0600. Any failure removes what was partly written and throws, so
 * the caller can stop before it changes anything.
 */
class YearEndBackup
{
    /**
     * Tables in the SQL dump. payment_overrides is optional (it only exists on
     * databases that have run its migration); the rest must exist.
     */
    private const TABLES = [
        'parents',
        'children',
        'payments',
        'enrolments',
        'settings',
        'student_number_trackers',
    ];

    public function __construct(private FamilyCsvExporter $exporter) {}

    /**
     * @return array{sql: string, csv: string} absolute paths of the files written
     *
     * @throws YearEndBackupException when either file cannot be written
     */
    public function run(string $directory, string $stamp): array
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        $sqlPath = $directory.DIRECTORY_SEPARATOR.$database.'-'.$stamp.'.sql';
        $csvPath = $directory.DIRECTORY_SEPARATOR.'families-'.$stamp.'.csv';

        try {
            $this->dumpSql($sqlPath);
            $this->writeCsv($csvPath);
        } catch (Throwable $e) {
            foreach ([$sqlPath, $csvPath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            throw $e;
        }

        return ['sql' => $sqlPath, 'csv' => $csvPath];
    }

    private function dumpSql(string $path): void
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        if (($config['driver'] ?? null) !== 'mysql') {
            throw new YearEndBackupException('The year-end SQL backup only supports MySQL.');
        }

        $tables = self::TABLES;
        if (Schema::hasTable('payment_overrides')) {
            $tables[] = 'payment_overrides';
        }

        // The password goes in MYSQL_PWD, never on the command line where `ps`
        // could show it. Symfony Process merges this with the inherited environment,
        // so PATH is kept.
        $process = new Process([
            config('custom.mysqldump_path'),
            '--single-transaction',
            '--no-tablespaces',
            '--host='.$config['host'],
            '--port='.$config['port'],
            '--user='.$config['username'],
            '--result-file='.$path,
            $config['database'],
            ...$tables,
        ], null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')], null, 600);

        $process->run();

        if (! $process->isSuccessful()) {
            throw new YearEndBackupException('mysqldump failed: '.trim($process->getErrorOutput()));
        }

        chmod($path, 0600);
    }

    private function writeCsv(string $path): void
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            throw new YearEndBackupException("Could not open {$path} for writing.");
        }

        try {
            $this->exporter->write($handle);
        } finally {
            fclose($handle);
        }

        chmod($path, 0600);
    }
}
