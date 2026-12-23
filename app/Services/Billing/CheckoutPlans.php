<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\LocalizedPricingService;
use App\Support\DiscountTerms;
use App\Support\VoiceTier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * The plans the checkout sells, as the checkout shows them: each plan's Stripe price,
 * its price in the visitor's currency, the current offer and its terms, and the other
 * ways to pay where they are on (InstaPay, Vodafone Cash).
 *
 * It was part of BillingController, moved here unchanged so that every page that sells
 * a plan works out the price, the offer and the coupon the same way as the checkout,
 * and a visitor is never shown one price and charged another.
 */
class CheckoutPlans
{
    /** @var array<string, ?array> This request's Stripe prices (fetchStripePrice). */
    private array $priceMeta = [];

    public function __construct(private readonly LocalizedPricingService $localizedPricingService) {}

    /** Whether the Stripe keys are set: without them nothing can be paid by card. */
    public static function stripeReady(): bool
    {
        return trim((string) config('services.stripe.key', '')) !== ''
            && trim((string) config('services.stripe.secret', '')) !== '';
    }

    /**
     * Resolve Stripe Price ID from Plan model first, then admin dashboard (SiteSetting), then .env config.
     */
    public function priceId(string $planSlug, string $cycle): string
    {
        // 1. Check Plan model (auto-synced from Stripe) - PRIMARY SOURCE
        $plan = Plan::where('slug', $planSlug)->first();
        if ($plan) {
            $priceId = $plan->getStripePriceId($cycle);
            if ($priceId && trim($priceId) !== '') {
                return trim($priceId);
            }
        }

        // 2. Check admin-editable setting (SiteSetting) - LEGACY FALLBACK
        $adminPrice = trim((string) SiteSetting::get("stripe_price_{$planSlug}_{$cycle}", ''));
        if ($adminPrice !== '') {
            return $adminPrice;
        }

        // 3. Fall back to .env / config - LEGACY FALLBACK
        return trim((string) config("services.stripe.prices.{$planSlug}.{$cycle}", ''));
    }

    /**
     * The plan's offer coupon, for monthly billing only: a yearly plan keeps its
     * usual yearly saving and gets no offer on top.
     */
    public function couponId(Plan $plan, string $billingCycle): ?string
    {
        if (! $plan->hasActiveDiscount() || strtolower(trim($billingCycle)) === 'yearly') {
            return null;
        }

        $couponId = trim((string) $plan->stripe_coupon_id);

        return $couponId !== '' ? $couponId : null;
    }

    /**
     * @param  list<string>  $withoutOffer  plans shown at their full price (PlanChanges::plansWithoutOffer)
     * @return array<int, array<string, mixed>>
     */
    public function plans(bool $stripeReady, array $countryContext, array $withoutOffer = []): array
    {
        $locale = app()->getLocale();

        return Plan::query()->subscriptionPlans()
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->orderBy('price_cents')
            ->get()
            ->filter(function (Plan $plan) {
                // Only show plans that have at least one Stripe price configured
                $slug = (string) $plan->slug;
                $monthlyPriceId = $this->priceId($slug, 'monthly');
                $yearlyPriceId = $this->priceId($slug, 'yearly');
                return $monthlyPriceId !== '' || $yearlyPriceId !== '';
            })
            ->map(function (Plan $plan) use ($stripeReady, $countryContext, $locale, $withoutOffer) {
                if (in_array((string) $plan->slug, $withoutOffer, true)) {
                    $plan = $plan->withoutOffer();
                }
                $slug = (string) $plan->slug;
                $yearlyDiscountPercent = SiteSetting::yearlyDiscountPercent();

                $monthlyPriceId = $this->priceId($slug, 'monthly');
                $yearlyPriceId = $this->priceId($slug, 'yearly');

                $effectiveMonthlyFallback = max(0, (int) $plan->getEffectivePriceCents());
                $yearlyFallback = max(0, (int) $plan->getEffectiveYearlyPriceCents($yearlyDiscountPercent));

                $monthly = $this->resolvePriceMeta($monthlyPriceId, $stripeReady, $effectiveMonthlyFallback, 'monthly', $countryContext, $locale);
                $yearly = $this->resolvePriceMeta($yearlyPriceId, $stripeReady, $yearlyFallback, 'yearly', $countryContext, $locale);
                $monthly['method'] = 'stripe';
                $yearly['method'] = 'stripe';

                $paymentMethods = [
                    'stripe' => [
                        'key' => 'stripe',
                        'available' => true,
                        'label' => $this->localizedPricingService->paymentMethodMeta('stripe')['label'],
                        'description' => $this->localizedPricingService->paymentMethodMeta('stripe')['description'],
                        'monthly' => $monthly,
                        'yearly' => $yearly,
                    ],
                ];

                foreach ($this->localizedPricingService->enabledManualMethods((string) ($countryContext['country_code'] ?? '')) as $method) {
                    // Keep checkout amount identical across payment methods for the same plan/cycle.
                    $manualMonthlyAmount = max(0, (int) ($monthly['amount_cents'] ?? 0));
                    $manualYearlyAmount = max(0, (int) ($yearly['amount_cents'] ?? 0));
                    $manualCurrency = strtoupper((string) ($monthly['currency'] ?? 'USD'));

                    $manualMonthly = $this->localizedPricingService->buildQuote(
                        $manualMonthlyAmount,
                        $manualCurrency,
                        'monthly',
                        $method,
                        $locale,
                    );
                    $manualYearly = $this->localizedPricingService->buildQuote(
                        $manualYearlyAmount,
                        $manualCurrency,
                        'yearly',
                        $method,
                        $locale,
                    );
                    $methodMeta = $this->localizedPricingService->paymentMethodMeta($method);

                    $paymentMethods[$method] = [
                        'key' => $method,
                        'available' => $manualMonthlyAmount > 0 && $manualYearlyAmount > 0,
                        'label' => $methodMeta['label'],
                        'description' => $methodMeta['description'],
                        'destination' => $this->localizedPricingService->manualPaymentDestination($method, $locale),
                        'monthly' => $manualMonthly,
                        'yearly' => $manualYearly,
                    ];
                }

                $preferredMethod = $this->localizedPricingService->preferredManualMethodForPlan($plan, $countryContext) ?? 'stripe';
                if (($paymentMethods[$preferredMethod]['available'] ?? false) !== true) {
                    $preferredMethod = 'stripe';
                }

                $checkoutPlan = [
                    'slug' => $slug,
                    'name' => (string) $plan->name,
                    // The name the pricing page shows (the admin's name for this language first).
                    'localized_name' => $plan->getLocalizedName($locale) ?: (string) $plan->name,
                    'voice_tier' => VoiceTier::label((string) $plan->voice_tier),
                    'monthly' => $monthly,
                    'yearly' => $yearly,
                    'payment_methods' => $paymentMethods,
                    'preferred_payment_method' => $preferredMethod,
                ];

                // Include discount info so the billing page can display it
                if ($plan->hasActiveDiscount()) {
                    $checkoutPlan['has_discount'] = true;
                    $checkoutPlan['discount_percentage'] = (int) $plan->discount_percentage;
                    $checkoutPlan['discount_ends_at'] = $plan->discount_ends_at?->toIso8601String();
                    $checkoutPlan['discount_terms'] = $this->checkoutDiscountTerms($plan, $countryContext, $locale);
                }

                return $checkoutPlan;
            })
            ->values()
            ->all();
    }

    /**
     * One plan as plans() gives it, or null when the checkout does not sell it
     * (inactive, free, or with no Stripe price).
     *
     * @return array<string, mixed>|null
     */
    public function plan(string $slug, array $countryContext): ?array
    {
        foreach ($this->plans(self::stripeReady(), $countryContext) as $plan) {
            if ($plan['slug'] === $slug) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Display amount always comes from the local DB (admin-editable).
     * Stripe API is only used for interval/currency metadata.
     *
     * @return array<string, mixed>
     */
    private function resolvePriceMeta(
        string $priceId,
        bool $stripeReady,
        int $fallbackAmountCents,
        string $cycle,
        array $countryContext,
        string $locale,
    ): array
    {
        $chargeCurrency = 'USD';
        $interval = $cycle === 'yearly' ? 'year' : 'month';
        $intervalCount = 1;
        // Always use the DB USD amount as the canonical base.
        $baseUsdAmountCents = $fallbackAmountCents;

        if ($stripeReady && $priceId !== '') {
            $stripePrice = $this->fetchStripePrice($priceId);
            if ($stripePrice) {
                // Only take interval/currency metadata from Stripe, NOT the display amount.
                $chargeCurrency = (string) $stripePrice['currency'];
                $interval = (string) $stripePrice['interval'];
                $intervalCount = (int) $stripePrice['interval_count'];
            }
        }

        $displayQuote = $this->localizedPricingService->convertedQuoteFromUsd(
            $baseUsdAmountCents,
            $cycle,
            $countryContext,
            'stripe',
            $locale,
        );

        return [
            'price_id' => $priceId,
            'amount_cents' => (int) $displayQuote['amount_minor'],
            'amount_formatted' => (string) $displayQuote['amount_formatted'],
            'currency' => (string) $displayQuote['currency'],
            'interval' => $interval,
            'interval_count' => $intervalCount,
            'base_usd_cents' => $baseUsdAmountCents,
            'base_usd_formatted' => (string) $displayQuote['base_usd_formatted'],
            'is_converted' => (bool) $displayQuote['is_converted'],
            'charge_currency' => strtoupper($chargeCurrency),
        ];
    }

    /**
     * At checkout, for monthly billing: what the discount covers and the price after it,
     * e.g. "30% off your first month, then EGP 450/month." (no date: the line says
     * how long the discount lasts). An offer is for monthly billing only, so yearly
     * gets no note.
     *
     * InstaPay / Vodafone Cash pay once and never renew by themselves, so their
     * note ("manual_monthly") says the discount is on this payment.
     *
     * @return array<string, string>
     */
    private function checkoutDiscountTerms(Plan $plan, array $countryContext, string $locale): array
    {
        $promoPercent = max(0, min(99, (int) $plan->discount_percentage));
        // The price Stripe charges once the discount is used up.
        $fullCents = (int) $plan->price_cents;

        $price = (string) $this->localizedPricingService->convertedQuoteFromUsd($fullCents, 'monthly', $countryContext, 'stripe', $locale)['amount_formatted'];
        $egp = $this->localizedPricingService->convertUsdMinorToCurrency($fullCents, 'EGP');

        return [
            'monthly' => __('ui.billing.discount_quote_hint', ['terms' => DiscountTerms::line($plan, 'monthly', $promoPercent, $price)]),
            'manual_monthly' => __('ui.billing.discount_quote_hint_manual_month', [
                'percent' => $promoPercent,
                'price' => "\u{2066}".$this->localizedPricingService->formatAmount($egp, 'EGP', $locale)."\u{2069}",
            ]),
        ];
    }

    /**
     * @return array{amount_cents:int,currency:string,interval:string,interval_count:int}|null
     */
    private function fetchStripePrice(string $priceId): ?array
    {
        $cache = &$this->priceMeta;

        $priceId = trim($priceId);
        if ($priceId === '') {
            return null;
        }

        if (array_key_exists($priceId, $cache)) {
            return $cache[$priceId];
        }

        // A Stripe price never changes its amount, currency or interval (a new price is
        // made instead), so it is kept for hours: the billing page asked Stripe for every
        // plan's monthly and yearly price, one after the other, on each visit.
        $stored = Cache::get('stripe_price_meta:'.$priceId);
        if (is_array($stored)) {
            return $cache[$priceId] = $stored;
        }

        try {
            $price = Cashier::stripe()->prices->retrieve($priceId, []);
        } catch (\Throwable $exception) {
            Log::warning('Unable to load Stripe price for billing display.', [
                'stripe_price_id' => $priceId,
                'error' => $exception->getMessage(),
            ]);

            $cache[$priceId] = null;

            return null;
        }

        $currency = strtoupper((string) ($price->currency ?? 'USD'));

        $cache[$priceId] = [
            'amount_cents' => (int) ($price->unit_amount ?? 0),
            'currency' => $currency !== '' ? $currency : 'USD',
            'interval' => (string) ($price->recurring->interval ?? 'month'),
            'interval_count' => (int) ($price->recurring->interval_count ?? 1),
        ];
        Cache::put('stripe_price_meta:'.$priceId, $cache[$priceId], now()->addHours(12));

        return $cache[$priceId];
    }
}
