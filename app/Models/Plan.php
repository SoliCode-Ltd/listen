<?php

namespace App\Models;

use App\Services\Billing\StripePricePlans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    public const KIND_SUBSCRIPTION = 'subscription';

    /** A one-time character pack: bought once, never renews. */
    public const KIND_PACK = 'pack';

    /** How long each buyer keeps the plan's discount. */
    public const DISCOUNT_FIRST_PAYMENT = 'once';

    public const DISCOUNT_FIRST_MONTHS = 'repeating';

    public const DISCOUNT_FOREVER = 'forever';

    protected static function booted(): void
    {
        // Members who bought at the price a plan leaves keep paying it, so it
        // must keep meaning this plan.
        static::updating(function (Plan $plan): void {
            foreach (['stripe_price_monthly' => 'monthly', 'stripe_price_yearly' => 'yearly'] as $column => $cycle) {
                if ($plan->isDirty($column)) {
                    app(StripePricePlans::class)->rememberPlanPrice($plan, $plan->getOriginal($column), $cycle);
                }
            }
        });
    }

    protected $fillable = [
        'slug',
        'name',
        'name_en',
        'name_ar',
        'description_en',
        'description_ar',
        'price_cents',
        'discount_percentage',
        'discount_ends_at',
        'discount_duration',
        'discount_duration_months',
        'monthly_minutes',
        'monthly_chars',
        'premium_voice_minutes',
        'monthly_requests',
        'daily_requests',
        'max_chars_per_request',
        'allow_overage',
        'commercial_use_allowed',
        'processing_priority',
        'voice_tier',
        'features',
        'features_en',
        'features_ar',
        'button_text_en',
        'button_text_ar',
        'is_active',
        'is_featured',
        // Stripe integration
        'stripe_product_id',
        'stripe_price_monthly',
        'stripe_price_yearly',
        'stripe_coupon_id',
        // Hybrid TTS fields
        'tts_provider_policy',
        'dialogue_enabled',
        'custom_prompt_enabled',
        'sound_effects_enabled',
        'quality_tier',
        'queue_priority_weight',
        'recent_voices_days',
        // Voice cloning
        'voice_cloning_enabled',
        'video_dubbing_enabled',
        // Voice Design
        'voice_design_enabled',
        'voice_design_max_voices',
        'voice_design_monthly_voices',
        'voice_design_unlimited',
        'video_dubs_per_month',
        'video_dub_max_seconds',
        'voice_cloning_max_voices',
        'download_formats',
        'kind',
        'pack_days',
        // Pricing page
        'pricing_lines',
        'pricing_extra_lines_en',
        'pricing_extra_lines_ar',
        'pricing_use_custom_text',
        // Developer API
        'api_access_enabled',
        'api_requests_per_minute',
        'api_concurrency',
        // Voice agents (App\Support\Agents\AgentAccess)
        'agents_enabled',
        'agents_max',
        'agent_minutes_per_month',
        'agent_concurrent_calls',
        'agent_max_call_minutes',
        // Speech to text (App\Support\Transcription\TranscriptionAccess)
        'transcription_enabled',
        'transcription_minutes_month',
        'transcription_max_file_minutes',
        'transcription_priority',
        'transcription_concurrent_jobs',
    ];

    protected $casts = [
        'features' => 'array',
        'features_en' => 'array',
        'features_ar' => 'array',
        'allow_overage' => 'boolean',
        'commercial_use_allowed' => 'boolean',
        'is_active' => 'boolean',
        'is_featured' => 'boolean',
        'dialogue_enabled' => 'boolean',
        'custom_prompt_enabled' => 'boolean',
        'sound_effects_enabled' => 'boolean',
        'queue_priority_weight' => 'integer',
        'discount_percentage' => 'integer',
        'discount_ends_at' => 'datetime',
        'discount_duration_months' => 'integer',
        'voice_cloning_enabled' => 'boolean',
        'video_dubbing_enabled' => 'boolean',
        'voice_design_enabled' => 'boolean',
        'voice_design_max_voices' => 'integer',
        'voice_design_monthly_voices' => 'integer',
        'voice_design_unlimited' => 'boolean',
        'video_dubs_per_month' => 'integer',
        'video_dub_max_seconds' => 'integer',
        'voice_cloning_max_voices' => 'integer',
        'download_formats' => 'array',
        'pricing_lines' => 'array',
        'pricing_extra_lines_en' => 'array',
        'pricing_extra_lines_ar' => 'array',
        'pricing_use_custom_text' => 'boolean',
        'pack_days' => 'integer',
        'daily_requests' => 'integer',
        'api_access_enabled' => 'boolean',
        'api_requests_per_minute' => 'integer',
        'api_concurrency' => 'integer',
        'agents_enabled' => 'boolean',
        'agents_max' => 'integer',
        'agent_minutes_per_month' => 'integer',
        'agent_concurrent_calls' => 'integer',
        'agent_max_call_minutes' => 'integer',
        'transcription_enabled' => 'boolean',
        'transcription_minutes_month' => 'integer',
        'transcription_max_file_minutes' => 'integer',
        'transcription_priority' => 'boolean',
        'transcription_concurrent_jobs' => 'integer',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function isPack(): bool
    {
        return $this->kind === self::KIND_PACK;
    }

    /** Whether members may write their own voice direction (the dashboard and the extension). */
    public function allowsCustomPrompt(): bool
    {
        $rawSlug = (string) ($this->slug ?? '');
        $slug = strtolower(trim((string) (preg_replace('/[\x{FEFF}\x{200B}\x{200C}\x{200D}\x{2060}]/u', '', $rawSlug) ?? $rawSlug)));

        return $slug !== 'starter' && (bool) ($this->custom_prompt_enabled ?? false);
    }

    /**
     * Monthly plans only: what members can subscribe to, trial, or be moved to.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeSubscriptionPlans($query)
    {
        return $query->where(fn ($q) => $q->where('kind', self::KIND_SUBSCRIPTION)->orWhereNull('kind'));
    }

    /**
     * @param  Builder<Plan>  $query
     */
    public function scopePacks($query)
    {
        return $query->where('kind', self::KIND_PACK);
    }

    /** How many days a pack lasts once bought. */
    public function packDays(): int
    {
        return max(1, (int) ($this->pack_days ?: 30));
    }

    /**
     * Get the Stripe price ID for the given billing cycle.
     *
     * @param  string  $cycle  'monthly' or 'yearly'
     */
    public function getStripePriceId(string $cycle): ?string
    {
        return $cycle === 'yearly'
            ? $this->stripe_price_yearly
            : $this->stripe_price_monthly;
    }

    /**
     * Check if Stripe is configured for this plan.
     */
    public function hasStripeConfig(): bool
    {
        return ! empty($this->stripe_price_monthly) || ! empty($this->stripe_price_yearly);
    }

    /**
     * Get localized plan name.
     * Priority: locale-specific field > translation file > fallback name
     */
    public function getLocalizedName(?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        // Try locale-specific field (admin-configured)
        $field = "name_{$locale}";
        if (! empty($this->$field)) {
            return $this->$field;
        }

        // Try translation file (ui.pricing.plan_name_{slug})
        $transKey = "ui.pricing.plan_name_{$this->slug}";
        $translated = __($transKey, [], $locale);
        if ($translated !== $transKey) {
            return $translated;
        }

        // Fallback to default name
        return $this->name ?? $this->slug;
    }

    /**
     * Get localized plan description.
     * Priority: locale-specific field > translation file > empty
     */
    public function getLocalizedDescription(?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        // Try locale-specific field (admin-configured)
        $field = "description_{$locale}";
        if (! empty($this->$field)) {
            return $this->$field;
        }

        // Try translation file
        $transKey = "ui.pricing.plan_desc_{$this->slug}";
        $translated = __($transKey);
        if ($translated !== $transKey) {
            return $translated;
        }

        return '';
    }

    /**
     * Get localized features array.
     * Priority: locale-specific features > empty (will trigger auto-generation)
     *
     * @return array<int, array{label: string, value: string, icon: string}>|null
     */
    public function getLocalizedFeatures(?string $locale = null): ?array
    {
        $locale = $locale ?? app()->getLocale();

        $field = "features_{$locale}";
        $features = $this->$field;

        if (is_array($features) && ! empty($features)) {
            return $features;
        }

        // Return null to signal auto-generation should be used
        return null;
    }

    /**
     * Get localized button text.
     */
    public function getLocalizedButtonText(?string $locale = null): ?string
    {
        $locale = $locale ?? app()->getLocale();

        $field = "button_text_{$locale}";

        return ! empty($this->$field) ? $this->$field : null;
    }

    /**
     * Check if this plan has an active (non-expired) discount.
     */
    /**
     * This plan as it is charged on a move down to it: the same plan with no welcome
     * offer (App\Services\Billing\PlanChanges). A standing offer stays: it is the
     * plan's price. A copy to read prices from, never saved.
     */
    public function withoutOffer(): static
    {
        if ($this->hasStandingOffer()) {
            return $this;
        }

        $plan = clone $this;
        $plan->forceFill(['discount_percentage' => 0, 'discount_ends_at' => null]);

        return $plan;
    }

    public function hasActiveDiscount(): bool
    {
        if (empty($this->discount_percentage) || $this->discount_percentage <= 0) {
            return false;
        }

        if ($this->discount_ends_at === null) {
            return true; // No end date means indefinite discount
        }

        return $this->discount_ends_at->isFuture();
    }

    /**
     * A standing offer: one each buyer keeps for as long as they stay subscribed. Its
     * price is then what the plan costs a month for everyone, not a welcome for a first
     * payment: a move down to the plan and a free trial of it pay it too
     * (App\Services\Billing\PlanChanges, TrialSubscriptionService). Monthly billing only,
     * as every offer.
     */
    public function hasStandingOffer(): bool
    {
        return $this->hasActiveDiscount() && $this->discountDuration() === self::DISCOUNT_FOREVER;
    }

    /** The setting where the price offer tool keeps the main price it gave each plan (slug => cents). */
    public const PRICE_OFFER_MAIN_PRICES = 'price_offer_main_prices';

    /**
     * Whether this plan's price today went on sale with a standing offer, running or run out
     * (scripts/support/price_offer.php keeps the list): a member on this price may hold that
     * offer for good, and so pay less than the price.
     */
    public function soldWithStandingOffer(): bool
    {
        if ($this->hasStandingOffer()) {
            return true;
        }
        $kept = json_decode((string) SiteSetting::get(self::PRICE_OFFER_MAIN_PRICES, ''), true);

        return is_array($kept) && (int) $this->price_cents > 0 && (int) ($kept[(string) $this->slug] ?? 0) === (int) $this->price_cents;
    }

    /** A month of this plan for a member who gets no welcome offer: the price, less a standing offer. */
    public function getStandingPriceCents(): int
    {
        return $this->hasStandingOffer() ? $this->getDiscountedPriceCents() : (int) $this->price_cents;
    }

    /**
     * A month at this plan's price today for a member who bought it with its standing offer,
     * running or run out (they hold it for good): the lowest anyone on this price pays. The
     * price itself for a plan never sold with one, or once the offer's share is no longer
     * known (the offer was cleared from the plan, not left to run out).
     */
    public function getSoldPriceCents(): int
    {
        $percent = (int) $this->discount_percentage;

        return $this->soldWithStandingOffer() && $percent > 0 && $percent < 100
            && (string) $this->discount_duration === self::DISCOUNT_FOREVER
            ? (int) round($this->price_cents * (1 - $percent / 100))
            : (int) $this->price_cents;
    }

    /**
     * Whether what members on this plan's price today pay each month is known: false once a
     * standing offer it was sold with has been cleared from the plan (its holders still pay
     * less, by a share no longer written here), so no saving is worked out for them.
     */
    public function soldPriceIsKnown(): bool
    {
        return ! $this->soldWithStandingOffer() || $this->getSoldPriceCents() < (int) $this->price_cents;
    }

    /**
     * What paying yearly really saves, in percent, compared with twelve months at the price
     * members pay: the yearly discount set in Billing, unless plans are sold with a standing
     * offer. A year is the yearly discount off the plan's price with no offer on top, so beside
     * "$12.86 less 30% every month" a year at 50% off costs 28% less than twelve months, not
     * 50%. With such plans on sale: the lowest saving among them, rounded down, so that what
     * an email says is true for every member it reaches.
     */
    public static function yearlySavingPercent(): int
    {
        $yearly = SiteSetting::yearlyDiscountPercent();
        if ($yearly <= 0) {
            return 0;
        }

        $lowest = null;
        foreach (self::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->get() as $plan) {
            $sold = $plan->getSoldPriceCents();
            if ($sold <= 0 || $sold >= (int) $plan->price_cents) {
                continue;
            }
            $saving = (int) floor(100 * (1 - $plan->getEffectiveYearlyPriceCents($yearly) / (12 * $sold)) + 1e-9);
            $lowest = $lowest === null ? $saving : min($lowest, $saving);
        }

        return $lowest === null ? $yearly : max(0, min($yearly, $lowest));
    }

    /** The Stripe coupon of a standing offer, for a monthly subscription that did not come through the checkout. */
    public function standingCouponId(string $cycle): ?string
    {
        $coupon = trim((string) $this->stripe_coupon_id);

        return $cycle !== 'yearly' && $coupon !== '' && $this->hasStandingOffer() ? $coupon : null;
    }

    /**
     * How long each buyer keeps the discount: the first payment only (the
     * default), the first few months, or for as long as they stay subscribed.
     */
    public function discountDuration(): string
    {
        $duration = (string) ($this->discount_duration ?? '');

        if ($duration === self::DISCOUNT_FIRST_MONTHS && $this->discountMonths() !== null) {
            return self::DISCOUNT_FIRST_MONTHS;
        }

        return $duration === self::DISCOUNT_FOREVER ? self::DISCOUNT_FOREVER : self::DISCOUNT_FIRST_PAYMENT;
    }

    /**
     * For a "first few months" discount: how many monthly payments it covers (2 to 12).
     */
    public function discountMonths(): ?int
    {
        $months = (int) ($this->discount_duration_months ?? 0);

        return $months >= 2 && $months <= 12 ? $months : null;
    }

    /**
     * The duration fields of the Stripe coupon that gives this discount.
     *
     * @return array{duration: string, duration_in_months?: int}
     */
    public function stripeCouponDuration(): array
    {
        return match ($this->discountDuration()) {
            self::DISCOUNT_FIRST_MONTHS => ['duration' => 'repeating', 'duration_in_months' => (int) $this->discountMonths()],
            self::DISCOUNT_FOREVER => ['duration' => 'forever'],
            default => ['duration' => 'once'],
        };
    }

    /**
     * Get the discounted price in cents (monthly).
     */
    public function getDiscountedPriceCents(): int
    {
        if (! $this->hasActiveDiscount()) {
            return (int) $this->price_cents;
        }

        return (int) round($this->price_cents * (1 - $this->discount_percentage / 100));
    }

    /**
     * Get the effective monthly price in cents (respects active discounts).
     */
    public function getEffectivePriceCents(): int
    {
        return $this->hasActiveDiscount() ? $this->getDiscountedPriceCents() : (int) $this->price_cents;
    }

    /**
     * Get the effective yearly price in cents: twelve months less the yearly saving.
     * An offer is for monthly billing only, so a year never stacks one on top
     * (a deep offer on a whole year of minutes would cost more than it brings).
     */
    public function getEffectiveYearlyPriceCents(?int $yearlyDiscountPercent = null): int
    {
        $baseMonthlyCents = max(0, (int) $this->price_cents);
        $yearlyPercent = max(0, min(99, (int) ($yearlyDiscountPercent ?? SiteSetting::yearlyDiscountPercent())));

        return (int) round(($baseMonthlyCents * 12) * (1 - ($yearlyPercent / 100)));
    }
}
