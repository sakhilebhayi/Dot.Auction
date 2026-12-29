<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\LimitLivewireUpdates;
use App\Listeners\ApplyConnectEvent;
use App\Models\Auction;
use App\Models\AuctionCategory;
use App\Models\AuctionSettlement;
use App\Models\Bid;
use App\Models\SettlementPayment;
use App\Models\Team;
use App\Models\User;
use App\Models\Watchlist;
use App\Services\Auctions\BidPlacer;
use App\Services\Auctions\BidRejected;
use App\Sso\AuctionProvisioner;
use App\Support\BidIntegrity;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Http\Middleware\AuthenticateSession;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Concerns\BuildsSettlements;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Auction follow InfoDot at sign-in and while they
 * work on the seller's listing desk, and InfoDot's changes arrive as events that make this app ask InfoDot again.
 * Joining and leaving both go through the sync the older sign-in uses (SyncTeamsFromInfoDot), so a company is left
 * exactly one way and its owner never is. The catalogue, a lot's page, bidding and its polls, the buyer's pages, the
 * settlement pages, paying, Paystack's callback and webhook and the scheduled settlement never follow, whoever is
 * signed in, and nothing about a lot, a bid, a reserve, a sale or a payment changes when someone leaves a company.
 * With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BuildsSettlements;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const COLLEAGUE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** Everything that holds a lot, a bid, a reserve decision, a sale or a payment, and what a bidder holds. */
    private const BOOKS = [
        'auctions', 'auction_items', 'auction_images', 'bids', 'watchlists', 'reserve_not_met_proposals',
        'auction_settlements', 'settlement_events', 'settlement_payments', 'notifications',
    ];

    private FakeHub $hub;

    /** A person whose account is linked to InfoDot. They sell and they bid, like anyone here. */
    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'auction',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'auction',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        AuctionCategory::factory()->create();
        $this->user = User::factory()->withPersonalTeam()->create(['name' => 'Ada Seller']);
        $this->user->forceFill(['infodot_user_uuid' => self::PERSON])->save();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'auction',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** The Paystack fixtures swap the HTTP client for their own; InfoDot's stand-in is put back on the new one. */
    private function paystackAnswers(array $routes): void
    {
        $this->fakeHttp($routes);
        $this->hub->install();
    }

    /** The person opens the listing desk (the form for a new listing). */
    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('seller.auctions.create'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor', ?User $owner = null, ?User $member = null): Team
    {
        $team = Team::forceCreate(['user_id' => ($owner ?? User::factory()->withPersonalTeam()->create())->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach(($member ?? $this->user)->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team, ?User $user = null): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', ($user ?? $this->user)->id)->value('role');
    }

    /**
     * The books as they stand, one hash per table. Rows are put in order here, by their own content: not every table
     * has an id column (watchlists does not), and nothing here depends on the database's own order.
     *
     * @return array<string, string>
     */
    private function books(): array
    {
        $state = [];

        foreach (self::BOOKS as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$table] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'auction']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from ["`]team_user["`]/i', $sql) === 1));
    }

    /** A Livewire component's snapshot on a page, as the browser holds it. */
    private function wireSnapshot(TestResponse $page, string $name): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $name) {
                return $decoded;
            }
        }

        $this->fail("the {$name} component is not on the page");
    }

    /**
     * A real Livewire update request, as the browser sends it (Livewire's own test harness skips the HTTP middleware).
     *
     * @param  array<string, mixed>  $updates
     * @param  array<int, mixed>  $params
     */
    private function wire(string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
    {
        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
        ]]], ['X-Livewire' => 'true']);
    }

    /** What a seller sends to save a listing. */
    private function listing(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Connect test atlas',
            'description' => 'Boxed, with provenance letter.',
            'category_id' => AuctionCategory::query()->value('id'),
            'starting_price' => '100.00',
            'reserve_price' => '150.00',
            'buy_now_price' => '',
            'bid_increment' => '10.00',
            'starts_at' => '',
            'ends_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
        ], $overrides);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_auction_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('auction', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
        // The package's own default stands: the one route that reports the business chosen here is Jetstream's company switch.
        $this->assertSame(['current-team.update'], (array) config('dotconnect.business_choice.routes', []));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(function (): void {
            $this->open()->assertOk();
            $this->actingAs($this->user->fresh())->post(route('seller.auctions.store'), $this->listing())->assertRedirect();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(1, Auction::where('seller_id', $this->user->id)->count());
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);
        $before = $this->user->fresh()->getAttributes();

        $writes = $this->membershipRemovals(fn () => app(AuctionProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]));

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // As before this change: the sign-in hook writes nothing at all.
        $this->assertSame([], $this->writes);
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('seller.auctions.create'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('seller.auctions.create'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- where it sits -----------------------------------------------------------------------------

    public function test_the_follow_sits_on_the_listing_desk_only_and_runs_just_ahead_of_the_company_check(): void
    {
        $router = app('router');

        // Not in the web group, and not global: a lot's page, a bid (Livewire's endpoint) and the webhook are in that group.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddleware());
        $this->assertNotContains(FollowBusinessContext::class, app(Kernel::class)->getGlobalMiddleware());
        // Not a Livewire persistent middleware either: a Livewire call (a bid, a poll, the bell) never follows.
        $this->assertNotContains(FollowBusinessContext::class, app(PersistentMiddleware::class)->getPersistentMiddleware());

        $desk = [];

        foreach ($router->getRoutes() as $route) {
            // The middleware exactly as the router runs it: groups opened, priorities applied.
            $stack = $router->gatherRouteMiddleware($route);
            $name = (string) $route->getName();
            $isDesk = Str::is(FollowBusinessContext::DESK, $name) && ! in_array($name, EnsureCompanyEntitled::SETTLEMENT, true);

            // Every listing desk route carries the follow, and no other route in the application does.
            $this->assertSame($isDesk, in_array(FollowBusinessContext::class, $stack, true), $route->uri().' ('.$name.')');

            if ($isDesk) {
                $desk[] = $name;
                $at = array_search(FollowBusinessContext::class, $stack, true);
                // Directly ahead of the company check, and after the person is known.
                $this->assertSame(EnsureCompanyEntitled::class, $stack[$at + 1] ?? null, $name);
                $this->assertLessThan($at, array_search(Authenticate::class.':sanctum', $stack, true), $name);
                $this->assertLessThan($at, array_search(AuthenticateSession::class, $stack, true), $name);
                $this->assertTrue(str_starts_with($route->uri(), 'seller/auctions'), $route->uri());
                $stack = array_values(array_diff($stack, [FollowBusinessContext::class]));
            }

            // Naming the company check in the priority list moved it nowhere: on every route that has it, it still runs
            // straight after the web group's Livewire limiter, where bootstrap/app.php appends it.
            $check = array_search(EnsureCompanyEntitled::class, $stack, true);

            if ($check !== false) {
                $this->assertSame(LimitLivewireUpdates::class, $stack[$check - 1], $route->uri());
            }
        }

        sort($desk);
        $this->assertSame([
            'seller.auctions.cancel', 'seller.auctions.create', 'seller.auctions.destroy', 'seller.auctions.edit',
            'seller.auctions.images.destroy', 'seller.auctions.images.store', 'seller.auctions.publish', 'seller.auctions.store',
            'seller.auctions.update',
        ], $desk);
    }

    public function test_the_catalogue_bidding_payment_and_a_buyers_own_pages_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);

        $names = [
            'auctions.index', 'auctions.show', 'auctions.images.show',
            'buyer.bids', 'buyer.watchlist', 'buyer.watchlist.destroy', 'buyer.won',
            'settlements.index', 'settlements.show', 'settlements.pay', 'settlements.payment.callback', 'settlements.cancel',
            'webhooks.paystack', 'seller.auctions.index',
            'operator.settlement-payments.index', 'operator.settlement-payments.resolve',
            'dashboard', 'notifications.index', 'notifications.read-all', 'notifications.open', 'account.export', 'account.reauthenticate',
            'profile.show', 'teams.show', 'current-team.update', 'terms.show', 'policy.show', 'cookies',
            'login', 'logout', 'ecosystem.auth', 'health.realtime', 'csp.report', 'dotconnect.events', ...$livewire,
        ];

        foreach ($names as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }

        foreach (['broadcasting/auth', 'up', '/'] as $uri) {
            $route = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === $uri);

            $this->assertNotNull($route, $uri);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $uri);
        }
    }

    public function test_even_if_it_were_put_on_a_bidders_or_a_payment_route_it_would_do_nothing_there(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $this->actingAs($this->user->fresh());

        $keys = $this->connectCacheKeys(function (): void {
            $routes = [
                'auctions.show' => 'GET', 'settlements.pay' => 'POST', 'settlements.payment.callback' => 'GET', 'webhooks.paystack' => 'POST',
                'buyer.bids' => 'GET', 'dashboard' => 'GET', 'default.livewire.update' => 'POST',
                // On the desk group, but it shows sold lots awaiting payment and the reserve decision: left open.
                'seller.auctions.index' => 'GET',
            ];

            foreach ($routes as $name => $method) {
                $route = app('router')->getRoutes()->getByName($name);
                $request = Request::create('/'.str_replace(['{auction}', '{settlement}'], ['1', '1'], $route->uri()), $method);
                $request->setLaravelSession(app('session.store'));
                $request->setRouteResolver(fn () => $route);

                $response = app(FollowBusinessContext::class)->handle($request, fn () => response('carried on'));

                $this->assertSame('carried on', $response->getContent(), $name);
            }
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
    }

    // ---- following InfoDot on the listing desk ---------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_auction_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'admin', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        // The desk still opens: a listing is the person's own, whatever company they were in.
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertAuthenticated('web');
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);

        // The sync is the only thing asked to change a membership, and it is asked once for one answer.
        $calls = 0;
        $sync = app(SyncTeamsFromInfoDot::class);
        $this->app->bind(SyncTeamsFromInfoDot::class, function () use (&$calls, $sync) {
            return new class($calls, $sync) extends SyncTeamsFromInfoDot
            {
                public function __construct(private int &$calls, private SyncTeamsFromInfoDot $real) {}

                public function __invoke(User $user, array $identity, bool $followActive = true): void
                {
                    $this->calls++;
                    ($this->real)($user, $identity, $followActive);
                }
            };
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertSame(1, $calls);
        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame([['team_id' => $team->id, 'user_id' => $this->user->id]], $refusals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_gets_the_least_this_app_has(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('editor', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_saving_a_listing_follows_first_and_the_listing_is_saved_as_the_persons_own(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([]);

        $this->actingAs($this->user->fresh())->post(route('seller.auctions.store'), $this->listing())->assertRedirect();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $lot = Auction::where('seller_id', $this->user->id)->sole();
        $this->assertSame('Connect test atlas', $lot->title);
        $this->assertSame('draft', $lot->status);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three reads and no write: the person's "unreachable" mark, the package's copy of the answer, the fingerprint applied last.
        $this->assertCount(3, $keys);
        $this->assertContains(FollowBusinessContext::unreachableKey($this->user), $keys);
        $this->assertContains('dotconnect:applied:'.$this->user->id, $keys);
    }

    public function test_the_follow_never_touches_what_the_older_sign_in_remembered_about_the_personal_workspace(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: false, personal: true)]);

        // A refused personal workspace is the company check's word at the older sign-in. Following InfoDot on the desk
        // must never set it: it would close a bidder's own pages, bidding included.
        $this->open()->assertOk()->assertSessionMissing(EnsureCompanyEntitled::SESSION_KEY);
        $remembered = ['personal' => true];
        $this->withSession([EnsureCompanyEntitled::SESSION_KEY => $remembered])->actingAs($this->user->fresh())->get(route('seller.auctions.create'))
            ->assertSessionHas(EnsureCompanyEntitled::SESSION_KEY, $remembered);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        // Work is not held up either: a listing is saved while InfoDot is away.
        $this->actingAs($this->user->fresh())->post(route('seller.auctions.store'), $this->listing())->assertRedirect();

        // One attempt and one line, not one per request.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);
        $this->assertSame(1, Auction::where('seller_id', $this->user->id)->count());

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
        $this->assertAuthenticated('web');
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out_of_the_listing_desk_and_nothing_is_changed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        // A live lot of theirs with a standing bid, and a draft.
        $live = Auction::factory()->create(['seller_id' => $this->user->id, 'title' => 'Suspension test clock', 'reserve_price' => '500.00']);
        app(BidPlacer::class)->place($live, User::factory()->withPersonalTeam()->create(), '220.00');
        $draft = Auction::factory()->draft()->create(['seller_id' => $this->user->id, 'title' => 'Suspension test draft']);
        $this->infodotSays([], null, 'suspended');
        $books = $this->books();

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');

        // An action is stopped before it runs: the lots are as they were. (A new browser session each time: the guard
        // this test process holds still remembers the sign-out above.)
        foreach ([
            ['put', route('seller.auctions.update', $draft), $this->listing(['title' => 'Changed'])],
            ['post', route('seller.auctions.cancel', $live), []],
            ['delete', route('seller.auctions.destroy', $draft), []],
        ] as [$method, $url, $data]) {
            Auth::forgetGuards();
            $this->actingAs($this->user->fresh(), 'web')->{$method}($url, $data)->assertRedirect(route('login'));
        }

        Auth::forgetGuards();
        $this->actingAs($this->user->fresh(), 'web')->postJson(route('seller.auctions.images.store', $draft), [])->assertUnauthorized();

        $this->assertSame($books, $this->books());
        // The live lot keeps running with its bid and its reserve, and the scheduler will close it on time.
        $this->assertSame('active', $live->fresh()->status);
        $this->assertSame(1, $live->bids()->count());
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(fn () => $this->actingAs($this->user->fresh())->withToken('not-a-browser')->get(route('seller.auctions.create'))->assertOk());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_livewire_call_from_a_desk_page_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $bell = $this->wireSnapshot($this->open()->assertOk(), 'notification-bell');
        $this->infodotSays([], null, 'suspended'); // a followed request would sign the person out
        $this->travel(61)->seconds();

        $keys = $this->connectCacheKeys(fn () => $this->actingAs($this->user->fresh())->wire($bell, 'refresh')->assertOk());

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertAuthenticated('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- the catalogue, bidding, payment and settlement ------------------------------------------

    public function test_the_catalogue_a_lot_bidding_its_polls_and_the_buyers_pages_do_no_connect_work_even_for_a_suspended_person(): void
    {
        // The bidder is a member of a company InfoDot no longer lists AND is suspended there: a followed request would
        // remove them or sign them out. InfoDot is asked nothing, so it could be down for all a bidder cares.
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $bidder = $this->user;

        // A lot in its closing seconds, and one with a Buy Now price.
        $lot = Auction::factory()->create(['title' => 'Closing seconds test clock', 'ends_at' => now()->addSeconds(20)]);
        $instant = Auction::factory()->create(['title' => 'Buy now test lamp', 'buy_now_price' => '900.00']);
        $own = Auction::factory()->create(['seller_id' => $bidder->id, 'title' => 'The bidders own lot']);

        $keys = $this->connectCacheKeys(function () use ($bidder, $lot, $instant, $own): void {
            $this->actingAs($bidder->fresh());
            $this->get(route('dashboard'))->assertOk();
            $this->get(route('auctions.index'))->assertOk();
            $this->get(route('auctions.index', ['q' => 'clock']))->assertOk();
            $page = $this->get(route('auctions.show', $lot))->assertOk();
            $panel = $this->wireSnapshot($page, 'auctions.bid-panel');

            // The bid panel's poll, then the bid itself in the lot's last seconds, then the poll again.
            $this->wire($panel, 'snapshot')->assertOk();
            $this->wire($panel, 'refreshState')->assertOk();
            $placed = $this->wire($panel, 'placeBid', [], ['bidAmount' => '220.00'])->assertOk();
            $this->assertSame(1, Bid::where('auction_id', $lot->id)->where('bidder_id', $bidder->id)->count());
            $this->wire($placed->json('components.0.snapshot'), 'snapshot')->assertOk();

            // Buy Now on another lot.
            $instantPanel = $this->wireSnapshot($this->get(route('auctions.show', $instant))->assertOk(), 'auctions.bid-panel');
            $this->wire($instantPanel, 'buyNow')->assertOk();
            $this->assertSame('ended', $instant->fresh()->status);
            $this->assertSame(1, Bid::where('auction_id', $instant->id)->where('bidder_id', $bidder->id)->count());

            // The bell, the watchlist and the buyer's own pages.
            $this->wire($this->wireSnapshot($page, 'notification-bell'), 'refresh')->assertOk();
            Watchlist::create(['user_id' => $bidder->id, 'auction_id' => $lot->id]);
            $this->get(route('buyer.bids'))->assertOk();
            $this->get(route('buyer.watchlist'))->assertOk();
            $this->delete(route('buyer.watchlist.destroy', $lot))->assertRedirect();
            $this->get(route('buyer.won'))->assertOk();
            $this->get(route('notifications.index'))->assertOk();
            $this->get(route('profile.show'))->assertOk();
            $this->get(route('account.export'))->assertOk();
            // My listings: sold lots awaiting payment and the reserve decision live here, so it stays open too.
            $this->get(route('seller.auctions.index'))->assertOk()->assertSee('The bidders own lot');
            // The live feed's channel is authorised from the database, like the lot's page.
            $this->post('/broadcasting/auth', ['channel_name' => 'private-auction.'.$own->id, 'socket_id' => '1.1']);
            $this->get('/up')->assertOk();
        });

        $this->assertSame([], $keys, 'no Dot Connect cache read or write');
        $this->assertSame([], $this->hub->requests, 'InfoDot was never asked');
        $this->assertAuthenticated('web');
        $this->assertTrue($bidder->fresh()->belongsToTeam($team));
        $this->assertTrue((bool) Bid::where('auction_id', $lot->id)->where('bidder_id', $bidder->id)->value('is_winning'));
    }

    public function test_a_browser_that_only_carries_a_remember_me_cookie_does_no_connect_work_on_the_public_pages(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;

        $keys = $this->connectCacheKeys(function () use ($recaller): void {
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get('/')->assertOk();
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('cookies'))->assertOk();
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller)->get(route('login'));
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_paying_paystacks_callback_and_webhook_and_the_scheduled_settlement_do_no_connect_work(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');
        $winner = $this->user;
        $this->enablePaystack();
        [$settlement, , $seller] = $this->settlement(123450, [], $winner);
        $seller->forceFill(['infodot_user_uuid' => self::COLLEAGUE])->save();
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);
        // A lot of the suspended person's that has just closed with a winning bid: the scheduler settles it.
        $closed = Auction::factory()->create(['seller_id' => $winner->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->subMinute(), 'current_price' => '260.00']);
        Bid::forceCreate(['auction_id' => $closed->id, 'bidder_id' => User::factory()->withPersonalTeam()->create()->id, 'amount' => '260.00', 'is_winning' => true]);

        $this->paystackAnswers(['api.paystack.co/transaction/initialize' => $this->initializeResponse()]);

        $keys = $this->connectCacheKeys(function () use ($winner, $seller, $settlement, $closed): void {
            $this->actingAs($winner->fresh());
            $this->get(route('settlements.index'))->assertOk();
            $this->get(route('settlements.show', $settlement))->assertOk();
            $this->post(route('settlements.pay', $settlement))->assertRedirect('https://checkout.paystack.com/test-access-code');
            $payment = SettlementPayment::where('settlement_id', $settlement->id)->sole();

            // Paystack sends the winner back, and the charge is confirmed.
            $this->paystackAnswers(['api.paystack.co/transaction/verify/*' => $this->verifyResponse($payment->reference, 123450)]);
            $this->get(route('settlements.payment.callback', $settlement))->assertRedirect(route('settlements.show', $settlement));
            $this->assertSame(AuctionSettlement::PAID, $settlement->fresh()->status);

            // Paystack's own server says the same thing (no session at all), and again.
            $this->webhook($this->chargeSuccess($payment->fresh()))->assertOk();
            $this->webhook($this->chargeSuccess($payment->fresh()))->assertOk();

            // The seller's side of the sale, also suspended at InfoDot.
            $this->actingAs($seller->fresh());
            $this->get(route('settlements.show', $settlement))->assertOk();
            $this->get(route('seller.auctions.index'))->assertOk();

            // The scheduler: no request, no session, no middleware.
            foreach (['auction:settle-ended', 'auction:repair-unsettled', 'auction:mark-overdue-payments', 'auction:notify-ending-soon'] as $command) {
                $this->artisan($command)->assertSuccessful();
            }
            $this->assertSame('ended', $closed->fresh()->status);
            $this->assertSame(1, AuctionSettlement::where('auction_id', $closed->id)->where('seller_id', $winner->id)->count());
        });

        $this->assertSame([], $keys, 'no Dot Connect cache read or write');
        $this->assertSame([], $this->hub->requests, 'InfoDot was never asked');
        $this->assertAuthenticated('web');
        $this->assertTrue($winner->fresh()->belongsToTeam($team));
        $this->assertSame(AuctionSettlement::PAID, $settlement->fresh()->status);
    }

    // ---- what leaving a company does, and does not, change ---------------------------------------

    public function test_a_colleague_removed_in_infodot_keeps_their_lots_bids_watchlist_and_won_lots_and_the_books_are_untouched(): void
    {
        // The seller's company, with a colleague in it. The colleague sells too (a live lot with a standing bid and a
        // hidden reserve, and one that has just closed), and bids like anyone: a bid, a watch and a won lot to pay for.
        $colleague = User::factory()->withPersonalTeam()->create();
        $colleague->forceFill(['infodot_user_uuid' => self::COLLEAGUE])->save();
        $company = $this->memberOf(self::ACME, 'Acme', 'editor', owner: $this->user, member: $colleague);
        $stranger = User::factory()->withPersonalTeam()->create();

        $running = Auction::factory()->create(['seller_id' => $colleague->id, 'title' => 'Colleague running lot', 'reserve_price' => '800.00']);
        app(BidPlacer::class)->place($running, $stranger, '220.00');
        $closing = Auction::factory()->create(['seller_id' => $colleague->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->subMinute(), 'current_price' => '260.00']);
        Bid::forceCreate(['auction_id' => $closing->id, 'bidder_id' => $stranger->id, 'amount' => '260.00', 'is_winning' => true]);

        $elsewhere = Auction::factory()->create(['title' => 'Somebody elses lot']);
        app(BidPlacer::class)->place($elsewhere, $colleague, '220.00');
        Watchlist::create(['user_id' => $colleague->id, 'auction_id' => $elsewhere->id]);
        [$won] = $this->settlement(50000, [], $colleague);
        $this->hub->install();

        // Colleagues may not bid each other's lots up (BidIntegrity, read from the database inside the bid).
        $sellersLot = Auction::factory()->create(['seller_id' => $this->user->id, 'title' => 'The owners lot']);
        $this->assertTrue(BidIntegrity::sharesTeam($colleague->id, $this->user->id));
        try {
            app(BidPlacer::class)->place($sellersLot, $colleague, '220.00');
            $this->fail('a colleague of the seller was allowed to bid');
        } catch (BidRejected) {
            $this->assertSame(0, $sellersLot->bids()->count());
        }

        $books = $this->books();

        $this->infodotSays([], person: self::COLLEAGUE);
        $removals = $this->membershipRemovals(function (): void {
            $this->deliverEvent('member.removed', self::ACME, self::COLLEAGUE)->assertOk()->assertExactJson(['status' => 'accepted']);
        });
        $this->flushHeaders();

        // Exactly the membership went.
        $this->assertCount(1, $removals);
        $this->assertFalse($colleague->fresh()->belongsToTeam($company));
        $this->assertSame($this->user->id, $company->fresh()->user_id);

        // Lots, bids, reserves, watches, sales, payments and notices are exactly as they were: the colleague's lots are
        // still theirs and still running, and what they hold as a bidder is still theirs.
        $this->assertSame($books, $this->books());
        $this->assertSame([$colleague->id, 'active', '800.00'], [$running->fresh()->seller_id, $running->fresh()->status, $running->fresh()->reserve_price]);
        $this->assertSame($colleague->id, $won->fresh()->winner_id);
        $this->actingAs($colleague->fresh());
        $this->get(route('buyer.bids'))->assertOk()->assertSee('Somebody elses lot');
        $this->get(route('buyer.watchlist'))->assertOk()->assertSee('Somebody elses lot');
        $this->get(route('settlements.show', $won))->assertOk();
        $this->get(route('seller.auctions.index'))->assertOk()->assertSee('Colleague running lot');

        // The lot that had closed is settled by the scheduler as it always is, for the same seller.
        $this->artisan('auction:settle-ended')->assertSuccessful();
        $this->assertSame('ended', $closing->fresh()->status);
        $this->assertSame(1, AuctionSettlement::where('auction_id', $closing->id)->where('seller_id', $colleague->id)->where('winner_id', $stranger->id)->count());

        // The one thing a membership decides about bidding: they are no longer the seller's colleague, so the rule that
        // kept them off the seller's lots no longer applies to them. Bids placed before stand.
        $this->assertFalse(BidIntegrity::sharesTeam($colleague->id, $this->user->id));
        app(BidPlacer::class)->place($sellersLot, $colleague->fresh(), '220.00');
        $this->assertSame(1, $sellersLot->bids()->where('bidder_id', $colleague->id)->count());
    }

    public function test_a_seller_who_leaves_a_company_keeps_every_lot_and_goes_on_running_them(): void
    {
        $company = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($company);
        $live = Auction::factory()->create(['seller_id' => $this->user->id, 'title' => 'Leaver live lot', 'reserve_price' => '500.00']);
        app(BidPlacer::class)->place($live, User::factory()->withPersonalTeam()->create(), '220.00');
        $draft = Auction::factory()->draft()->create(['seller_id' => $this->user->id, 'title' => 'Leaver draft lot']);
        [$owed] = $this->settlement(70000, [], $this->user);
        $this->hub->install();
        $books = $this->books();

        $this->infodotSays([]);
        $this->actingAs($this->user->fresh())->get(route('seller.auctions.edit', $draft))->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($company));
        $this->assertSame($books, $this->books());

        // The desk goes on working for them: the draft is published, and the live lot and what they owe are as they were.
        $this->actingAs($this->user->fresh())->post(route('seller.auctions.publish', $draft))->assertRedirect();
        $this->assertSame('active', $draft->fresh()->status);
        $this->assertSame([$this->user->id, 'active', 1], [$live->fresh()->seller_id, $live->fresh()->status, $live->bids()->count()]);
        $this->actingAs($this->user->fresh())->get(route('settlements.show', $owed))->assertOk();
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(AuctionProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(AuctionProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        app(AuctionProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(1, $warnings);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_a_bidder_in_no_company_signs_in_and_nothing_of_theirs_is_changed(): void
    {
        $bidder = User::factory()->withPersonalTeam()->create();
        $bidder->forceFill(['infodot_user_uuid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'])->save();
        $lot = Auction::factory()->create();
        app(BidPlacer::class)->place($lot, $bidder, '220.00');
        Watchlist::create(['user_id' => $bidder->id, 'auction_id' => $lot->id]);
        $this->settlement(50000, [], $bidder);
        $this->hub->install();
        $this->infodotSays([], person: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd');
        $books = $this->books();
        // Their own workspace, already open (Jetstream opens it the first time the current team is read).
        $bidder->switchTeam($bidder->personalTeam());
        $workspace = $bidder->fresh()->current_team_id;

        app(AuctionProvisioner::class)->afterSignIn($bidder->fresh(), ['sub' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']);

        $this->assertSame($books, $this->books());
        $this->assertSame($workspace, $bidder->fresh()->current_team_id);
        $this->assertSame(0, $bidder->fresh()->teams()->count());
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_event_about_a_suspended_person_changes_nothing_and_ends_no_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliverEvent('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'auction']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $live = Auction::factory()->create(['seller_id' => $this->user->id, 'title' => 'Closed company test lot']);
        app(BidPlacer::class)->place($live, User::factory()->withPersonalTeam()->create(), '220.00');
        $books = $this->books();

        $this->deliverEvent('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliverEvent('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliverEvent('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($books, $this->books());
        $this->assertSame('active', $live->fresh()->status);
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'auction', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
