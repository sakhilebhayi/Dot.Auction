<?php

namespace Tests\Feature\Audit;

use App\Livewire\Auctions\ReserveDecisionPanel;
use App\Models\Auction;
use App\Models\AuctionSettlement;
use App\Models\Bid;
use App\Models\ReserveNotMetProposal;
use App\Models\SettlementEvent;
use App\Models\SettlementPayment;
use App\Models\Team;
use App\Models\User;
use App\Services\Auctions\AccountEraser;
use App\Services\Auctions\AuctionSettler;
use App\Services\Auctions\BidPlacer;
use App\Services\Auctions\BidRejected;
use App\Services\Auctions\BuyNowPurchaser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsSettlements;
use Tests\TestCase;

/** EA-4: shill guard, bid provenance, audit trail, refunds and chargebacks, operator resolution. */
class BidAndPaymentIntegrityTest extends TestCase
{
    use BuildsSettlements;
    use RefreshDatabase;

    private function liveLot(User $seller, array $attributes = []): Auction
    {
        return Auction::factory()->create(array_merge([
            'seller_id' => $seller->id, 'status' => 'active', 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(),
            'starting_price' => '100.00', 'current_price' => '100.00', 'bid_increment' => '5.00', 'buy_now_price' => '500.00',
        ], $attributes));
    }

    public function test_a_member_of_the_sellers_team_cannot_bid_or_buy_now(): void
    {
        $seller = User::factory()->withPersonalTeam()->create();
        $colleague = User::factory()->withPersonalTeam()->create();
        $company = Team::factory()->create(['user_id' => $seller->id, 'personal_team' => false]);
        $company->users()->attach($colleague, ['role' => 'editor']);
        $lot = $this->liveLot($seller);

        foreach ([fn () => app(BidPlacer::class)->place($lot, $colleague, '105'), fn () => app(BuyNowPurchaser::class)->buy($lot, $colleague)] as $attempt) {
            try {
                $attempt();
                $this->fail('a colleague of the seller must be refused');
            } catch (BidRejected $e) {
                $this->assertStringContainsString('own team or company', $e->getMessage());
            }
        }

        $this->assertSame(0, Bid::count());
        $stranger = User::factory()->withPersonalTeam()->create();
        app(BidPlacer::class)->place($lot, $stranger, '105');
        $this->assertSame(1, Bid::count());
    }

    public function test_each_bid_keeps_keyed_hashes_of_where_it_came_from_hidden_from_output_and_cleared_on_erasure(): void
    {
        $seller = User::factory()->withPersonalTeam()->create();
        $bidder = User::factory()->withPersonalTeam()->create();
        $lot = $this->liveLot($seller);
        $this->app['request']->server->set('REMOTE_ADDR', '203.0.113.7');
        $this->app['request']->headers->set('User-Agent', 'EA4-Test-Agent');

        $bid = app(BidPlacer::class)->place($lot, $bidder, '105');
        $row = Bid::find($bid->id);

        $this->assertSame(hash_hmac('sha256', '203.0.113.7', (string) config('app.key')), $row->ip_hash);
        $this->assertNotSame('203.0.113.7', $row->ip_hash);
        $this->assertArrayNotHasKey('ip_hash', $row->toArray());
        $this->assertArrayNotHasKey('user_agent_hash', $row->toArray());

        // Outbid so the bidder has no live obligation, then erase.
        app(BidPlacer::class)->place($lot, User::factory()->withPersonalTeam()->create(), '110');
        app(AccountEraser::class)->erase($bidder);
        $this->assertNull(Bid::find($bid->id)->ip_hash);
        $this->assertSame('105.00', (string) Bid::find($bid->id)->amount, 'the bid itself stays as evidence');
    }

    public function test_a_recorded_sale_starts_its_audit_trail(): void
    {
        $seller = User::factory()->withPersonalTeam()->create();
        $lot = $this->liveLot($seller, ['reserve_price' => null]);
        app(BidPlacer::class)->place($lot, User::factory()->withPersonalTeam()->create(), '120');
        $lot->forceFill(['ends_at' => now()->subSecond()])->save();

        app(AuctionSettler::class)->settle($lot->id);

        $settlement = AuctionSettlement::where('auction_id', $lot->id)->firstOrFail();
        $this->assertSame(['created'], SettlementEvent::where('settlement_id', $settlement->id)->pluck('type')->all());
    }

    public function test_the_reserve_decision_records_who_decided(): void
    {
        $seller = User::factory()->withPersonalTeam()->create();
        $lot = $this->liveLot($seller, ['reserve_price' => '1000.00', 'buy_now_price' => null]);
        app(BidPlacer::class)->place($lot, User::factory()->withPersonalTeam()->create(), '120');
        $lot->forceFill(['ends_at' => now()->subSecond()])->save();
        app(AuctionSettler::class)->settle($lot->id);
        $proposal = ReserveNotMetProposal::where('auction_id', $lot->id)->firstOrFail();

        $this->actingAs($seller);
        Livewire::test(ReserveDecisionPanel::class, ['proposal' => $proposal])->call('reject');

        $this->assertSame($seller->id, (int) $proposal->fresh()->decided_by);
        $this->assertSame('rejected', $proposal->fresh()->status);
    }

    private function paidSale(): array
    {
        $this->enablePaystack();
        [$settlement, $winner, $seller] = $this->settlement();
        $payment = $this->attempt($settlement, ['status' => SettlementPayment::PAID, 'provider_transaction_id' => '9001', 'paid_at' => now()]);
        $settlement->forceFill(['status' => AuctionSettlement::PAID, 'paid_at' => now()])->save();

        return [$settlement, $payment, $winner, $seller];
    }

    public function test_a_full_refund_closes_the_sale_tells_both_sides_and_is_idempotent(): void
    {
        [$settlement, $payment, $winner, $seller] = $this->paidSale();
        $event = ['event' => 'refund.processed', 'data' => ['transaction_reference' => $payment->reference, 'amount' => $payment->amount_cents, 'status' => 'processed']];

        $this->webhook($event)->assertOk();
        $this->webhook($event)->assertOk();

        $this->assertSame(SettlementPayment::REFUNDED, $payment->fresh()->status);
        $this->assertSame(AuctionSettlement::REFUNDED, $settlement->fresh()->status);
        $this->assertFalse($settlement->fresh()->isPayable());
        $this->assertSame(1, SettlementEvent::where('settlement_id', $settlement->id)->where('type', 'refunded')->count());
        // Filtered in PHP: `data` is a text column (a JSON path query fails on PostgreSQL).
        $refundNotices = fn (User $user) => $user->notifications()->get()->filter(fn ($n) => ($n->data['type'] ?? null) === 'settlement_refunded')->count();
        $this->assertSame(1, $refundNotices($winner));
        $this->assertSame(1, $refundNotices($seller));

        $this->actingAs($seller)->get(route('settlements.show', $settlement))->assertOk()->assertSee('Do not hand the item over');
    }

    public function test_a_partial_refund_and_a_chargeback_are_listed_for_an_operator_without_changing_the_sale(): void
    {
        [$settlement, $payment] = $this->paidSale();

        $this->webhook(['event' => 'refund.processed', 'data' => ['transaction_reference' => $payment->reference, 'amount' => 100]])->assertOk();
        $this->assertSame('partially_refunded', $payment->fresh()->reason);

        $this->webhook(['event' => 'charge.dispute.create', 'data' => ['transaction' => ['reference' => $payment->reference], 'status' => 'awaiting-merchant-feedback']])->assertOk();
        $this->assertSame('disputed', $payment->fresh()->reason);
        $this->assertSame(AuctionSettlement::PAID, $settlement->fresh()->status);
        $this->assertSame(SettlementPayment::PAID, $payment->fresh()->status);

        $operator = User::factory()->withPersonalTeam()->create();
        $operator->forceFill(['is_platform_operator' => true, 'email_verified_at' => now()])->save();
        $this->actingAs($operator)->get(route('operator.settlement-payments.index'))->assertOk()->assertSee('1 payment needs a person')->assertSee('Mark resolved');
    }

    public function test_an_operator_resolves_held_money_with_a_note_and_others_cannot(): void
    {
        $this->enablePaystack();
        [$settlement] = $this->settlement();
        $held = $this->attempt($settlement, ['status' => SettlementPayment::UNMATCHED, 'reason' => 'duplicate_payment']);
        $outsider = User::factory()->withPersonalTeam()->create();
        $operator = User::factory()->withPersonalTeam()->create();
        $operator->forceFill(['is_platform_operator' => true, 'email_verified_at' => now()])->save();
        $route = route('operator.settlement-payments.resolve', $held);

        $this->actingAs($outsider)->post($route, ['note' => 'Refunded in the dashboard'])->assertForbidden();
        $this->actingAs($operator)->post($route, ['note' => ''])->assertSessionHasErrors('note');
        $this->assertSame(SettlementPayment::UNMATCHED, $held->fresh()->status);

        $this->actingAs($operator)->post($route, ['note' => 'Refunded in the Paystack dashboard, ref RF-1'])->assertRedirect();

        $this->assertSame(SettlementPayment::RESOLVED, $held->fresh()->status);
        $this->assertStringContainsString('RF-1', $held->fresh()->summary);
        $event = SettlementEvent::where('settlement_id', $settlement->id)->where('type', 'operator_resolved')->firstOrFail();
        $this->assertSame($operator->id, (int) $event->user_id);

        $this->actingAs($operator)->post($route, ['note' => 'again please'])->assertStatus(422);
    }

    public function test_an_abandoned_checkout_stays_open_so_pay_now_reuses_it(): void
    {
        $this->enablePaystack();
        [$settlement, $winner] = $this->settlement();
        $payment = $this->attempt($settlement);
        $this->fakeHttp(['api.paystack.co/transaction/verify/*' => $this->verifyResponse($payment->reference, $settlement->amount_cents, 'abandoned')]);

        $this->actingAs($winner)->get(route('settlements.payment.callback', $settlement, false))->assertRedirect(route('settlements.show', $settlement));
        $this->assertSame(SettlementPayment::INITIATED, $payment->fresh()->status);

        $this->actingAs($winner)->post(route('settlements.pay', $settlement))->assertRedirect($payment->authorization_url);
        $this->assertSame(1, SettlementPayment::count(), 'no second checkout');
    }
}
