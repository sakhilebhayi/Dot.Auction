<?php

use App\Models\Auction;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| App\Events\BidPlaced broadcasts on a PRIVATE "auction.{id}" channel (EA-5),
| authorised with AuctionPolicy::view() below. The user channel carries
| OutbidNotification and the Notification Bell.
|
*/

// EA-5 (L-04): a lot's live bid feed, for whoever may open the lot's page (AuctionPolicy::view, which hides drafts).
Broadcast::channel('auction.{auctionId}', function ($user, $auctionId) {
    $auction = is_string($auctionId) && ctype_digit($auctionId) ? Auction::query()->find((int) $auctionId) : null;

    return $auction !== null && Gate::forUser($user)->allows('view', $auction);
});

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return is_string($id) && ctype_digit($id) && $user->id === (int) $id;
});
