<?php

namespace App\Models;

use App\Services\WhatsApp\WhatsAppReplies;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

/**
 * A business's WhatsApp number connected to Listen, and the agent that answers on it
 * (App\Services\WhatsApp\WhatsAppReplies). phone_number_id is Meta's id for the number: what
 * messages arrive for and are sent from. token is the number's own access token, kept
 * encrypted; a number without one uses the site's (services.whatsapp.token).
 */
class WhatsAppNumber extends Model
{
    public const ON = 'on';

    public const OFF = 'off';

    /** How it was connected: entered by an admin, or by its owner through Meta's sign-up. */
    public const MANUAL = 'manual';

    public const SIGNUP = 'signup';

    protected $table = 'whatsapp_numbers';

    protected $fillable = [
        'user_id',
        'agent_id',
        'phone_number_id',
        'waba_id',
        'display_phone_number',
        'verified_name',
        'token',
        'status',
        'connected_via',
        'settings',
        'last_message_at',
    ];

    protected $hidden = ['token'];

    protected $casts = [
        'token' => 'encrypted',
        'settings' => 'array',
        'last_message_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Its chats and their messages go with it (the database's links): the agent's replies
        // there still waiting to go out never will, so their credits go back first.
        static::deleting(function (WhatsAppNumber $number): void {
            rescue(fn () => app(WhatsAppReplies::class)->numberGone($number), null, false);
        });
        // A number Listen's team added, which its owner disconnected from their agent's page, is
        // connected again the moment the team gives it an agent in the admin: it shows on that
        // agent's page and keeps its messages again. One its owner connected through Meta's
        // sign-up comes back only through the sign-up (it has no token until then).
        static::saving(function (WhatsAppNumber $number): void {
            if ($number->agent_id !== null && $number->isDirty('agent_id') && ! $number->isSignup() && $number->isDisconnected()) {
                $settings = (array) $number->settings;
                unset($settings['disconnected_at'], $settings['left_agent_id']);
                $number->settings = $settings;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function threads(): HasMany
    {
        return $this->hasMany(WhatsAppThread::class, 'whatsapp_number_id');
    }

    public function isOn(): bool
    {
        return $this->status === self::ON;
    }

    /**
     * The token its messages are sent with: its own, or the site's. Its own one that cannot be
     * read (kept under another app key) counts as none. A number its owner connected through
     * Meta's sign-up has only its own: the site's token belongs to Listen's own WhatsApp
     * account, never to a member's number (one disconnected has none, and sends nothing).
     */
    public function accessToken(): string
    {
        try {
            $own = trim((string) $this->token);
        } catch (DecryptException) {
            Log::warning('WhatsApp: a number\'s own access token could not be read.', ['number' => $this->id]);
            $own = '';
        }
        if ($own !== '' || $this->isSignup()) {
            return $own;
        }

        return trim((string) config('services.whatsapp.token', ''));
    }

    /** Connected by its owner through Meta's sign-up (not entered by an admin). */
    public function isSignup(): bool
    {
        return $this->connected_via === self::SIGNUP;
    }

    /** Its owner disconnected it from their agent's page: kept, with its chats, and never answered. */
    public function isDisconnected(): bool
    {
        return ! empty(($this->settings ?? [])['disconnected_at']);
    }

    /** The number as people read it, or Meta's id while it is not known. */
    public function label(): string
    {
        return trim((string) $this->display_phone_number) !== '' ? (string) $this->display_phone_number : (string) $this->phone_number_id;
    }

    /**
     * The number inside a sentence: kept left to right as one piece (an Arabic sentence would
     * otherwise turn its groups of digits around). Works in plain text, where a <bdi> cannot.
     */
    public function labelInText(): string
    {
        return "\u{2066}".$this->label()."\u{2069}";
    }
}
