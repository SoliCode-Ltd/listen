<?php

namespace App\Console\Commands;

use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\NewsletterSender;
use Illuminate\Console\Command;

/**
 * Sends the part of the newsletters that leaves through Amazon (App\Services\Newsletter\AmazonShare).
 * The schedule runs it every minute, in the background, for less than a minute each time, so a
 * batch of thousands goes out as a row of short runs. With nothing queued for Amazon it returns
 * at once. The mailbox's part is not sent here (NewsletterSender::sendNow, newsletter:work).
 */
class SendNewsletterAmazonShareCommand extends Command
{
    protected $signature = 'newsletter:amazon-share {--seconds=45 : How long this run may send for}';

    protected $description = 'Send the queued newsletter emails that leave through Amazon, inside the limits typed on Emails → Mailbox';

    public function handle(NewsletterSender $sender, AmazonShare $share): int
    {
        $sent = $sender->drainAmazon((int) $this->option('seconds'));
        $this->info('Sent '.$sent.' newsletter '.($sent === 1 ? 'email' : 'emails').' through Amazon.');

        $waiting = $share->queued();
        if ($waiting > 0 && ($reason = $share->waitingReason()) !== null) {
            $this->warn($waiting.' waiting. '.$reason);
        }

        return self::SUCCESS;
    }
}
