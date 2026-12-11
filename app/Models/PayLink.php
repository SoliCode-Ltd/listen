<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * A "Pay now" link Listen's own agent sent in a chat (App\Services\Billing\PayLinks): one plan
 * and one billing, paid at /{ar|en}/pay/{token} without an account. The account is made with
 * the email typed there, once Stripe says the payment went through
 * (App\Services\Billing\PayLinkCheckout).
 *
 * The token is never kept in clear: its hash finds the row, and an encrypted copy gives the
 * same address back when a reply or a WhatsApp button is sent again. Rows are written only by
 * PayLinks and PayLinkCheckout.
 */
class PayLink extends Model
{
    public const OPEN = 'open';

    public const PAYING = 'paying';

    public const PAID = 'paid';

    public const CLAIMED = 'claimed';

    public const UNCLAIMED = 'paid_unclaimed';

    public const EXPIRED = 'expired';

    public const LOCKED = 'locked';

    /** Statuses in which Pay may still be pressed (and not expired). */
    public const PAYABLE = [self::OPEN, self::PAYING];

    /** Statuses in which money has been taken. */
    public const MONEY_TAKEN = [self::PAID, self::CLAIMED, self::UNCLAIMED];

    /** The token's length: Str::random(48), letters and digits only. */
    public const TOKEN_LENGTH = 48;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'token_encrypted', 'capture', 'session_hash', 'password_check'];

    protected $casts = [
        'quoted' => 'array',
        'capture' => 'encrypted:array',
        'created_account' => 'boolean',
        'attempts' => 'integer',
        'declines' => 'integer',
        'email_checks' => 'integer',
        'email_changes' => 'integer',
        'renewals' => 'integer',
        'bound_at' => 'datetime',
        'touched_at' => 'datetime',
        'paid_at' => 'datetime',
        'claimed_at' => 'datetime',
        'signed_in_at' => 'datetime',
        'handed_over_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /** The table is there (its migration was run): until then no link is made and the tool is not offered. */
    public static function ready(): bool
    {
        return once(fn (): bool => (bool) rescue(fn (): bool => Schema::hasTable('pay_links'), false, false));
    }

    /** The link a token opens; an empty or malformed token finds nothing. */
    public static function findByToken(string $token): ?self
    {
        if (preg_match('/^[A-Za-z0-9]{'.self::TOKEN_LENGTH.'}$/', $token) !== 1) {
            return null;
        }

        return self::query()->where('token_hash', hash('sha256', $token))->first();
    }

    /** The token in clear, read from its encrypted copy; null when it cannot be read (another APP_KEY). */
    public function token(): ?string
    {
        $token = rescue(fn () => Crypt::decryptString((string) $this->token_encrypted), null, false);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * {app.url}/{ar|en}/pay/{token}, in the link's own language unless one is given (E3): the
     * agent's tool runs outside the localized routes (the agent API, Meta's webhook, the
     * console), where route() cannot be trusted. Null when the token cannot be read.
     */
    public function url(?string $locale = null): ?string
    {
        $token = $this->token();
        if ($token === null) {
            return null;
        }

        $locale = ($locale ?? $this->locale) === 'en' ? 'en' : 'ar';

        return rtrim((string) config('app.url'), '/').'/'.$locale.'/pay/'.$token;
    }

    /** Pay may still be pressed: open or being paid, and not expired. */
    public function payable(): bool
    {
        return in_array($this->status, self::PAYABLE, true)
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The agent's chat that sent the link. */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'agent_conversation_id');
    }
}
