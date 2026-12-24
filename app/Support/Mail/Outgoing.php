<?php

namespace App\Support\Mail;

use App\Support\TitanMailbox;
use Closure;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Mail\Mailer;

/**
 * How one email leaves: through which service, and under which sender (SendingService makes these).
 * The mailer itself is only looked up when the email is sent, so a failure to reach it is the
 * sender's failure to handle, as it always was.
 */
final class Outgoing
{
    /**
     * @param  Closure(): Mailer  $resolve
     * @param  string  $kind  what is being sent, for the count (App\Support\Mail\EmailsSent)
     * @param  bool  $pinsFrom  whether the sender must be $fromAddress (a newsletter may name its own only where nothing real is sent)
     */
    public function __construct(
        private readonly Closure $resolve,
        public readonly string $kind,
        public readonly string $fromAddress,
        public readonly string $fromName,
        public readonly bool $amazon,
        public readonly bool $pinsFrom,
    ) {}

    public function mailer(): Mailer
    {
        return ($this->resolve)();
    }

    /** Sends one email to one address, counted as the kind this was made for. */
    public function send(string $to, Mailable $mail): void
    {
        EmailsSent::sending($this->kind, fn () => $this->mailer()->to($to)->send($mail));
    }

    /** Why it was not sent, in words for the admin: Amazon's answer, or the mailbox's. */
    public function explain(string $message): string
    {
        return $this->amazon ? AmazonSes::explain($message) : TitanMailbox::explainFailure($message);
    }
}
