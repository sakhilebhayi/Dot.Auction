<?php

namespace Tests\Unit;

use App\Support\SafeNotify;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

class SafeNotifyTest extends TestCase
{
    public function test_a_failing_notice_is_swallowed_and_not_thrown_to_the_caller(): void
    {
        $user = new class
        {
            public function notify(mixed $notification): void
            {
                throw new \RuntimeException('Dot.Notify is down');
            }
        };

        SafeNotify::send($user, new Notification);
        $this->addToAssertionCount(1);
    }

    public function test_a_null_recipient_is_ignored(): void
    {
        SafeNotify::send(null, new Notification);
        $this->addToAssertionCount(1);
    }
}
