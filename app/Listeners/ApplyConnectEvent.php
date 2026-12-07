<?php

namespace App\Listeners;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Events\ConnectEventReceived;

/**
 * A change InfoDot has just told Dot.Auction about (R-81).
 *
 * Anything about a person known here (added, removed, another role): the package has already dropped what it held for
 * them, so InfoDot is asked now and the answer is applied as it is on the seller's listing desk (FollowInfoDotContext,
 * and through it the sign-in sync). The event is the prompt, never the authority: nobody gains or loses a company on
 * an event alone. If InfoDot cannot be asked this fails, and InfoDot sends the event again later. A person InfoDot has
 * suspended is not touched here: the listing desk signs them out at their next request there. A company's new name is
 * taken as it is.
 *
 * A closed company changes nothing here by itself: lots, bids and sales belong to a person and carry on, and each
 * person leaves the company as InfoDot stops listing them. No lot, bid, reserve, watch, sale or payment is read or
 * changed by any event.
 *
 * Auto-discovered by Laravel from the handle() type-hint; do not also register it by hand or every event would be
 * applied twice.
 */
class ApplyConnectEvent
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (str_starts_with($event->type, 'member.') && filled($event->personUuid)) {
            $user = User::where('infodot_user_uuid', $event->personUuid)->first();

            if ($user) {
                ($this->follow)($user);
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type === ConnectEventReceived::COMPANY_UPDATED && filled($event->companyUuid) && is_string($name) && trim($name) !== '') {
            $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

            if ($team && $team->name !== $name) {
                $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
            }
        }
    }
}
