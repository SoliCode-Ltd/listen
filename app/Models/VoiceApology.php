<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * An apology a member was owed after their voice failed twice on a fault of ours: the
 * failures it covers, and whether the email went or why it did not
 * (App\Services\Newsletter\ApologyEmail, Emails → Apology).
 */
class VoiceApology extends Model
{
    /** Claimed and on its way. One left like this for long was interrupted: it is never sent again by itself. */
    public const SENDING = 'sending';

    public const SENT = 'sent';

    /** No email, for the reason in the note (they made a voice meanwhile, written to lately, no address...). */
    public const SKIPPED = 'skipped';

    /** The email could not be sent (the note holds why); tried again a few times. */
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'failures' => 'integer',
        'tries' => 'integer',
        'first_failed_at' => 'datetime',
        'last_failed_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The table is there (its migration was run): until then nothing is looked for or sent. */
    public static function ready(): bool
    {
        return once(fn (): bool => rescue(fn () => Schema::hasTable('voice_apologies'), false, false));
    }
}
