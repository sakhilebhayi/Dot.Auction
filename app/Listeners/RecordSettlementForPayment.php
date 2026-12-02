<?php

namespace App\Listeners;

use App\Events\AuctionSettled;
use App\Models\Auction;
use App\Models\AuctionSettlement;
use App\Models\SettlementEvent;
use App\Notifications\AuctionSoldNotification;
use App\Services\Paystack\PaystackConfig;
use App\Support\SafeNotify;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * The hand-off seam to the payment platform. When an auction settles with a
 * winner this records one auction_settlements row in `awaiting_payment` and
 * tells the seller the sale is recorded. It moves no money itself. When
 * Paystack is configured the settlement also gets its payment deadline now;
 * when it is not, the deadline stays empty (the winner could not pay) and
 * starts counting once payment is switched on (SettlementLifecycle).
 *
 * Idempotent: the unique index on auction_id means a replayed event (queue
 * retry, manual re-dispatch) neither creates a second row nor sends a
 * second seller notice.
 */
class RecordSettlementForPayment implements ShouldQueue
{
    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * After the last retry. The job is kept in failed_jobs, and it is logged at error level here (with the auction id) so it
     * shows in the application log without anyone having to look at the queue. `auction:repair-unsettled` re-creates the
     * missing sale within the hour (the unique index on auction_id makes that safe), so this is a warning that the normal
     * route failed, not that money is lost.
     */
    public function failed(AuctionSettled $event, \Throwable $exception): void
    {
        Log::error('Recording the sale of an ended auction failed after every retry; auction:repair-unsettled will try again within the hour.', [
            'auction_id' => $event->auction->getKey(),
            'error' => class_basename($exception).': '.$exception->getMessage(),
        ]);
    }

    public function handle(AuctionSettled $event): void
    {
        if ($event->winningBid === null) {
            return;
        }

        $auction = $event->auction;
        $payments = app(PaystackConfig::class);

        try {
            $settlement = AuctionSettlement::unguarded(fn () => AuctionSettlement::firstOrCreate(
                ['auction_id' => $auction->id],
                [
                    'winning_bid_id' => $event->winningBid->id,
                    'seller_id' => $auction->seller_id,
                    'winner_id' => $event->winningBid->bidder_id,
                    'amount_cents' => Auction::toCents($auction->current_price),
                    'currency' => (string) config('auction.currency_code', 'ZAR'),
                    'status' => AuctionSettlement::AWAITING_PAYMENT,
                    'payment_due_at' => $payments->canTakePayments() ? now()->addHours($payments->paymentWindowHours()) : null,
                ],
            ));
        } catch (UniqueConstraintViolationException) {
            return;
        }

        if (! $settlement->wasRecentlyCreated) {
            return;
        }

        // EA-4 (L-02): the audit trail of a sale starts when the sale is recorded, not at its first payment.
        SettlementEvent::create([
            'settlement_id' => $settlement->id,
            'user_id' => null,
            'type' => 'created',
            'note' => 'Sale recorded at '.$settlement->amount().' (winning bid #'.$event->winningBid->id.').',
        ]);

        SafeNotify::send($auction->seller, new AuctionSoldNotification($auction, $settlement));
    }
}
