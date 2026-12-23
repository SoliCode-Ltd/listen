<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One customer writing to one WhatsApp number. Meta names them by a business-scoped user id
 * (bsuid, sent with every message) and by their phone number (wa_id) unless they use a username
 * and have not written for a while: one of the two at least. Replies are allowed for 24 hours
 * after they last wrote (last_in_at). paused_until holds the agent back for them, while the
 * business answers itself.
 */
class WhatsAppThread extends Model
{
    /** How long after a customer's message a free-form reply is allowed (Meta's customer service window). */
    public const WINDOW_HOURS = 24;

    protected $table = 'whatsapp_threads';

    protected $fillable = [
        'whatsapp_number_id',
        'bsuid',
        'wa_id',
        'name',
        'username',
        'last_in_at',
        'paused_until',
        'paused_by',
        'agent_conversation_id',
    ];

    protected $casts = [
        'last_in_at' => 'datetime',
        'paused_until' => 'datetime',
    ];

    public function number(): BelongsTo
    {
        return $this->belongsTo(WhatsAppNumber::class, 'whatsapp_number_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_thread_id');
    }

    /** The newest message, either way (the admin's list shows it). */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(WhatsAppMessage::class, 'whatsapp_thread_id')->latestOfMany();
    }

    /**
     * The newest message that says where the chat stands (the admin's list): a reaction, a
     * sticker or a notice after an unanswered question never hides it (WhatsAppMessage::NOT_ANSWERED).
     */
    public function latestStanding(): HasOne
    {
        return $this->hasOne(WhatsAppMessage::class, 'whatsapp_thread_id')->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->where(fn (Builder $q) => $q->where('direction', WhatsAppMessage::OUT)->orWhereNotIn('type', WhatsAppMessage::NOT_ANSWERED));
        });
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'agent_conversation_id');
    }

    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }

    /** Whether a reply may still be sent: the customer wrote within the last 24 hours. */
    public function windowOpen(): bool
    {
        return $this->last_in_at !== null && $this->last_in_at->gt(now()->subHours(self::WINDOW_HOURS));
    }

    /** Who the customer is, as the admin reads it: their name, username or number. */
    public function label(): string
    {
        foreach ([$this->name, $this->username !== null ? '@'.$this->username : null, $this->wa_id !== null ? '+'.$this->wa_id : null] as $label) {
            if (trim((string) $label) !== '') {
                return (string) $label;
            }
        }

        return 'Customer '.$this->id;
    }
}
