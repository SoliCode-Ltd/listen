<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NewsletterDelivery extends Model
{
    public const STATUS_QUEUED = 'queued';

    // Claimed by one sender and going out right now (see NewsletterSender::drain).
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'newsletter_id',
        'user_id',
        'email',
        'locale',
        'is_test',
        'status',
        'error',
        'sent_at',
        // "mailbox" or "amazon": which service the email belongs to (App\Services\Newsletter\AmazonShare).
        'via',
        // "bounce" or "complaint", when an email sent through Amazon came back or was reported,
        // and when the site learned of it.
        'returned',
        'returned_at',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'sent_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function newsletter(): BelongsTo
    {
        return $this->belongsTo(Newsletter::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
