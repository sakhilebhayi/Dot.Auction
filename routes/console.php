<?php

use App\Console\Commands\MarkOverduePayments;
use App\Console\Commands\NotifyEndingSoonWatchers;
use App\Console\Commands\PruneNotifications;
use App\Console\Commands\PublishMetrics;
use App\Console\Commands\RepairUnsettledAuctions;
use App\Console\Commands\SettleEndedAuctions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── Scheduled Platform Jobs ──────────────────────────────────────────────────
// This platform's first scheduled process -- see
// docs/superpowers/specs/2026-08-09-auction-settlement-reserve-gate.md.
//
// withoutOverlapping() takes a lock that a run releases when it finishes. Its default lifetime is 24 HOURS, so a run
// the host kills mid-way (memory or time limit, a deploy) used to stop every later run, and so every settlement, for a
// day. The lifetime is therefore set to a few times the command's real duration.
Schedule::command(SettleEndedAuctions::class)
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Once per watcher per auction (the watch row carries the marker), so the
// cadence only decides how late a notice can be, never how many go out.
// Safety net for a lost settlement hand-off (F-06): quiet unless it has to repair something.
Schedule::command(RepairUnsettledAuctions::class)
    ->hourly()
    ->withoutOverlapping(15)
    ->onOneServer();

Schedule::command(NotifyEndingSoonWatchers::class)
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Starts the payment clock for sales recorded before online payment was on, and marks unpaid sales
// past their deadline as overdue. It never relists or cancels anything.
Schedule::command(MarkOverduePayments::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping(20)
    ->onOneServer();

// One signed aggregate snapshot per company to Dot.Analytics, just after the UTC day turns over.
// taken_at is the start of that UTC day, so a re-run the same day is the same snapshot upstream.
// Does nothing until ANALYTICS_INGEST_URL and ANALYTICS_INGEST_SECRET are set; needs the host's
// one-minute scheduler cron and a queue worker.
Schedule::command(PublishMetrics::class)
    ->dailyAt('00:15')
    ->timezone('UTC')
    ->withoutOverlapping(60)
    ->onOneServer();

// ─── Housekeeping ─────────────────────────────────────────────────────────────
// Failed queue jobs are kept for two weeks (long enough to be looked at and retried with `queue:retry`), then dropped; the
// password-reset tokens that were never used are cleared. Neither is about auctions, but both tables only ever grow.
Schedule::command('queue:prune-failed --hours=336')
    ->daily()
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('auth:clear-resets')
    ->daily()
    ->withoutOverlapping(30)
    ->onOneServer();

// EA-5 (M-07): in-app notices are messages, not records: read ones go after 180 days, unread after a year. Housekeeping,
// so it is paused like the two above while the owner's essential-only order holds.
Schedule::command(PruneNotifications::class)
    ->dailyAt('03:10')
    ->withoutOverlapping(30)
    ->onOneServer();
