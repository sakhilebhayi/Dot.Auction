<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 (M-01): keyed hashes of the IP address and user agent each bid came from (App\Support\BidIntegrity), so shill
 * patterns can be investigated afterwards. ADD COLUMN only: SQLite keeps the append-only triggers on `bids` (a table
 * rebuild would drop them; see the make_bids_append_only migration). Erasing an account clears its hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent_hash', 64)->nullable();
        });

        Schema::table('reserve_not_met_proposals', function (Blueprint $table) {
            $table->unsignedBigInteger('decided_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropColumn(['ip_hash', 'user_agent_hash']);
        });

        Schema::table('reserve_not_met_proposals', function (Blueprint $table) {
            $table->dropColumn('decided_by');
        });
    }
};
