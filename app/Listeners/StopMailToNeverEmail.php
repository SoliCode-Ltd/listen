<?php

namespace App\Listeners;

use App\Support\Mail\NeverEmail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * Stops any email addressed to someone on the never-email list (App\Support\Mail\NeverEmail),
 * whoever sends it: a confirmation or reset link, a newsletter, an account email, or one added
 * later that knows nothing of the list. The site writes each email to one person, so the whole
 * message is stopped.
 */
class StopMailToNeverEmail
{
    public function handle(MessageSending $event): ?bool
    {
        $message = $event->message;

        foreach ([...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] as $address) {
            if (NeverEmail::holds($address->getAddress())) {
                Log::info(NeverEmail::LOG_LINE, ['subject' => (string) $message->getSubject()]);

                // False tells the mailer not to send.
                return false;
            }
        }

        return null;
    }
}
