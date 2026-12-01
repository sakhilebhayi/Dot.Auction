<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\AuctionSettlement;
use App\Models\SettlementEvent;
use App\Models\SettlementPayment;
use App\Services\Paystack\PaystackConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The list of every settlement payment, with those that need a person first: held (unmatched) money, and payments
 * Paystack reported a chargeback or a partial refund on. It never shows checkout links or secrets. The one action is
 * "Mark resolved" (EA-4): after the operator has dealt with the money in Paystack's dashboard, they close the item
 * here with a note, which goes into the sale's audit trail. Access is the `operator` middleware (the
 * users.is_platform_operator flag), applied on the route.
 */
class SettlementPaymentController extends Controller
{
    /** @var array<int, string> the statuses an operator can filter by, in tab order */
    private const FILTERS = [
        SettlementPayment::UNMATCHED,
        SettlementPayment::INITIATED,
        SettlementPayment::PAID,
        SettlementPayment::FAILED,
        SettlementPayment::EXPIRED,
        SettlementPayment::REFUNDED,
        SettlementPayment::RESOLVED,
    ];

    /** Reasons on an otherwise settled payment that still need a person. */
    public const ATTENTION_REASONS = ['disputed', 'partially_refunded'];

    public function index(Request $request): View
    {
        // `?show=attention` is the original filter name and keeps working; `?status=` adds the other statuses.
        $status = $request->query('status');
        if ($request->query('show') === 'attention') {
            $status = SettlementPayment::UNMATCHED;
        }
        $status = is_string($status) && in_array($status, self::FILTERS, true) ? $status : null;

        $query = SettlementPayment::query()
            ->with('settlement.auction')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status = 'unmatched' OR reason IN ('disputed', 'partially_refunded') THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        $counts = SettlementPayment::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($n) => (int) $n);

        return view('operator.settlement-payments', [
            'payments' => $query->paginate(50)->withQueryString(),
            'attention' => SettlementPayment::query()->where(fn ($q) => $q->where('status', SettlementPayment::UNMATCHED)->orWhereIn('reason', self::ATTENTION_REASONS))->count(),
            'attentionOnly' => $status === SettlementPayment::UNMATCHED,
            'status' => $status,
            'counts' => $counts,
            'allCount' => (int) $counts->sum(),
            'filters' => self::FILTERS,
            'config' => app(PaystackConfig::class),
        ]);
    }

    public function resolve(Request $request, SettlementPayment $payment): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);

        DB::transaction(function () use ($payment, $data, $request) {
            $settlement = $payment->settlement_id === null ? null : AuctionSettlement::query()->lockForUpdate()->find($payment->settlement_id);
            $locked = SettlementPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            $needsPerson = $locked->status === SettlementPayment::UNMATCHED || in_array($locked->reason, self::ATTENTION_REASONS, true);
            abort_unless($needsPerson, 422, 'This payment does not need a person.');

            $who = 'operator #'.$request->user()->getKey();
            $locked->forceFill([
                'status' => $locked->status === SettlementPayment::UNMATCHED ? SettlementPayment::RESOLVED : $locked->status,
                'reason' => $locked->status === SettlementPayment::UNMATCHED ? $locked->reason : null,
                'summary' => trim(($locked->summary ?? '').' Resolved by '.$who.' on '.now()->toDateString().': '.$data['note']),
            ])->save();

            if ($settlement !== null) {
                SettlementEvent::create([
                    'settlement_id' => $settlement->id,
                    'user_id' => $request->user()->getKey(),
                    'type' => 'operator_resolved',
                    'note' => 'Payment '.$locked->reference.' resolved: '.$data['note'],
                ]);
            }
        });

        return back()->with('flash.banner', 'Marked resolved. The note is on the payment and in the sale\'s history.');
    }
}
