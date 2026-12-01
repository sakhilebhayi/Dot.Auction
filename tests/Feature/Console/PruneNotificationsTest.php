<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EA-5 (M-07): notification retention. */
class PruneNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function notice(User $user, int $daysOld, bool $read): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => 'App\\Notifications\\OutbidNotification', 'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id, 'data' => '{}', 'read_at' => $read ? now()->subDays($daysOld) : null,
            'created_at' => now()->subDays($daysOld), 'updated_at' => now()->subDays($daysOld),
        ]);

        return $id;
    }

    public function test_old_notices_go_and_recent_or_unread_ones_stay(): void
    {
        $user = User::factory()->create();
        $oldRead = $this->notice($user, 200, true);
        $recentRead = $this->notice($user, 30, true);
        $oldUnread = $this->notice($user, 200, false);
        $ancientUnread = $this->notice($user, 400, false);

        $this->artisan('auction:prune-notifications')->expectsOutputToContain('Deleted 2')->assertSuccessful();

        $left = DB::table('notifications')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$recentRead, $oldUnread], $left);
        $this->assertNotContains($oldRead, $left);
        $this->assertNotContains($ancientUnread, $left);
    }

    public function test_it_is_scheduled_and_paused_under_essential_only(): void
    {
        config(['dot_cron.essential_only' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('Delete in-app notifications past their retention')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'auction:prune-notifications'));
        $this->assertNotNull($event);
        $this->assertFalse(EssentialCron::isEssential($event), 'housekeeping, paused with the rest under the owner order');
    }
}
