<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-2: production runs on SQLite, where bidding stays available under contention only with WAL, a busy timeout and
 * IMMEDIATE transactions (see config/database.php). The deploy runs this after the site is back up: a FAIL turns the
 * deploy run red without taking the site down. Other drivers have real row locks and pass.
 */
class CheckDatabaseSettings extends Command
{
    protected $signature = 'auction:db-check';

    protected $description = 'Check the database is set up for concurrent bidding (SQLite: WAL, busy timeout, IMMEDIATE transactions)';

    public function handle(): int
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $this->line("driver: {$driver}");

        if ($driver !== 'sqlite') {
            $this->info('OK: this driver has row locks.');

            return self::SUCCESS;
        }

        $journal = strtolower((string) ($connection->selectOne('PRAGMA journal_mode')->journal_mode ?? ''));
        $timeout = (int) ($connection->selectOne('PRAGMA busy_timeout')->timeout ?? 0);
        $mode = strtoupper((string) config('database.connections.'.$connection->getName().'.transaction_mode', 'DEFERRED'));

        $checks = [
            'journal_mode is wal' => [$journal === 'wal' || $connection->getDatabaseName() === ':memory:', $journal],
            'busy_timeout is at least 1000 ms' => [$timeout >= 1000, $timeout.' ms'],
            'transaction_mode is IMMEDIATE' => [$mode === 'IMMEDIATE', $mode],
        ];

        $failed = 0;
        foreach ($checks as $label => [$ok, $actual]) {
            $this->line(($ok ? 'OK    ' : 'FAIL  ').$label." (now: {$actual})");
            $failed += $ok ? 0 : 1;
        }

        if ($failed > 0) {
            $this->error('Concurrent bids can fail with "database is locked". Remove any DB_JOURNAL_MODE, DB_BUSY_TIMEOUT or DB_TRANSACTION_MODE override from .env, then php artisan config:cache.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
