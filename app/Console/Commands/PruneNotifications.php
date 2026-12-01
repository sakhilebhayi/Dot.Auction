<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * EA-5 (M-07): the in-app notification table only ever grew. Read notices go after 180 days, unread ones after a year
 * (the sale itself, its payments and its audit trail are kept: they are records, not messages). In batches, so a large
 * first run never holds the SQLite write lock for long.
 */
class PruneNotifications extends Command
{
    protected $signature = 'auction:prune-notifications {--read-days=180} {--unread-days=365}';

    protected $description = 'Delete in-app notifications past their retention (read: 180 days, unread: 365 days)';

    public function handle(): int
    {
        $readBefore = now()->subDays(max(1, (int) $this->option('read-days')));
        $unreadBefore = now()->subDays(max(1, (int) $this->option('unread-days')));
        $deleted = 0;

        do {
            $ids = DB::table('notifications')
                ->where(fn ($q) => $q->where(fn ($r) => $r->whereNotNull('read_at')->where('created_at', '<', $readBefore))
                    ->orWhere('created_at', '<', $unreadBefore))
                ->limit(500)
                ->pluck('id');

            $deleted += $ids->isEmpty() ? 0 : DB::table('notifications')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 500);

        $this->info("Deleted {$deleted} notification(s) past retention.");

        return self::SUCCESS;
    }
}
