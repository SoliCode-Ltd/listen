<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One WhatsApp message, in (the customer wrote) or out (sent to them by the agent, by the
 * business from Listen, or by the business from its own phone). wamid is Meta's id for it:
 * a message Meta delivers twice is kept, and answered, once.
 */
class WhatsAppMessage extends Model
{
    public const IN = 'in';

    public const OUT = 'out';

    // A customer's message: waiting for an answer, being answered, answered, left unanswered
    // (skipped, with the reason), or not answered after its tries (failed).
    public const PENDING = 'pending';

    public const ANSWERING = 'answering';

    public const ANSWERED = 'answered';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    // A message going out: written and waiting to be sent (queued; tried again when Meta could
    // not take it), then as Meta reports it, from sent to read; or failed for good.
    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    /**
     * What a customer sends that asks nothing: a reaction, a sticker, WhatsApp's own notices.
     * Kept, never answered (a reply to every sticker would be a reply to nothing).
     */
    public const NOT_ANSWERED = ['reaction', 'sticker', 'system', 'ephemeral', 'request_welcome'];

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'whatsapp_thread_id',
        'direction',
        'wamid',
        'type',
        'body',
        'sent_by',
        'status',
        'reason',
        'attempts',
        'claimed_at',
        'sent_at',
        'agent_conversation_id',
        'reply_key',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    /**
     * What a message is, when it is not words alone, as the admin reads it. The owner's agent
     * page shows these too (the customer's messages as sent), so none names another company.
     */
    public const KINDS = [
        'image' => 'Photo',
        'video' => 'Video',
        'audio' => 'Voice message',
        'voice' => 'Voice message',
        'document' => 'File',
        'sticker' => 'Sticker',
        'location' => 'Location',
        'contacts' => 'Contact card',
        'reaction' => 'Reaction',
        'order' => 'Order',
        'request_welcome' => 'Opened the chat',
        'revoke' => 'Deleted a message',
        'edit' => 'Edited a message',
        'unsupported' => 'A message that cannot be shown',
        'unknown' => 'A message that cannot be shown',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(WhatsAppThread::class, 'whatsapp_thread_id');
    }

    /** What it is when it is not words alone ("Photo"), or null. */
    public function kind(): ?string
    {
        $type = (string) $this->type;

        return in_array($type, ['text', 'button', 'interactive'], true) ? null : (self::KINDS[$type] ?? Str::headline($type));
    }

    /** One line for it, as the admin reads it: its words, after what it is ("[Photo] Here's my card"). */
    public function preview(): string
    {
        $words = trim((string) $this->body);
        $kind = $this->kind();

        return $kind === null ? ($words !== '' ? $words : '—') : '['.$kind.']'.($words !== '' ? ' '.$words : '');
    }
}
