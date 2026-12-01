<?php

namespace App\Notifications\Concerns;

use App\Models\AuctionSettlement;
use App\Services\Notify\NotifyClient;
use App\Services\Paystack\PaystackConfig;

/**
 * Shared bits of the settlement notices. In-app always; EA-5 (H-06): also an email through Dot.Notify, so a winner who
 * does not sign in still hears that payment is open or overdue. An event goes out only if config notify.events lists
 * it (Dot.Notify refuses events missing from its catalogue).
 */
trait DescribesSettlement
{
    use SendsNotifyEvent;

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database', ...$this->notifyChannel()];
    }

    /**
     * The Dot.Notify copy of a settlement notice. The settlement id plus the event name is the bucket, so a retry or a
     * second run of the same transition collapses at Notify.
     *
     * @param  array<string, string>  $extra
     * @return array{event: string, subject: string, bucket: string, data: array<string, string>}
     */
    protected function settlementEvent(string $event, array $extra = []): array
    {
        $notify = app(NotifyClient::class);
        $settlement = $this->settlement;

        return [
            'event' => $event,
            'subject' => (string) $settlement->auction_id,
            'bucket' => $event.':'.$settlement->id.(isset($extra['role']) ? ':'.$extra['role'] : ''),
            'data' => array_merge([
                'auction_title' => (string) ($settlement->auction->title ?? 'your auction'),
                'amount' => $notify->money($settlement->amount_cents / 100),
                'currency' => (string) $settlement->currency,
                'url' => $notify->pageUrl('settlements.show', $settlement),
            ], $extra),
        ];
    }

    protected function lot(AuctionSettlement $settlement): string
    {
        return '"'.($settlement->auction->title ?? 'your auction').'"';
    }

    protected function testModeNote(): string
    {
        return app(PaystackConfig::class)->isTestMode() ? ' This was a test payment: no real money moved.' : '';
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function payload(AuctionSettlement $settlement, string $type, string $title, string $message, array $extra = []): array
    {
        return array_merge([
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'auction_id' => $settlement->auction_id,
            'url' => route('settlements.show', $settlement),
        ], $extra);
    }
}
