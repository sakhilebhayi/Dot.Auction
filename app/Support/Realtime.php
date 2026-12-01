<?php

namespace App\Support;

/** Whether a real broadcaster is configured (Reverb, Pusher...), not the `log` or `null` driver the shared host runs. */
final class Realtime
{
    public static function enabled(): bool
    {
        return ! in_array((string) config('broadcasting.default'), ['log', 'null', ''], true);
    }
}
