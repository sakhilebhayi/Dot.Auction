<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R-42 security. A bid is evidence. The application only ever INSERTs a bid and flips its `is_winning` flag; no code path
 * edits an amount or removes a bid. This makes the database say the same thing, so a bug, a hand-run statement or a
 * compromised account with write access cannot quietly rewrite the history of an auction:
 *
 *  - UPDATE may change `is_winning` and `updated_at` only. `amount`, `bidder_id`, `auction_id`, `created_at` and
 *    `is_auto_bid` raise an error.
 *  - DELETE is refused while the bid's auction still exists. The one legitimate removal is the cascade when the auction
 *    itself is deleted (a draft that was never open), where the parent row is already gone.
 *
 * PostgreSQL (production) gets both triggers. SQLite (development and the default test database) gets the UPDATE trigger
 * only: a DELETE trigger that names `auctions` makes SQLite refuse the table rebuilds Laravel does for key changes
 * (`alter table __temp__auctions rename`), so on SQLite deleting a bid is guarded by the application tests, not the
 * database. MariaDB gets both triggers, like PostgreSQL (its cascades do not run triggers, so deleting an auction still removes
 * its bids). Any other driver is left alone. A later SQLite migration that rebuilds `bids` drops the trigger: add it again
 * there (Security\BidsAreAppendOnlyTest fails if that happens).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bids')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION bids_are_append_only() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'UPDATE' THEN
        IF NEW.amount IS DISTINCT FROM OLD.amount
            OR NEW.bidder_id IS DISTINCT FROM OLD.bidder_id
            OR NEW.auction_id IS DISTINCT FROM OLD.auction_id
            OR NEW.created_at IS DISTINCT FROM OLD.created_at
            OR NEW.is_auto_bid IS DISTINCT FROM OLD.is_auto_bid THEN
            RAISE EXCEPTION 'bids are append-only: only is_winning may change' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;

    IF EXISTS (SELECT 1 FROM auctions WHERE id = OLD.auction_id) THEN
        RAISE EXCEPTION 'bids are append-only: a bid cannot be deleted while its auction exists' USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN OLD;
END;
$$ LANGUAGE plpgsql
SQL);
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_update ON bids');
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_delete ON bids');
            DB::unprepared('CREATE TRIGGER bids_append_only_update BEFORE UPDATE ON bids FOR EACH ROW EXECUTE FUNCTION bids_are_append_only()');
            DB::unprepared('CREATE TRIGGER bids_append_only_delete BEFORE DELETE ON bids FOR EACH ROW EXECUTE FUNCTION bids_are_append_only()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_update');
            DB::unprepared(<<<'SQL'
CREATE TRIGGER bids_append_only_update BEFORE UPDATE ON bids
WHEN NEW.amount IS NOT OLD.amount OR NEW.bidder_id IS NOT OLD.bidder_id OR NEW.auction_id IS NOT OLD.auction_id
  OR NEW.created_at IS NOT OLD.created_at OR NEW.is_auto_bid IS NOT OLD.is_auto_bid
BEGIN
    SELECT RAISE(ABORT, 'bids are append-only: only is_winning may change');
END
SQL);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_update');
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_delete');
            DB::unprepared(<<<'SQL'
CREATE TRIGGER bids_append_only_update BEFORE UPDATE ON bids FOR EACH ROW
BEGIN
    IF NOT (NEW.amount <=> OLD.amount AND NEW.bidder_id <=> OLD.bidder_id AND NEW.auction_id <=> OLD.auction_id
        AND NEW.created_at <=> OLD.created_at AND NEW.is_auto_bid <=> OLD.is_auto_bid) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bids are append-only: only is_winning may change';
    END IF;
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER bids_append_only_delete BEFORE DELETE ON bids FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM auctions WHERE id = OLD.auction_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bids are append-only: a bid cannot be deleted while its auction exists';
    END IF;
END
SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_update ON bids');
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_delete ON bids');
            DB::unprepared('DROP FUNCTION IF EXISTS bids_are_append_only()');
        } elseif (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_update');
            DB::unprepared('DROP TRIGGER IF EXISTS bids_append_only_delete');
        }
    }
};
