<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * EA-4 (M-01): the two shill-bidding defences the bid path applies inside its transaction.
 *
 *  - Nobody may bid on, or Buy Now, a lot listed by someone they share a team or company with. The seller's own
 *    account was already refused; a colleague bidding the price up is the same thing with a second login.
 *  - Every bid records where it came from as keyed hashes of the IP address and user agent (HMAC with the app key, so
 *    the stored value is not the address and cannot be reversed by trying addresses without the key). That is enough
 *    for an operator to see that two "different" bidders on one lot share a connection, and no more.
 */
final class BidIntegrity
{
    /**
     * Whether this person still has an account. Read inside the transaction and held until it ends, so an account cannot be
     * deleted while its owner bids, buys or lists, and nobody who has just left can still win a lot (AccountEraser locks the same row).
     */
    public static function hasAccount(User $user): bool
    {
        $person = User::query()->sharedLock()->find($user->getKey());

        return $person !== null && ! $person->isAnonymised();
    }

    public static function sharesTeam(int $userId, int $otherUserId): bool
    {
        if ($userId === $otherUserId) {
            return true;
        }

        $teamsOf = fn (int $id) => DB::table('teams')->where('user_id', $id)->pluck('id')
            ->merge(DB::table('team_user')->where('user_id', $id)->pluck('team_id'))
            ->map(fn ($teamId) => (int) $teamId)->unique();

        return $teamsOf($userId)->intersect($teamsOf($otherUserId))->isNotEmpty();
    }

    /**
     * @return array{ip_hash: ?string, user_agent_hash: ?string}
     */
    public static function provenance(): array
    {
        $request = app()->bound('request') ? request() : null;
        $hash = fn (?string $value) => ($value === null || $value === '') ? null : hash_hmac('sha256', $value, (string) config('app.key'));

        return [
            'ip_hash' => $hash($request?->ip()),
            'user_agent_hash' => $hash($request?->userAgent()),
        ];
    }
}
