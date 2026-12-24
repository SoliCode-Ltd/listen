<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An address the site stopped writing to by itself (App\Support\Mail\AutomaticNeverEmail): an email
 * to it came back for good, or its reader reported one as spam.
 */
class NeverEmailEntry extends Model
{
    /** An email came back for good: the address does not exist, or takes no mail. */
    public const BOUNCE = 'bounce';

    /** Its reader reported one of the site's emails as spam. */
    public const COMPLAINT = 'complaint';

    protected $fillable = [
        'email',
        'kind',
        'detail',
        'times',
        'noticed_at',
        'allowed_at',
    ];

    protected $casts = [
        'times' => 'integer',
        'noticed_at' => 'datetime',
        'allowed_at' => 'datetime',
    ];
}
