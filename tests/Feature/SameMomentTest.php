<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Livewire\Auctions\WatchlistButton;
use App\Livewire\Buyer\WatchToggle;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\User;
use App\Models\Watchlist;
use App\Services\Auctions\AccountEraser;
use App\Services\Auctions\BidPlacer;
use App\Services\Auctions\BidRejected;
use App\Services\Auctions\BuyNowPurchaser;
use App\Services\Auctions\ListingManager;
use App\Services\Auctions\ListingRejected;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets: each test keeps the copy of the record that person's page had read. The moment itself,
 * with six processes, is tests/fixtures/auction-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> the people whose other screen has already pressed */
    private array $landed = [];

    public function test_an_account_made_on_another_screen_a_moment_ago_is_used(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $made = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($made->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        // The same address with another InfoDot identity is not the same person.
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone', '22222222-2222-4222-8222-222222222222'));
    }

    public function test_an_address_belongs_to_one_person_accents_included(): void
    {
        $jose = User::factory()->create(['email' => 'jose@example.test']);

        $this->assertTrue($jose->is(User::whoHasTheAddress(' JOSE@example.test ')));
        $this->assertNull(User::whoHasTheAddress('josé@example.test'));
    }

    public function test_somebody_who_has_just_left_cannot_bid_buy_or_list(): void
    {
        $lot = Auction::factory()->create(['buy_now_price' => '900.00']);
        $person = User::factory()->create();
        $onAnotherScreen = User::findOrFail($person->id);
        app(AccountEraser::class)->erase($person);

        $this->assertThrows(fn () => app(BidPlacer::class)->place($lot, $onAnotherScreen, '220'), BidRejected::class, 'This account has been deleted.');
        $this->assertThrows(fn () => app(BuyNowPurchaser::class)->buy($lot, $onAnotherScreen), BidRejected::class, 'This account has been deleted.');
        $this->assertThrows(fn () => app(ListingManager::class)->create($onAnotherScreen, [
            'category_id' => $lot->category_id, 'title' => 'Chair', 'starting_price' => '100.00', 'bid_increment' => '5.00', 'ends_at' => now()->addDays(3),
        ]), ListingRejected::class, 'This account has been deleted.');

        $this->assertSame(0, Bid::query()->count());
        $this->assertSame(1, Auction::query()->count());
    }

    public function test_a_watch_added_on_another_screen_while_the_button_is_pressed_is_kept_once(): void
    {
        foreach ([fn (Auction $lot) => Livewire::test(WatchlistButton::class, ['auction' => $lot]), fn (Auction $lot) => Livewire::test(WatchToggle::class, ['auctionId' => $lot->id, 'title' => $lot->title, 'watching' => false])] as $button) {
            $me = User::factory()->create();
            $this->actingAs($me);
            $lot = Auction::factory()->create();
            $button = $button($lot);
            // The other screen's press lands after this one looked and before it writes.
            DB::listen(function (QueryExecuted $query) use ($me, $lot) {
                if (! in_array($me->id, $this->landed, true) && str_contains($query->sql, 'exists') && str_contains($query->sql, 'watchlists')) {
                    $this->landed[] = $me->id;
                    DB::table('watchlists')->insert(['user_id' => $me->id, 'auction_id' => $lot->id]);
                }
            });

            $button->call('toggle')->assertHasNoErrors()->assertSet('watching', true);

            $this->assertContains($me->id, $this->landed);
            $this->assertSame(1, DB::table('watchlists')->where('user_id', $me->id)->count());
        }
    }

    public function test_a_watch_added_and_taken_away_on_another_screen_in_the_same_instant_is_added(): void
    {
        $person = User::factory()->create();
        $auction = Auction::factory()->create();
        $tries = 0;
        // The other screen's watch is in the way of the first try, and gone when this one looks for it.
        Watchlist::creating(function () use (&$tries): void {
            if (++$tries === 1) {
                throw new UniqueConstraintViolationException('testing', 'insert', [], new \Exception('taken'));
            }
        });
        $this->actingAs($person);

        Watchlist::watch($person->id, $auction->id);

        $this->assertSame(2, $tries);
        $this->assertSame(1, Watchlist::query()->count());
    }
}
