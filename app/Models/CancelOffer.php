<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The offer shown to a member who pressed "Cancel subscription" (App\Services\Billing\CancelOffers),
 * and what came of it. Billing → Cancel offers.
 */
class CancelOffer extends Model
{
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

    /** Still open: seen, and neither accepted nor followed by a cancellation. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->whereNull('declined_at');
    }

    public function outcome(): string
    {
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
