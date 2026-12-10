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
     * read (kept under another app key) counts as none.
     */
    public function accessToken(): string
    {
        try {
            $own = trim((string) $this->token);
        } catch (DecryptException) {
            Log::warning('WhatsApp: a number\'s own access token could not be read; the site\'s is used.', ['number' => $this->id]);
            $own = '';
        }

        return $own !== '' ? $own : trim((string) config('services.whatsapp.token', ''));
    }

    /** The number as people read it, or Meta's id while it is not known. */
    public function label(): string
    {
        return trim((string) $this->display_phone_number) !== '' ? (string) $this->display_phone_number : (string) $this->phone_number_id;
    }
}
