<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * The offer shown to a member who pressed "Cancel subscription", and what came of it. Billing →
 * Cancel offers. Two kinds: before a renewal, a share off the next one (CancelOffers); in a failed
 * renewal's grace days, a share off the amount owed, paid now (UnpaidRenewalOffers).
 */
class CancelOffer extends Model
{
    /** 30% off the next renewal, nothing charged today. */
    public const KIND_RENEWAL = 'renewal';

    /** 30% off the renewal that did not go through, paid now. */
    public const KIND_UNPAID = 'unpaid';

    public const OUTCOME_ACCEPTED = 'accepted';

    public const OUTCOME_DECLINED = 'declined';

    /** Saw it and closed the dialog: neither took it nor cancelled. */
    public const OUTCOME_SEEN = 'seen';

    protected $fillable = [
        'user_id',
        'plan_id',
        'plan_name',
        'stripe_subscription_id',
        'percent',
        'price_cents',
        'off_cents',
        'currency',
        'locale',
        'shown_at',
        'accepted_at',
        'declined_at',
        'subscription_cancellation_id',
        'applies_at',
        'stripe_coupon_id',
        'kind',
        'stripe_invoice_id',
        'stripe_credit_note_id',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'percent' => 'integer',
            'price_cents' => 'integer',
            'off_cents' => 'integer',
            'shown_at' => 'datetime',
            'accepted_at' => 'datetime',
            'declined_at' => 'datetime',
            'applies_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function cancellation(): BelongsTo
    {
        return $this->belongsTo(SubscriptionCancellation::class, 'subscription_cancellation_id');
    }

    /**
     * Whether the table has the columns of the second kind. The code reaches the server before
     * its migration is run: until then there are only offers before a renewal, and no other.
     */
    public static function kindsReady(): bool
    {
        try {
            return Schema::hasColumn('cancel_offers', 'kind');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The offers before a renewal (all of them, while the table knows no other kind). */
    public function scopeRenewalOffers(Builder $query): Builder
    {
        return self::kindsReady() ? $query->where('kind', self::KIND_RENEWAL) : $query;
    }

    /** The offers in a failed renewal's grace days (none, while the table knows no other kind). */
    public function scopeUnpaidOffers(Builder $query): Builder
    {
        return self::kindsReady() ? $query->where('kind', self::KIND_UNPAID) : $query->whereRaw('1 = 0');
    }

    public function isUnpaid(): bool
    {
        return (string) ($this->kind ?? self::KIND_RENEWAL) === self::KIND_UNPAID;
    }

    /** Still open: seen, and neither accepted nor followed by a cancellation. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->whereNull('declined_at');
    }

    public function outcome(): string
    {
        // Paying the lower amount is taking it: pressing the button with a card that is
        // declined again is not.
        if ($this->isUnpaid()) {
            return match (true) {
                $this->paid_at !== null => self::OUTCOME_ACCEPTED,
                $this->declined_at !== null => self::OUTCOME_DECLINED,
                default => self::OUTCOME_SEEN,
            };
        }

        return match (true) {
            $this->accepted_at !== null => self::OUTCOME_ACCEPTED,
            $this->declined_at !== null => self::OUTCOME_DECLINED,
            default => self::OUTCOME_SEEN,
        };
    }

    public static function outcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            self::OUTCOME_ACCEPTED => 'Took the offer',
            self::OUTCOME_DECLINED => 'Cancelled anyway',
            default => 'Closed the dialog',
        };
    }

    /** Whether the subscription the offer was made on still renews today. */
    public function stillSubscribed(): bool
    {
        $subscription = BillingSubscription::query()
            ->where('user_id', $this->user_id)
            ->where('stripe_id', (string) $this->stripe_subscription_id)
            ->first();

        return $subscription !== null && $subscription->valid() && ! $subscription->onGracePeriod();
    }
}
