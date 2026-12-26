<?php

return [

    /*
    | Titan Pro allows 500 messages a day and 200 an hour
    | to addresses outside the mailbox domain. One admin click
    | sends up to whichever of those is still left.
    |
    | These are the mailbox's limits, and count only what the mailbox sends. The
    | part of a newsletter that leaves through Amazon (Emails → Mailbox) has its
    | own, typed there (App\Services\Newsletter\AmazonShare).
    */
    'daily_limit' => (int) env('NEWSLETTER_DAILY_LIMIT', 500),

    'hourly_limit' => (int) env('NEWSLETTER_HOURLY_LIMIT', 200),

    // Used by newsletter:work. That command is not on the scheduler.
    'per_minute' => (int) env('NEWSLETTER_PER_MINUTE', 3),

];
