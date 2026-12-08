<?php

namespace App\Mail;

/**
 * The apology a member gets after their voice failed twice on a fault of ours
 * (Emails → Apology). Same design as a newsletter, without an unsubscribe link.
 */
class ApologyMail extends NewsletterMail {}
