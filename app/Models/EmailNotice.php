<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One notice taken from Amazon about the site's email (App\Support\Mail\AmazonNotices): its id,
 * what it was about and how many addresses it added. Never an address, and never the notice's text.
 */
class EmailNotice extends Model
{
    /** An email came back for good. Its addresses are added to the automatic never-email list. */
    public const BOUNCE_PERMANENT = 'bounce_permanent';

    /** An email came back for now: a full inbox, a busy mailbox, an automatic reply. Counted only. */
    public const BOUNCE_TEMPORARY = 'bounce_temporary';

    /** A reader reported an email as spam. Their address is added to the automatic never-email list. */
    public const COMPLAINT = 'complaint';

    public const SUBSCRIBED = 'subscribed';

    public const UNSUBSCRIBED = 'unsubscribed';

    /** Anything else Amazon sends to the topic: a delivery, its own test message. */
    public const OTHER = 'other';

    public $timestamps = false;

    protected $fillable = [
        'message_id',
        'kind',
        'recipients',
        'received_at',
    ];

    protected $casts = [
        'recipients' => 'integer',
        'received_at' => 'datetime',
    ];
}
