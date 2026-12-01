<?php

namespace App\Events;

use App\Models\Bid;
use App\Support\Realtime;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class BidPlaced implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly Bid $bid) {}

    /**
     * EA-5 (L-04): private. Every lot page needs a sign-in, so the live feed does too: the channel is authorised with the
     * same AuctionPolicy::view() as the page (routes/channels.php). A public channel let anyone who could reach the socket
     * server read every lot's bids without an account.
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('auction.'.$this->bid->auction_id)];
    }

    /** Nothing is queued while there is no real broadcaster (the shared host runs `log`): it would only do work for nobody. */
    public function broadcastWhen(): bool
    {
        return Realtime::enabled();
    }

    /**
     * Short, explicit wire name. Without this, the default (the fully
     * qualified class name) requires a frontend listener to match that
     * exact string -- easy to get wrong, and the class name isn't a
     * contract anyone should have to depend on. The listener still needs
     * a leading "." (see resources/views/livewire/auctions/bid-panel.blade.php)
     * for Echo to use this name unnamespaced. See
     * docs/DOT_REALTIME_STANDARD.md (Dot.Mines) §5.
     */
    public function broadcastAs(): string
    {
        return 'bid.placed';
    }

    public function broadcastWith(): array
    {
        return [
            'auction_id' => $this->bid->auction_id,
            'amount' => $this->bid->amount,
            // Masked, like the bid history on the page: never full names.
            'bidder' => $this->bid->bidder->maskedName(),
            'current_price' => $this->bid->auction->current_price,
            'ends_at' => $this->bid->auction->ends_at->toIso8601String(),
            'snipe_extensions' => $this->bid->auction->snipe_extensions,
            'status' => $this->bid->auction->status,
        ];
    }
}
