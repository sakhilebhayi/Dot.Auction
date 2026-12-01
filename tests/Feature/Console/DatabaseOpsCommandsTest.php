<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** EA-2: the deploy's SQLite restore point and settings check. */
class DatabaseOpsCommandsTest extends TestCase
{
    private string $file;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'auction-db-').'.sqlite';
        touch($this->file);
        $this->dir = sys_get_temp_dir().'/auction-snapshots-'.bin2hex(random_bytes(4));
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->file]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        foreach (array_merge([$this->file, $this->file.'-wal', $this->file.'-shm'], glob($this->dir.'/*') ?: []) as $path) {
            @unlink($path);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function test_the_snapshot_is_a_consistent_copy_with_the_data_in_it(): void
    {
        User::factory()->create(['email' => 'snapshot@example.test']);

        $this->artisan('auction:db-snapshot', ['dir' => $this->dir])->expectsOutputToContain('integrity_check: ok')->assertSuccessful();

        $copies = glob($this->dir.'/dot-auction-db-*.sqlite');
        $this->assertCount(1, $copies);
        $pdo = new \PDO('sqlite:'.$copies[0]);
        $this->assertSame(1, (int) $pdo->query("select count(*) from users where email = 'snapshot@example.test'")->fetchColumn());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($copies[0])), -4));
    }

    public function test_old_snapshots_are_pruned_to_the_keep_count(): void
    {
        @mkdir($this->dir, 0700, true);
        foreach (['20200101T000000Z', '20200102T000000Z', '20200103T000000Z'] as $stamp) {
            touch($this->dir."/dot-auction-db-{$stamp}.sqlite");
        }

        $this->artisan('auction:db-snapshot', ['dir' => $this->dir, '--keep' => 2])->assertSuccessful();

        $this->assertCount(2, glob($this->dir.'/dot-auction-db-*.sqlite'));
        $this->assertFileDoesNotExist($this->dir.'/dot-auction-db-20200101T000000Z.sqlite');
    }

    public function test_the_settings_check_passes_on_the_shipped_defaults_and_fails_on_deferred(): void
    {
        $this->artisan('auction:db-check')->assertSuccessful();

        config(['database.connections.sqlite.transaction_mode' => 'DEFERRED']);
        $this->artisan('auction:db-check')->expectsOutputToContain('FAIL  transaction_mode is IMMEDIATE')->assertFailed();
    }
}
