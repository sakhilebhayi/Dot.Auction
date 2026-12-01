<?php

namespace Tests\Feature\Notify;

use App\Jobs\SendNotifyEvent;
use App\Models\User;
use App\Notifications\SettlementOverdueNotification;
use App\Notifications\SettlementPaidNotification;
use App\Notifications\SettlementPaymentOpenedNotification;
use App\Notifications\SettlementRefundedNotification;
use App\Services\Notify\NotifyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSettlements;
use Tests\TestCase;

/** EA-5 (H-06): settlement notices also go by email through Dot.Notify, but only events Notify's catalogue knows. */
class SettlementEmailTest extends TestCase
{
    use BuildsSettlements;
    use RefreshDatabase;

    private const SETTLEMENT_EVENTS = 'auction.outbid,auction.won,auction.sold,auction.ending_soon,auction.payment_due,auction.payment_overdue,auction.paid,auction.sale_cancelled,auction.refunded';

    protected function setUp(): void
    {
        parent::setUp();
        config(['notify.url' => 'https://notify.test/api/ingest/events', 'notify.secret' => 'secret-for-tests']);
        Queue::fake();
    }

    private function member(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->currentTeam->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();

        return $user->fresh();
    }

    public function test_settlement_notices_become_notify_events_once_the_catalogue_lists_them(): void
    {
        config(['notify.events' => explode(',', self::SETTLEMENT_EVENTS)]);
        [$settlement, $winner, $seller] = $this->settlement(50000, [], $this->member());

        $winner->notify(new SettlementPaymentOpenedNotification($settlement));
        $winner->notify(new SettlementOverdueNotification($settlement, 'winner'));
        $winner->notify(new SettlementPaidNotification($settlement, 'winner'));
        $winner->notify(new SettlementRefundedNotification($settlement, 'winner'));

        $events = collect(Queue::pushed(SendNotifyEvent::class))->map(fn (SendNotifyEvent $job) => $job->payload['event'])->all();
        $this->assertSame(['auction.payment_due', 'auction.payment_overdue', 'auction.paid', 'auction.refunded'], $events);

        $job = collect(Queue::pushed(SendNotifyEvent::class))->first();
        $this->assertSame('500.00', $job->payload['data']['amount']);
        $this->assertStringContainsString('/settlements/'.$settlement->id, $job->payload['data']['url']);
        $this->assertSame($winner->email, $job->payload['recipient']['email']);
        $this->assertSame(4, $winner->notifications()->count(), 'the in-app notices are written as before');
    }

    public function test_the_overdue_notice_to_the_seller_stays_in_app(): void
    {
        config(['notify.events' => explode(',', self::SETTLEMENT_EVENTS)]);
        [$settlement, , $seller] = $this->settlement();
        $seller = User::find($seller->id);
        $seller->currentTeam?->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();

        $seller->notify(new SettlementOverdueNotification($settlement, 'seller'));

        Queue::assertNotPushed(SendNotifyEvent::class);
        $this->assertSame(1, $seller->notifications()->count());
    }

    public function test_an_event_missing_from_the_notify_catalogue_is_not_posted(): void
    {
        // The default catalogue: Dot.Notify does not know the settlement events yet.
        config(['notify.events' => NotifyClient::CATALOGUE]);
        [$settlement, $winner] = $this->settlement(50000, [], $this->member());

        $winner->notify(new SettlementPaymentOpenedNotification($settlement));

        Queue::assertNotPushed(SendNotifyEvent::class);
        $this->assertSame(1, $winner->notifications()->count());
    }
}
