<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-2: a consistent copy of the SQLite database, taken by the deploy after maintenance mode starts and before
 * migrations run. The rollback tar copies the live file byte by byte, which can catch a half-written page; VACUUM INTO
 * writes a transactionally consistent copy, and the copy is integrity-checked before it is trusted.
 * Prints the path of the copy as its last line. Keeps the newest --keep copies in the target folder.
 */
class SnapshotDatabase extends Command
{
    protected $signature = 'auction:db-snapshot {dir : Folder for the copy (outside the web root)} {--keep=5 : How many copies to keep}';

    protected $description = 'Write a consistent, integrity-checked copy of the SQLite database (deploy restore point)';

    public function handle(): int
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite') {
            $this->warn('Not SQLite ('.$connection->getDriverName().'): take a database backup with the provider tools instead.');

            return self::SUCCESS;
        }

        $dir = rtrim((string) $this->argument('dir'), '/');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true)) {
            $this->error("Cannot create {$dir}.");

            return self::FAILURE;
        }

        $target = $dir.'/dot-auction-db-'.gmdate('Ymd\THis\Z').'.sqlite';
        if (file_exists($target)) {
            $this->error("{$target} already exists.");

            return self::FAILURE;
        }

        $connection->statement('VACUUM INTO ?', [$target]);
        @chmod($target, 0600);

        $check = new \PDO('sqlite:'.$target);
        $result = (string) $check->query('PRAGMA integrity_check')->fetchColumn();
        $check = null;

        if ($result !== 'ok') {
            $this->error("The copy failed its integrity check: {$result}");

            return self::FAILURE;
        }

        $copies = glob($dir.'/dot-auction-db-*.sqlite') ?: [];
        rsort($copies);
        foreach (array_slice($copies, max(1, (int) $this->option('keep'))) as $old) {
            @unlink($old);
        }

        $this->line('integrity_check: ok, '.number_format((int) filesize($target)).' bytes');
        $this->line($target);

        return self::SUCCESS;
    }
}
