<?php

namespace App\Services\Auctions;

use App\Models\AuctionSettlement;
use App\Models\SettlementPayment;
use App\Models\User;
use App\Services\Paystack\PaymentGatewayException;
use App\Services\Paystack\PaystackClient;
use App\Services\Paystack\PaystackConfig;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The winner's side of paying: start a Paystack payment, and confirm one on return.
 *
 * start(): inside one transaction with the settlement row locked, so two clicks (or two tabs) cannot
 * open two payments. A live, unexpired attempt is reused; expired ones are retired; otherwise a new
 * one is initialized with Paystack. The amount and currency come from the settlement row, never from
 * the request. If Paystack cannot be reached the transaction rolls back and nothing is left behind,
 * so the winner can simply try again.
 *
 * confirm(): asks Paystack (server to server) about the winner's most recent attempt; query
 * parameters on the return URL are never read. The decision is made by SettlementPaymentRecorder.
 */
class SettlementPayer
{
    public function __construct(
        private readonly PaystackConfig $config,
        private readonly PaystackClient $client,
        private readonly SettlementPaymentRecorder $recorder,
    ) {}

    /**
     * @throws SettlementActionRejected when the settlement cannot be paid right now
     * @throws PaymentGatewayException when Paystack could not be used (nothing was changed)
     */
    public function start(AuctionSettlement|string $settlement, User $user): SettlementPayment
    {
        if (! $this->config->canTakePayments()) {
            throw new SettlementActionRejected('Online payment is not available yet, so nothing is due now.');
        }

        $id = $settlement instanceof AuctionSettlement ? $settlement->getKey() : $settlement;

        // 1. Under the settlement lock: decide, and either reuse a live checkout or record a new attempt. The attempt row is
        //    committed before Paystack is called, so the reference exists even if this request dies mid-call.
        [$payment, $settlementRow] = DB::transaction(function () use ($id, $user) {
            $locked = $this->lockPayable($id, $user);

            SettlementPayment::query()
                ->where('settlement_id', $locked->id)
                ->where('status', SettlementPayment::INITIATED)
                ->where('expires_at', '<=', now())
                ->update(['status' => SettlementPayment::EXPIRED]);

            $live = SettlementPayment::query()
                ->where('settlement_id', $locked->id)
                ->where('status', SettlementPayment::INITIATED)
                ->whereNotNull('authorization_url')
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->first();

            if ($live !== null) {
                return [$live, $locked];
            }

            // Another request is asking Paystack for a checkout right now (double click, second tab): do not open a second one.
            $preparing = SettlementPayment::query()
                ->where('settlement_id', $locked->id)
                ->where('status', SettlementPayment::INITIATED)
                ->whereNull('authorization_url')
                ->where('created_at', '>', now()->subSeconds(self::PREPARING_SECONDS))
                ->exists();

            if ($preparing) {
                throw new SettlementActionRejected('Your payment is being prepared. Please try again in a moment.');
            }

            $payment = SettlementPayment::forceCreate([
                'settlement_id' => $locked->id,
                'provider' => 'paystack',
                'reference' => 'AUC-'.strtoupper((string) Str::ulid()),
                'amount_cents' => $locked->amount_cents,
                'currency' => $locked->currency,
                'status' => SettlementPayment::INITIATED,
                'initiated_by' => $user->getKey(),
                'expires_at' => now()->addMinutes($this->config->attemptTtlMinutes()),
            ]);

            return [$payment, $locked];
        }, TakeTurns::TRIES);

        if ($payment->authorization_url !== null) {
            return $payment;
        }

        // 2. Outside any transaction: the Paystack call can take seconds, and on SQLite an open write transaction blocks every
        //    other writer (bids included) for that long (EA-2, M-06).
        try {
            $result = $this->client->initializeTransaction(
                email: (string) $user->email,
                amountCents: $settlementRow->amount_cents,
                currency: $settlementRow->currency,
                reference: $payment->reference,
                callbackUrl: $this->callbackUrl($settlementRow),
                metadata: ['settlement_id' => $settlementRow->id, 'auction_id' => $settlementRow->auction_id],
            );

            if ($result->reference !== $payment->reference) {
                throw new PaymentGatewayException('Paystack sent an answer this app could not understand. Nothing was charged. Please try again later.', 'unexpected_response', true);
            }
        } catch (\Throwable $e) {
            // The attempt never reached the winner. FAILED (not deleted) keeps the reference on record in case Paystack did
            // create it; a webhook for it is still matched and recorded by SettlementPaymentRecorder.
            SettlementPayment::query()
                ->whereKey($payment->getKey())
                ->where('status', SettlementPayment::INITIATED)
                ->whereNull('authorization_url')
                ->update(['status' => SettlementPayment::FAILED]);

            throw $e;
        }

        // 3. Under the lock again: attach the checkout only if nothing changed meanwhile (paid by a webhook, cancelled).
        return DB::transaction(function () use ($payment, $result, $id, $user) {
            $this->lockPayable($id, $user);
            $fresh = SettlementPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            if ($fresh->status !== SettlementPayment::INITIATED) {
                throw new SettlementActionRejected('This payment changed while it was being prepared. Please reload the page.');
            }

            $fresh->forceFill(['authorization_url' => $result->authorizationUrl])->save();

            return $fresh;
        }, TakeTurns::TRIES);
    }

    /** Seconds an attempt without a checkout link counts as "being prepared" by another request. */
    private const PREPARING_SECONDS = 30;

    /**
     * Locks the settlement and checks it can be paid by this person right now.
     *
     * @throws SettlementActionRejected
     */
    private function lockPayable(string|int $id, User $user): AuctionSettlement
    {
        $locked = AuctionSettlement::query()->lockForUpdate()->find($id);

        if ($locked === null || ! $locked->isWinner($user)) {
            throw new SettlementActionRejected('Only the winner can pay for this sale.');
        }

        if ($locked->isPaid()) {
            throw new SettlementActionRejected('This sale is already paid. Nothing more is due.');
        }

        if (! $locked->isPayable()) {
            throw new SettlementActionRejected('This sale was cancelled by the seller. Nothing is due.');
        }

        return $locked;
    }

    /**
     * Where Paystack sends the winner back after paying. Built on the host configured as APP_URL, not the Host header of the
     * request that started the payment: a forged Host header must never decide where a person who has just paid is sent.
     * (TRUSTED_HOSTS already refuses such requests in production; this keeps the callback right where APP_URL is the host but
     * the check is off, and in tests.) Where APP_URL is still the localhost default the request's own root is used.
     */
    private function callbackUrl(AuctionSettlement $settlement): string
    {
        $path = route('settlements.payment.callback', $settlement, false);
        $app = parse_url((string) config('app.url'));
        $host = is_array($app) ? (string) ($app['host'] ?? '') : '';

        if ($host === '' || $host === 'localhost') {
            return url($path);
        }

        // The scheme of the request that is paying (https in production, whatever APP_URL says), the host of APP_URL.
        $scheme = request()->isSecure() ? 'https' : (string) ($app['scheme'] ?? 'https');

        return $scheme.'://'.$host.(isset($app['port']) ? ':'.$app['port'] : '').$path;
    }

    /**
     * @return string one of the SettlementPaymentRecorder outcomes, or 'no_attempt'
     *
     * @throws PaymentGatewayException when Paystack could not be asked (nothing was changed)
     */
    public function confirm(AuctionSettlement $settlement): string
    {
        $fresh = AuctionSettlement::query()->find($settlement->getKey());

        if ($fresh === null) {
            return 'no_attempt';
        }

        if ($fresh->isPaid()) {
            return SettlementPaymentRecorder::ALREADY_PAID;
        }

        $attempt = SettlementPayment::query()
            ->where('settlement_id', $fresh->id)
            ->whereIn('status', [SettlementPayment::INITIATED, SettlementPayment::EXPIRED])
            ->orderByDesc('id')
            ->first();

        if ($attempt === null) {
            return 'no_attempt';
        }

        return $this->recorder->apply($this->client->verifyTransaction($attempt->reference), SettlementPaymentRecorder::FROM_CALLBACK, null, $attempt);
    }
}
