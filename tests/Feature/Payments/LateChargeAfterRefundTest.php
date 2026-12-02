<?php

namespace Tests\Feature\Payments;

use App\Models\AuctionSettlement;
use App\Models\SettlementPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsSettlements;
use Tests\TestCase;

class LateChargeAfterRefundTest extends TestCase
{
    use BuildsSettlements;
    use RefreshDatabase;

    public function test_a_late_or_replayed_charge_success_cannot_turn_a_refunded_sale_back_into_a_paid_one(): void
    {
        $this->enablePaystack();
        Http::fake();
        [$settlement] = $this->settlement(123450);
        $payment = $this->attempt($settlement);
        $charge = $this->chargeSuccess($payment);

        $this->webhook($charge)->assertOk();
        $this->assertSame(AuctionSettlement::PAID, $settlement->fresh()->status);

        $this->webhook(['event' => 'refund.processed', 'data' => ['transaction_reference' => $payment->reference, 'amount' => 123450]])->assertOk();
        $this->assertSame(AuctionSettlement::REFUNDED, $settlement->fresh()->status);
        $this->assertSame(SettlementPayment::REFUNDED, $payment->fresh()->status);

        $this->webhook($charge)->assertOk();

        $this->assertSame(AuctionSettlement::REFUNDED, $settlement->fresh()->status);
        $this->assertSame(SettlementPayment::REFUNDED, $payment->fresh()->status);
    }
}
