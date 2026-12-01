<?php

namespace App\Notifications;

use App\Models\AuctionSettlement;
use App\Notifications\Concerns\DescribesSettlement;
use Illuminate\Notifications\Notification;

/** EA-4: in-app notice to both parties that Paystack returned the winner's money, so the sale is closed. */
class SettlementRefundedNotification extends Notification
{
    use DescribesSettlement;

    public function __construct(public AuctionSettlement $settlement, public string $role) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload(
            $this->settlement,
            'settlement_refunded',
            'Payment refunded',
            $this->role === 'seller'
                ? 'The buyer\'s payment for '.$this->lot($this->settlement).' was refunded by Paystack. Do not hand the item over; the sale is closed.'
                : 'Your payment for '.$this->lot($this->settlement).' was refunded. The sale is closed and nothing is due.',
        );
    }

    /**
     * EA-5: the email copy through Dot.Notify, or null where only the in-app notice applies.
     *
     * @return array{event: string, subject: string, bucket: string, data: array<string, string>}|null
     */
    public function toNotifyEvent(object $notifiable): ?array
    {
        return $this->settlementEvent('auction.refunded', ['role' => $this->role === 'seller' ? 'seller' : 'winner']);
    }
}
