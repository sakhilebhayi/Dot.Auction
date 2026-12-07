<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works on the seller's listing desk, their companies and roles follow InfoDot within about a
 * minute, instead of only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the route is one of the listing desk's (DESK) and not one that must
 * stay open for money already owed (EnsureCompanyEntitled::SETTLEMENT), the request has the browser session, carries
 * no bearer token, someone is signed in with that session and their account is linked to InfoDot.
 *
 * Dot.Auction is an auction first. Its company check (EnsureCompanyEntitled) is in the web group, so it sees every
 * request; this follow is about the company side only and must never sit on a bidder's path, so it is NOT in the web
 * group. It is route middleware on the listing desk group in routes/web.php (creating, editing, publishing, cancelling
 * and deleting a listing, and its photos), and bootstrap/app.php orders it just ahead of the company check there. It
 * is not a Livewire persistent middleware either: every action on the listing desk is an ordinary request, and a
 * Livewire call (a bid, Buy Now, the bid panel's poll, the bell, a reserve decision) must never follow. The
 * catalogue, a lot's page and its photos, bidding, the watchlist, my bids and won lots, the settlement pages, paying,
 * Paystack's callback and webhook, the list of my listings (sold lots awaiting payment, the reserve decision), the
 * dashboard, Jetstream's pages, the operators' pages, broadcasting, sign-in and the health checks never reach it:
 * nobody is looked up, nothing is read from the cache, InfoDot is not asked and nothing is written, whoever is signed
 * in. The scheduled commands (settling, overdue marking, notices) are not HTTP requests and never pass through any
 * middleware. DESK says the same thing a second time in code, so a bidder's or a payment route that is one day added
 * to the desk group still does not follow.
 *
 * No route is passed through as a constant machine path: the desk has no poll, heartbeat or picture of its own (a
 * listing's photos are served by auctions.images.show, which is not a desk route).
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Auction is not one of
 * the platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out before the route runs, so nothing is left
 * half done: no listing, bid, reserve, sale or payment is changed by it, and their lots keep running, closing and
 * settling on time.
 */
class FollowBusinessContext
{
    /** The seller's listing desk: the only routes this ever acts on (less EnsureCompanyEntitled::SETTLEMENT). */
    public const DESK = ['seller.auctions.*'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $this->onTheDesk($request) || ! $request->hasSession() || filled($request->bearerToken())) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /** A listing desk route, and not one of those that stay open so money already owed can be seen and settled. */
    private function onTheDesk(Request $request): bool
    {
        return $request->routeIs(...self::DESK) && ! $request->routeIs(...EnsureCompanyEntitled::SETTLEMENT);
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
