<?php

namespace App\Console\Commands;

use App\Models\PayLink;
use App\Services\Billing\PayLinkCheckout;
use App\Support\LiveServer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Every minute: "Pay now" links whose page was closed after paying get their account, bank
 * checks abandoned for a day are let go (never a paid one), and expired links close
 * (PayLinkCheckout::sweep). The paying browser has the first few minutes to itself: the sweep
 * makes an account only once it has been quiet that long.
 */
class SweepPayLinksCommand extends Command
{
    protected $signature = 'pay-links:sweep';

    protected $description = 'Finish paid pay links whose page was closed, let abandoned payments go and close expired links';

    public function handle(PayLinkCheckout $checkout): int
    {
        // Nothing to do before the pay_links table exists (a deploy just ahead of its migration).
        if (! PayLink::ready()) {
            return self::SUCCESS;
        }
        // Staging holds a copy of live's rows and live's Stripe keys: it must never retire or
        // finish them (E14). sweep() checks this again itself.
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('pay-links:sweep');

            return self::SUCCESS;
        }

        try {
            $done = array_filter($checkout->sweep());
        } catch (\Throwable $e) {
            // Ids only: never the error's own words, which may hold an email.
            Log::error('Pay links: the minute\'s sweep stopped.', ['error' => class_basename($e)]);

            return self::FAILURE;
        }
        if ($done !== []) {
            $this->info(implode(', ', array_map(fn (string $what, int $n): string => "{$what}: {$n}", array_keys($done), $done)));
        }

        return self::SUCCESS;
    }
}
