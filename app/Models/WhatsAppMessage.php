<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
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
        'media',
        'sent_by',
        'status',
        'reason',
        'attempts',
        'claimed_at',
        'sent_at',
        'agent_conversation_id',
        'reply_key',
        // The "Pay now" button an agent's reply carries (App\Services\Billing\PayLinks); only once
        // its column is there (getFillable, keepsPayLink).
        'pay_link_id',
    ];

    protected $casts = [
        // A photo's or voice message's file as WhatsApp gave it (id, mime, sha256, voice), and what
        // was read from it for the agent (read, text, seconds, cost): App\Services\WhatsApp\WhatsAppMedia.
        'media' => 'array',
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

    /**
     * One line for it, as the admin reads it: its words, after what it is ("[Photo] Here's my
     * card"); a voice message with the words said in it, once they were written down; an agent's
     * reply that went with Listen's "Pay now" button, after "[Pay now button]" (never its address).
     */
    public function preview(): string
    {
        $words = trim((string) $this->body);
        if ($this->type === 'interactive' && self::keepsPayLink() && $this->pay_link_id) {
            return '[Pay now button]'.($words !== '' ? ' '.$words : '');
        }
        $said = $this->said();
        if ($said !== '') {
            $words = trim($words.' «'.$said.'»');
        }
        $kind = $this->kind();

        return $kind === null ? ($words !== '' ? $words : '—') : '['.$kind.']'.($words !== '' ? ' '.$words : '');
    }

    /** The words said in a voice message, as they were written down for the agent ('' when none were). */
    public function said(): string
    {
        $media = (array) ($this->media ?? []);

        return in_array($this->type, ['audio', 'voice'], true) && ($media['read'] ?? null) === 'ok' ? trim((string) ($media['text'] ?? '')) : '';
    }

    /**
     * Whether messages keep their photo's or voice message's file and what was read from it (the
     * media column, 2026_12_27_090000): until that migration runs, they are kept as before.
     */
    public static function keepsMedia(): bool
    {
        return once(fn (): bool => (bool) rescue(fn (): bool => Schema::hasColumn('whatsapp_messages', 'media'), false, false));
    }

    /**
     * pay_link_id is filled only once its column is there: until its migration runs (the files go
     * up before it), a message is written exactly as before, never with a column the table lacks.
     *
     * @return array<int, string>
     */
    public function getFillable()
    {
        $fillable = parent::getFillable();

        return self::keepsPayLink() ? $fillable : array_values(array_diff($fillable, ['pay_link_id']));
    }

    /**
     * Whether a reply can carry Listen's own "Pay now" button (the pay_link_id column,
     * 2026_12_28_090100): until that migration runs, the agent is not offered the button on
     * WhatsApp, and messages are kept as before.
     */
    public static function keepsPayLink(): bool
    {
        return once(fn (): bool => (bool) rescue(fn (): bool => Schema::hasColumn('whatsapp_messages', 'pay_link_id'), false, false));
    }
}
