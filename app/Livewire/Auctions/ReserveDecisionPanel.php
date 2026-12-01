<?php

namespace App\Livewire\Auctions;

use App\Events\AuctionSettled;
use App\Models\Auction;
use App\Models\ReserveNotMetProposal;
use App\Notifications\AuctionWonNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

class ReserveDecisionPanel extends Component
{
    public ReserveNotMetProposal $proposal;

    public function mount(ReserveNotMetProposal $proposal): void
    {
        $this->proposal = $proposal;
    }

    public function accept(): void
    {
        Gate::authorize('review', $this->proposal);

        $this->decide('accepted', function (Auction $auction, ReserveNotMetProposal $proposal) {
            DB::afterCommit(function () use ($auction, $proposal) {
                // The sale is now settled just like a reserve-met one, so the
                // payment hand-off listener must hear about it too. It goes
                // first: a notice that fails to send must not be able to stop it.
                event(new AuctionSettled($auction, $proposal->bid));

                try {
                    $proposal->bid->bidder->notify(new AuctionWonNotification($auction, $proposal->bid));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });
    }

    public function reject(): void
    {
        Gate::authorize('review', $this->proposal);

        $this->decide('rejected');
    }

    /**
     * A decision is only valid while the proposal is still pending, checked
     * against a locked, freshly read row -- not this component's hydrated
     * copy -- so a double click, a second tab or a stale page cannot decide
     * (or flip, or re-notify) a proposal twice.
     */
    private function decide(string $outcome, ?callable $afterDecision = null): void
    {
        DB::transaction(function () use ($outcome, $afterDecision) {
            // EA-4 (L-03): auction first, then the proposal -- the order every other path (bids, settlement) locks in.
            $auction = Auction::query()->lockForUpdate()->find($this->proposal->auction_id);
            $proposal = ReserveNotMetProposal::query()->lockForUpdate()->find($this->proposal->id);

            if ($auction === null || $proposal === null || $proposal->status !== 'pending') {
                return;
            }

            $auction->forceFill(['status' => 'ended'])->save();
            // EA-4 (L-02): who decided, not only when.
            $proposal->forceFill(['status' => $outcome, 'decided_at' => now(), 'decided_by' => auth()->id()])->save();

            if ($afterDecision !== null) {
                $afterDecision($auction, $proposal);
            }
        });

        // Show the real, current state (including a decision made elsewhere), and tell the lot page it can stop saying "deciding".
        $this->proposal = $this->proposal->fresh() ?? $this->proposal;
        $this->dispatch('reserve-decided', auctionId: $this->proposal->auction_id);
    }

    public function render(): View
    {
        return view('livewire.auctions.reserve-decision-panel');
    }
}
