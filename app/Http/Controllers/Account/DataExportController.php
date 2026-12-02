<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\AuctionSettlement;
use App\Models\SettlementPayment;
use App\Models\User;
use App\Models\Watchlist;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * EA-3 (M-04): a copy of the personal information Dot.Auction holds about the signed-in person (POPIA section 23),
 * as one JSON file. Only the person's own rows: the other side of a sale appears by role, never by name or email.
 */
class DataExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $at = fn ($value) => $value?->toIso8601String();

        $settlements = AuctionSettlement::query()
            ->with('auction:id,title')
            ->where(fn ($q) => $q->where('winner_id', $user->id)->orWhere('seller_id', $user->id))
            ->orderBy('id')
            ->get()
            ->map(fn (AuctionSettlement $s) => [
                'lot' => $s->auction?->title,
                'your_role' => $s->winner_id === $user->id ? 'buyer' : 'seller',
                'amount' => $s->amount_cents / 100,
                'currency' => $s->currency,
                'status' => $s->statusLabel(),
                'payment_due_at' => $at($s->payment_due_at),
                'paid_at' => $at($s->paid_at),
                'cancelled_at' => $at($s->cancelled_at),
                'recorded_at' => $at($s->created_at),
            ]);

        $data = [
            'exported_at' => now()->toIso8601String(),
            'platform' => 'Dot.Auction',
            'about' => 'The personal information Dot.Auction holds about you. Other people in your sales appear by role only.',
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $at($user->email_verified_at),
                'signs_in_through_infodot' => filled($user->infodot_user_uuid),
                'two_step_sign_in' => $user->two_factor_confirmed_at !== null,
                'created_at' => $at($user->created_at),
                'teams' => $user->allTeams()->pluck('name')->values(),
            ],
            'bids' => $user->bids()->with('auction:id,title')->orderBy('id')->get()->map(fn ($bid) => [
                'lot' => $bid->auction?->title,
                'amount' => (float) $bid->amount,
                'leading' => (bool) $bid->is_winning,
                'placed_at' => $at($bid->created_at),
            ]),
            'watching' => $user->watchlist()->with('auction:id,title')->get()->map(fn (Watchlist $w) => [
                'lot' => $w->auction?->title,
                'since' => $at($w->created_at),
            ]),
            'listings' => $user->auctions()->orderBy('id')->get()->map(fn ($lot) => [
                'title' => $lot->title,
                'status' => $lot->status,
                'starting_price' => (float) $lot->starting_price,
                'current_price' => (float) $lot->current_price,
                'starts_at' => $at($lot->starts_at),
                'ends_at' => $at($lot->ends_at),
                'created_at' => $at($lot->created_at),
            ]),
            'sales_and_purchases' => $settlements,
            'payments_you_started' => SettlementPayment::query()->where('initiated_by', $user->id)->orderBy('id')->get()->map(fn ($p) => [
                'reference' => $p->reference,
                'amount' => $p->amount_cents / 100,
                'currency' => $p->currency,
                'status' => $p->status,
                'started_at' => $at($p->created_at),
            ]),
            'notifications' => DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
                ->orderBy('created_at')->get(['type', 'data', 'read_at', 'created_at'])
                ->map(fn ($n) => [
                    'type' => class_basename((string) $n->type),
                    'content' => json_decode((string) $n->data, true),
                    'read_at' => $n->read_at,
                    'created_at' => $n->created_at,
                ]),
        ];

        return response()->streamDownload(
            fn () => print (json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'dot-auction-my-data-'.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, private'],
        );
    }
}
