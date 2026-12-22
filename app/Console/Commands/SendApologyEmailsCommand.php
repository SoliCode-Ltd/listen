<?php

namespace App\Console\Commands;

use App\Services\Newsletter\ApologyEmail;
use Illuminate\Console\Command;

/**
 * Every five minutes: the members whose voice failed twice on a fault of ours, and the
 * apology each is owed once the voices are seen working again (ApologyEmail::run,
 * Emails → Apology). Does nothing while the email is off, before its table exists, or on
 * a server that is not the live site.
 */
class SendApologyEmailsCommand extends Command
{
    protected $signature = 'listen:apology-emails';

    protected $description = 'Send the apology owed to members whose voice failed twice on a fault of ours';

    public function handle(ApologyEmail $email): int
    {
        if (($blocker = $email->blocker()) !== null) {
            $this->line('Nothing to do: '.$blocker);

            return self::SUCCESS;
        }

        $done = $email->run();
        if (array_sum($done) > 0) {
            $this->info("Emails sent: {$done['sent']}, left out: {$done['left_out']}, could not be sent: {$done['failed']}, waiting: {$done['waiting']}.");
        }

        return self::SUCCESS;
    }
}
