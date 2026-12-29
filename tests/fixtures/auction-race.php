<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Livewire\Auctions\ReserveDecisionPanel;
use App\Livewire\Auctions\WatchlistButton;
use App\Models\Auction;
use App\Models\AuctionSettlement;
use App\Models\Bid;
use App\Models\ReserveNotMetProposal;
use App\Models\SettlementPayment;
use App\Models\User;
use App\Services\Auctions\AccountDeletionBlocked;
use App\Services\Auctions\AccountEraser;
use App\Services\Auctions\AuctionSettler;
use App\Services\Auctions\BidPlacer;
use App\Services\Auctions\BidRejected;
use App\Services\Auctions\BuyNowPurchaser;
use App\Services\Auctions\ListingManager;
use App\Services\Auctions\ListingRejected;
use App\Services\Auctions\SettlementActionRejected;
use App\Services\Auctions\SettlementLifecycle;
use App\Services\Auctions\SettlementPayer;
use App\Services\Auctions\SettlementPaymentRecorder;
use App\Services\Paystack\InitializedTransaction;
use App\Services\Paystack\PaystackClient;
use App\Services\Paystack\VerifiedTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');
config(['paystack.secret_key' => 'sk_test_race', 'paystack.base_url' => 'https://paystack.invalid']);

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    // Paystack is played by this: nothing leaves the computer.
    app()->instance(PaystackClient::class, new class(app('App\Services\Paystack\PaystackConfig')) extends PaystackClient
    {
        public function initializeTransaction(string $email, int $amountCents, string $currency, string $reference, string $callbackUrl, array $metadata): InitializedTransaction
        {
            usleep(100_000);

            return new InitializedTransaction('https://paystack.invalid/'.$reference, 'race', $reference);
        }
    });
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = isset($id['people']) ? User::findOrFail($id['people'][$n]) : null;
    $me && Auth::setUser($me);
    $lot = isset($id['lot']) ? Auction::findOrFail($id['lot']) : null;
    $watch = $argv[1] === 'watch' ? app(WatchlistButton::class) : null;
    $watch?->mount($lot);
    $panel = $argv[1] === 'reserve' ? app(ReserveDecisionPanel::class) : null;
    $panel && $panel->proposal = ReserveNotMetProposal::findOrFail($id['proposal']);
    $bid = fn (string $amount) => app(BidPlacer::class)->place($id['lot'], $me, $amount, 'race-'.$n);
    $paid = fn () => new VerifiedTransaction('success', $id['cents'], 'ZAR', $id['reference'], $id['transaction']);
    $run = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]], 'current_team_uuid' => $id['uuid']]),
        'watch' => fn () => $watch->toggle(),
        'same' => fn () => $bid('105'),
        'rising' => fn () => $bid((string) (105 + $n * 5)),
        'buy' => fn () => $n % 2 ? app(BuyNowPurchaser::class)->buy($id['lot'], $me) : $bid((string) (110 + $n * 10)),
        'settle' => fn () => app(AuctionSettler::class)->settle($id['lot']) || throw new BidRejected('done already'),
        'reserve' => fn () => $n % 2 ? $panel->accept() : $panel->reject(),
        'pay' => fn () => app(SettlementPayer::class)->start($id['settlement'], $me),
        'paid' => fn () => app(SettlementPaymentRecorder::class)->apply($paid(), SettlementPaymentRecorder::FROM_WEBHOOK, ['settlement_id' => $id['settlement'], 'auction_id' => $id['lot']]),
        'unknown' => fn () => app(SettlementPaymentRecorder::class)->apply($paid(), SettlementPaymentRecorder::FROM_WEBHOOK, null),
        // The person who leaves is the first of the six; the others are the same person on other screens.
        'leave-bidding' => fn () => $n === 0 ? app(AccountEraser::class)->erase($me) : app(BidPlacer::class)->place($id['lots'][$n], $me, '105'),
        'leave-selling' => fn () => $n === 0 ? app(AccountEraser::class)->erase($me) : app(ListingManager::class)->publish($id['lots'][$n]),
        'leave-listing' => fn () => $n === 0 ? app(AccountEraser::class)->erase($me) : app(ListingManager::class)->create($me, ['category_id' => $id['category'], 'title' => 'Race', 'starting_price' => '100.00', 'bid_increment' => '5.00', 'ends_at' => now()->addDays(3)]),
        'edit' => fn () => $n % 2 ? $bid((string) (100 + $n * 5)) : app(ListingManager::class)->update($id['lot'], ['starting_price' => '400.00']),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    // Leaving takes the longest to begin; the others press a moment later, while it is under way.
    str_starts_with($argv[1], 'leave') && $n > 0 && usleep($n * 4_000);
    try {
        $run();
        echo 'fine';
    } catch (BidRejected|ListingRejected|SettlementActionRejected|AccountDeletionBlocked|HttpException) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$person = fn (): User => User::factory()->create(['email' => 'race-'.Str::uuid().'@example.test']);
$people = fn (): array => array_map(fn () => $person()->id, range(0, 5));
$winners = fn (int $lot) => DB::table('bids')->where('auction_id', $lot)->where('is_winning', true)->get();
$cents = fn (mixed $amount): int => (int) round((float) $amount * 100);

for ($round = 1; $round <= 3; $round++) {
    $seller = $person();
    $lot = fn (array $with = []): Auction => Auction::factory()->create($with + ['seller_id' => $seller->id, 'starting_price' => '100.00', 'current_price' => '100.00', 'bid_increment' => '5.00', 'ends_at' => now()->addHours(3)]);
    /** One winner, the highest bid, and the price of the lot is that bid. */
    $right = function (int $lot) use ($winners, $cents): bool {
        $won = $winners($lot);

        return $won->count() === 1 && $cents($won[0]->amount) === $cents(DB::table('bids')->where('auction_id', $lot)->max('amount'))
            && $cents($won[0]->amount) === $cents(DB::table('auctions')->where('id', $lot)->value('current_price'));
    };

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = DB::table('users')->where('email', $email)->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', ['people' => $people(), 'uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    $a = $lot();
    $said = six('watch', ['lot' => $a->id, 'people' => array_fill(0, 6, $person()->id)]);
    $say('the watch button pressed on six screens', $round, true, $said, DB::table('watchlists')->where('auction_id', $a->id)->count().' watched', 6);

    $a = $lot();
    $said = six('same', ['lot' => $a->id, 'people' => $people()]);
    $say('six people bid the same amount', $round, $right($a->id), $said, DB::table('bids')->where('auction_id', $a->id)->count().' bid', 1);

    $a = $lot();
    $said = six('rising', ['lot' => $a->id, 'people' => $people()]);
    $kept = DB::table('bids')->where('auction_id', $a->id)->count();
    $say('six rising bids', $round, $right($a->id) && $kept === ($said['fine'] ?? 0) && $cents($winners($a->id)[0]->amount) === 13000, $said, "{$kept} bids kept, highest wins", null);

    $a = $lot(['buy_now_price' => '300.00']);
    $said = six('buy', ['lot' => $a->id, 'people' => $people()]);
    $sales = DB::table('auction_settlements')->where('auction_id', $a->id)->count();
    $say('bought now while others bid', $round, $right($a->id) && $sales === 1 && $cents($winners($a->id)[0]->amount) === 30000 && $a->fresh()->status === 'ended', $said, "{$sales} sale", null);

    $win = function (User $buyer, array $with = []) use ($lot): Auction {
        $a = $lot($with);
        app(BidPlacer::class)->place($a, $buyer, '120');
        $a->fresh()->forceFill(['ends_at' => now()->subMinute()])->save();

        return $a;
    };
    $buyer = $person();
    $a = $win($buyer);
    $said = six('settle', ['lot' => $a->id]);
    $sales = DB::table('auction_settlements')->where('auction_id', $a->id)->get();
    $told = DB::table('notifications')->where('notifiable_id', $buyer->id)->where('type', 'like', '%AuctionWon%')->count();
    $say('one auction closed six times', $round, $sales->count() === 1 && $told === 1, $said, $sales->count()." sale, winner told {$told} time", 1);

    if ($sales->count() > 0) {
        app(SettlementLifecycle::class);
        AuctionSettlement::query()->whereKey($sales[0]->id)->update(['payment_due_at' => now()->addDays(3)]);
        $said = six('pay', ['settlement' => $sales[0]->id, 'people' => array_fill(0, 6, $buyer->id)]);
        $tries = SettlementPayment::query()->where('settlement_id', $sales[0]->id)->get();
        $say('one sale paid on six screens', $round, $tries->count() === 1, $said, $tries->count().' checkout', null);

        $said = six('paid', ['settlement' => $sales[0]->id, 'lot' => $a->id, 'cents' => (int) $sales[0]->amount_cents, 'reference' => $tries[0]->reference ?? '', 'transaction' => (string) random_int(1, PHP_INT_MAX)]);
        $events = DB::table('settlement_events')->where('settlement_id', $sales[0]->id)->where('type', 'paid')->count();
        $told = DB::table('notifications')->where('notifiable_id', $buyer->id)->where('type', 'like', '%SettlementPaid%')->count();
        $status = DB::table('auction_settlements')->where('id', $sales[0]->id)->value('status');
        $say('Paystack reports one payment six times', $round, $status === AuctionSettlement::PAID && $told === 1 && $events <= 1, $said, "{$status}, winner told {$told} time", 6);
    }

    $said = six('unknown', ['cents' => 100, 'reference' => $ref = 'race-'.Str::uuid(), 'transaction' => (string) random_int(1, PHP_INT_MAX)]);
    $found = DB::table('settlement_payments')->where('reference', $ref)->count();
    $say('an unknown payment reported six times', $round, $found === 1, $said, "{$found} held", 6);

    $a = $win($person(), ['reserve_price' => '500.00']);
    app(AuctionSettler::class)->settle($a);
    $offer = ReserveNotMetProposal::query()->where('auction_id', $a->id)->firstOrFail();
    $said = six('reserve', ['proposal' => $offer->id, 'people' => array_fill(0, 6, $seller->id)]);
    $sales = DB::table('auction_settlements')->where('auction_id', $a->id)->count();
    $answer = $offer->fresh()->status;
    $say('a low offer accepted and refused at once', $round, $answer !== 'pending' && $sales === ($answer === 'accepted' ? 1 : 0), $said, "{$answer}, {$sales} sale", null);

    $a = $lot();
    $said = six('edit', ['lot' => $a->id, 'people' => $people()]);
    $a->refresh();
    $first = DB::table('bids')->where('auction_id', $a->id)->min('amount');
    $say('the starting price raised while people bid', $round, $first === null ? $cents($a->current_price) === 40000 : $right($a->id) && $cents($a->starting_price) === 10000, $said, $first === null ? 'price changed, no bids' : 'bids kept, price as it was', null);

    // Somebody who has left leads nowhere, sells nothing and owns no new listing.
    foreach (['leave-bidding' => 'an account deleted while its owner bids', 'leave-selling' => 'an account deleted while its listings go live', 'leave-listing' => 'an account deleted while its owner lists'] as $what => $words) {
        $me = $person();
        $lots = array_map(fn () => $what === 'leave-bidding' ? $lot()->id : Auction::factory()->draft()->create(['seller_id' => $me->id])->id, range(0, 5));
        $said = six($what, ['people' => array_fill(0, 6, $me->id), 'lots' => $lots, 'category' => $a->category_id]);
        $gone = $me->fresh()->isAnonymised();
        $left = Bid::query()->where('bidder_id', $me->id)->where('is_winning', true)->count() + Auction::query()->where('seller_id', $me->id)->count();
        $lost = $what === 'leave-selling' && $gone ? ($said['fine'] ?? 0) - 1 : 0;
        $say($words, $round, ! $gone || ($left === 0 && $lost === 0), $said, ($gone ? 'gone' : 'still here').", {$left} left", null);
    }
}
echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
