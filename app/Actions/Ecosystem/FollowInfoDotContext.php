<?php

namespace App\Actions\Ecosystem;

use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work on the seller's listing desk, not only when
 * they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last, hands it to the same
 * sync the older sign-in uses (SyncTeamsFromInfoDot), in the shape that sync already reads. So there is one set of
 * rules and one way in and out:
 * - the person joins the companies InfoDot lists, with InfoDot's role and name (an owner or administrator creates the
 *   company's team here; a member joins one that exists); a company that may not use Dot.Auction is left as it is;
 * - a company they hold here that InfoDot no longer lists is left by that sync's own revocation, exactly as at the
 *   older sign-in: the membership row goes, a current team that was it is cleared, and a company the person owns
 *   here is never detached (it is logged instead). It is the only removal in Dot.Auction that needs no acting person
 *   (Jetstream's RemoveTeamMember is the team owner's or the member's own act, nothing listens to its event, and
 *   neither path keeps a record of its own).
 *
 * What a membership is worth here, and so what joining or leaving one changes. In Dot.Auction a lot belongs to the
 * person who listed it (auctions.seller_id), never to a team, and so does every bid, watch, sale and payment. A company
 * decides three things only: which company the person's signed-in area is checked against (EnsureCompanyEntitled),
 * which company their activity is counted under for Dot.Notify and Dot.Analytics, and who may not bid against whom:
 * nobody may bid on, or Buy Now, a lot listed by someone they share a team with (BidIntegrity::sharesTeam, read from
 * the database inside the bid's own transaction). So after leaving a company a person may again bid on a former
 * colleague's lots, and after joining one they may no longer; bids already placed stand either way. Nothing else is
 * touched: lots the person listed or is running stay theirs and keep running, closing and settling on time; reserves,
 * reserve decisions, standing bids, sales, payment attempts and the payment records are not read or changed; and
 * everything the person holds as a bidder (their bids, watchlist, won lots, what they owe) is theirs and stays.
 *
 * An ordinary page load costs two cache reads and no write: the sync runs only when the answer changed.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered. A different answer is applied whenever it arrives. */
    private const APPLIED_SECONDS = 86400;

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn);

        Cache::put($key, $fingerprint, self::APPLIED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Auction.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
