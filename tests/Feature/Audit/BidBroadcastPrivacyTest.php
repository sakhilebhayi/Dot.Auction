<?php

namespace Tests\Feature\Audit;

use App\Events\BidPlaced;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

/**
 * The bid history shows "Sakhile B."; the broadcast used to carry the bidder's full name on a PUBLIC channel
 * (readable by any websocket client, signed in or not) when Reverb is running.
 */
class BidBroadcastPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function broadcastFor(string $name): array
    {
        $auction = Auction::factory()->create();
        $bidder = User::factory()->create(['name' => $name]);
        $bid = Bid::forceCreate(['auction_id' => $auction->id, 'bidder_id' => $bidder->id, 'amount' => 220, 'is_winning' => true]);

        return (new BidPlaced($bid->fresh()))->broadcastWith();
    }

    public function test_the_broadcast_never_carries_a_full_name(): void
    {
        $payload = $this->broadcastFor('Sakhile Maxwell Bhayi');

        $this->assertSame('Sakhile M.', $payload['bidder']);
        $this->assertStringNotContainsString('Bhayi', json_encode($payload));
        $this->assertStringNotContainsString('Maxwell', json_encode($payload));
    }

    public function test_single_word_and_blank_names_are_handled(): void
    {
        $this->assertSame('Prince', $this->broadcastFor('Prince')['bidder']);
        $this->assertSame('A bidder', $this->broadcastFor('   ')['bidder']);
        $this->assertSame('Élodie D.', $this->broadcastFor('Élodie du Plessis')['bidder']);
    }

    public function test_the_payload_carries_no_email_or_user_id_or_reserve(): void
    {
        $payload = $this->broadcastFor('Sakhile Bhayi');

        $this->assertEqualsCanonicalizing(
            ['auction_id', 'amount', 'bidder', 'current_price', 'ends_at', 'snipe_extensions', 'status'],
            array_keys($payload),
        );
    }

    public function test_bid_events_use_a_private_auction_channel_that_only_lot_viewers_may_join(): void
    {
        // EA-5 (L-04): private. Before, anyone holding the Reverb app key could listen without an account.
        $auction = Auction::factory()->create();
        $bid = Bid::forceCreate(['auction_id' => $auction->id, 'bidder_id' => User::factory()->create()->id, 'amount' => 220, 'is_winning' => true]);
        $channels = (new BidPlaced($bid))->broadcastOn();

        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame('private-auction.'.$auction->id, $channels[0]->name);
    }

    public function test_the_auction_channel_admits_who_may_see_the_lot_and_refuses_a_draft_to_others(): void
    {
        $seller = User::factory()->create();
        $viewer = User::factory()->create();
        $live = Auction::factory()->create(['seller_id' => $seller->id, 'status' => 'active']);
        $draft = Auction::factory()->create(['seller_id' => $seller->id, 'status' => 'draft']);
        $authorise = function (User $user, string $id) {
            $callback = Broadcast::driver()->getChannels()->get('auction.{auctionId}');

            return (bool) $callback($user, $id);
        };

        $this->assertTrue($authorise($viewer, (string) $live->id));
        $this->assertFalse($authorise($viewer, (string) $draft->id));
        $this->assertTrue($authorise($seller, (string) $draft->id));
        $this->assertFalse($authorise($viewer, '999999'));
        $this->assertFalse($authorise($viewer, '1 or 1=1'));
    }
}
