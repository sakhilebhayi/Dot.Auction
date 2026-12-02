<?php

namespace App\Support;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Sends a notice after the money or the bid is already committed. A failing notice is reported (and logged with what it
 * was for) but never turns a stored bid, a recorded payment or a marked-overdue sale into an error for the person or for
 * Paystack's retry.
 */
final class SafeNotify
{
    public static function send(?object $user, Notification $notification): void
    {
        if ($user === null || ! method_exists($user, 'notify')) {
            return;
        }

        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            report($e);
            Log::error('A notice could not be sent after its change was committed.', [
                'notification' => $notification::class,
                'error' => class_basename($e).': '.$e->getMessage(),
            ]);
        }
    }
}
