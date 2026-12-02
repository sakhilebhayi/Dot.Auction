<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Display currency
    |--------------------------------------------------------------------------
    | The single source for the currency symbol shown anywhere an amount is
    | printed (bid panel, dashboard, listings, messages). Amounts themselves
    | are stored as decimal(12,2) and compared as integer cents. Use
    | App\Models\Auction::money() rather than hard-coding a symbol.
    */
    'currency_symbol' => env('AUCTION_CURRENCY_SYMBOL', 'R'),

    /*
    |--------------------------------------------------------------------------
    | Display timezone
    |--------------------------------------------------------------------------
    | Times are STORED in UTC (config app.timezone, never change it). People
    | read and type times in this zone: listing forms, the bid panel,
    | settlements, notifications and e-mail data. See App\Services\DisplayTime.
    */
    // Browser end-to-end suite only: binds a stand-in for InfoDot's redeem endpoint, and only in local or testing.
    'e2e_fake_infodot' => (bool) env('AUCTION_E2E_FAKE_INFODOT', false),

    'display_timezone' => env('AUCTION_DISPLAY_TIMEZONE', 'Africa/Johannesburg'),

    /*
    |--------------------------------------------------------------------------
    | Realtime
    |--------------------------------------------------------------------------
    | `enabled`: whether Reverb pushes live updates. Production runs without it
    | (BROADCAST_CONNECTION=log): set AUCTION_REALTIME_ENABLED=false there so
    | /up/realtime reports "polling mode" with a 200 instead of a 503, and
    | clients poll BidPanel::snapshot() every `poll_seconds`.
    */
    'realtime' => [
        'enabled' => (bool) env('AUCTION_REALTIME_ENABLED', true),
        'poll_seconds' => (int) env('AUCTION_POLL_SECONDS', 4),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bid rate limit
    |--------------------------------------------------------------------------
    | Maximum bid submissions per user within the decay window (seconds).
    | Every submission counts, accepted or not, to blunt scripted hammering.
    */
    'bid_rate_limit' => [
        'max_attempts' => (int) env('AUCTION_BID_MAX_PER_WINDOW', 20),
        'decay_seconds' => (int) env('AUCTION_BID_WINDOW_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Settlement currency
    |--------------------------------------------------------------------------
    | ISO 4217 code written to auction_settlements.currency. Amounts there
    | are integer minor units (cents). The symbol above is display only.
    */
    'currency_code' => env('AUCTION_CURRENCY_CODE', 'ZAR'),

    /*
    |--------------------------------------------------------------------------
    | Anti-snipe
    |--------------------------------------------------------------------------
    | A bid accepted when `snipe_window_minutes` or fewer remain (the exact
    | boundary counts) pushes ends_at out by `snipe_extension_minutes`.
    | `snipe_max_extensions` caps how many times one auction can be extended
    | in total; once reached, late bids are still accepted but the close no
    | longer moves. A window or maximum of 0 switches the feature off.
    */
    'snipe_window_minutes' => (int) env('AUCTION_SNIPE_WINDOW_MINUTES', 5),
    'snipe_extension_minutes' => (int) env('AUCTION_SNIPE_EXTENSION_MINUTES', 5),
    'snipe_max_extensions' => (int) env('AUCTION_SNIPE_MAX_EXTENSIONS', 6),

    /*
    |--------------------------------------------------------------------------
    | Ending-soon notices
    |--------------------------------------------------------------------------
    | auction:notify-ending-soon tells each watcher once, when an auction
    | has this many minutes or fewer left.
    */
    'ending_soon_window_minutes' => (int) env('AUCTION_ENDING_SOON_WINDOW_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Settlement sweep
    |--------------------------------------------------------------------------
    | auction:repair-unsettled (hourly) looks for ended auctions that have a
    | winner but no settlement because the queued hand-off was lost. It looks
    | back `lookback_days` (so sales that pre-date online settlement are never
    | back-filled) and leaves an auction alone for `grace_minutes` after it
    | closed, which is longer than the queue normally takes.
    */
    'settlement_sweep' => [
        'lookback_days' => (int) env('AUCTION_SWEEP_LOOKBACK_DAYS', 7),
        'grace_minutes' => (int) env('AUCTION_SWEEP_GRACE_MINUTES', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Seller listings
    |--------------------------------------------------------------------------
    */
    'listing' => [
        // Shortest and longest an auction may run, measured from the moment
        // it opens to the moment it closes.
        'min_duration_minutes' => (int) env('AUCTION_MIN_DURATION_MINUTES', 60),
        'max_duration_days' => (int) env('AUCTION_MAX_DURATION_DAYS', 30),
        // Largest price accepted for any money field, in whole currency units.
        'max_price' => (int) env('AUCTION_MAX_PRICE', 100000000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Listing images
    |--------------------------------------------------------------------------
    | Files live on the private `auction-images` disk and are only ever
    | served through the policy-checked auctions.images.show route.
    */
    'images' => [
        'max_per_auction' => (int) env('AUCTION_MAX_IMAGES', 6),
        'max_kilobytes' => (int) env('AUCTION_IMAGE_MAX_KB', 4096),
        // Reject anything that would decode to more pixels than this, so a
        // tiny file cannot expand into a memory-exhausting bitmap.
        'max_pixels' => (int) env('AUCTION_IMAGE_MAX_PIXELS', 16000000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Settlement payment
    |--------------------------------------------------------------------------
    | `payment_window_hours`: how long a winner has to pay, counted from when
    | the settlement is recorded (or, for sales recorded before online payment
    | was switched on, from when it was). Past it the settlement becomes
    | "payment overdue" and both sides are told. Nothing is relisted or
    | cancelled automatically; the seller decides.
    |
    | `operator_emails`: DEPRECATED and IGNORED for authorisation. Operator access is
    | the `users.is_platform_operator` flag (php artisan auction:operator {email}
    | [--revoke]). The key is read only by the one-time
    | `php artisan auction:operator --import-env`, which grants the flag to the
    | verified users it lists. Remove AUCTION_OPERATOR_EMAILS afterwards.
    */
    'payment_window_hours' => (int) env('AUCTION_PAYMENT_WINDOW_HOURS', 72),
    'operator_emails' => array_values(array_filter(array_map(
        fn ($e) => strtolower(trim($e)),
        explode(',', (string) env('AUCTION_OPERATOR_EMAILS', ''))
    ))),

];
