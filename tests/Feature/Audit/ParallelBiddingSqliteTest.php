<?php

namespace Tests\Feature\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * EA-2: production runs on SQLite. The same races as the PostgreSQL proof, on a real SQLite FILE shared by several
 * worker processes, with the connection settings the app ships (config/database.php: WAL, busy timeout, IMMEDIATE).
 * Before EA-2 the shipped settings were DEFERRED with no busy timeout, and 11 of 12 simultaneous bids crashed with
 * "database is locked"; race() fails on any crash.
 */
class ParallelBiddingSqliteTest extends ParallelBiddingPostgresTest
{
    private ?string $file = null;

    protected function prepareDatabase(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is disabled.');
        }

        $this->file = tempnam(sys_get_temp_dir(), 'auction-race-').'.sqlite';
        touch($this->file);

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->file,
            'cache.default' => 'database',
        ]);
        DB::purge('sqlite');

        Artisan::call('migrate', ['--force' => true]);
    }

    protected function childEnv(): array
    {
        $env = parent::childEnv();
        // Workers must see the shared file and a shared cache (the idempotency token lives in the cache). The connection
        // settings are deliberately NOT set here: the shipped defaults are what is under test.
        foreach (['DB_URL', 'DB_JOURNAL_MODE', 'DB_BUSY_TIMEOUT', 'DB_TRANSACTION_MODE', 'DB_SYNCHRONOUS'] as $unset) {
            unset($env[$unset]);
        }

        return array_merge($env, [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => (string) $this->file,
            'CACHE_STORE' => 'database',
        ]);
    }

    public function test_the_shipped_sqlite_settings_are_the_ones_that_queue_writers(): void
    {
        $this->artisan('auction:db-check')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->file !== null) {
            foreach ([$this->file, $this->file.'-wal', $this->file.'-shm'] as $path) {
                @unlink($path);
            }
        }
    }
}
