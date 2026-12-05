<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\Billing\StripePricePlans;
use App\Support\LiveServer;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Price;
use Stripe\Product;
use Stripe\StripeClient;

/**
 * Stripe Product Sync Service.
 *
 * Automatically creates and updates Stripe products and prices
 * when plans are created or modified in the admin panel.
 *
 * This eliminates the need for manual Price ID management.
 */
class StripeProductSyncService
{
    /**
     * What a subscription charge shows on the customer's card statement: the
     * brand they bought from, with the company Stripe has verified.
     */
    public const STATEMENT_DESCRIPTOR = 'LISTEN BY SOLICODE';

    /** What a sync says on a server that is not the live site (staging runs the live keys). */
    public const SKIPPED_MESSAGE = 'Skipped: not the live site. Stripe was left as it is; the live site keeps its own products and prices.';

    private ?StripeClient $stripe = null;

    /**
     * Check if Stripe is properly configured.
     */
    public function isConfigured(): bool
    {
        $secret = trim((string) config('services.stripe.secret', ''));
        return $secret !== '' && !str_starts_with($secret, 'sk_test_xxx');
    }

    /**
     * Get Stripe client instance.
     */
    private function getClient(): StripeClient
    {
        if ($this->stripe === null) {
            $this->stripe = new StripeClient(config('services.stripe.secret'));
        }
        return $this->stripe;
    }

    /**
     * Sync a plan with Stripe (create product + prices + coupon).
     * Off the live site nothing is changed in Stripe: the result is not a
     * success and says "skipped" (skipped => true).
     *
     * @param Plan $plan
     * @return array{success: bool, message: string, skipped?: bool, product_id?: string, price_monthly?: string, price_yearly?: string}
     */
    public function syncPlan(Plan $plan): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Stripe is not configured. Set STRIPE_SECRET in .env.',
            ];
        }

        // Skip free plans
        if ($plan->price_cents <= 0) {
            return [
                'success' => true,
                'message' => 'Free plans do not need Stripe products.',
            ];
        }

        // A pack is charged once per purchase, so it has no monthly price in Stripe.
        if ($plan->isPack()) {
            return [
                'success' => true,
                'message' => 'Packs are charged once and do not need Stripe prices.',
            ];
        }

        // Staging runs the live Stripe keys on a copy of live plans: archiving a
        // price there would break the live checkout for that plan.
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('Stripe product, price and coupon sync', ['plan_slug' => $plan->slug]);

            return [
                'success' => false,
                'skipped' => true,
                'message' => self::SKIPPED_MESSAGE,
            ];
        }

        try {
            $stripe = $this->getClient();

            // Create or update product
            $productId = $this->syncProduct($stripe, $plan);
            $plan->stripe_product_id = $productId;

            // Members who bought at the price a plan leaves keep that price, so it
            // must keep meaning this plan (remembered before it is replaced).
            $pricePlans = app(StripePricePlans::class);
            $pricePlans->rememberPlanPrice($plan, $plan->stripe_price_monthly, 'monthly');
            $pricePlans->rememberPlanPrice($plan, $plan->stripe_price_yearly, 'yearly');

            // Create monthly price (if not exists or price changed)
            $monthlyPriceId = $this->syncPrice($stripe, $plan, 'month', $productId);
            $plan->stripe_price_monthly = $monthlyPriceId;
            $pricePlans->rememberPlanPrice($plan, $monthlyPriceId, 'monthly');

            // Create yearly price (20% discount)
            $yearlyPriceId = $this->syncPrice($stripe, $plan, 'year', $productId);
            $plan->stripe_price_yearly = $yearlyPriceId;
            $pricePlans->rememberPlanPrice($plan, $yearlyPriceId, 'yearly');

            // Sync discount coupon
            $couponId = $this->syncCoupon($stripe, $plan);
            $plan->stripe_coupon_id = $couponId;

            $plan->saveQuietly(); // Avoid triggering observer loops

            // An offer the pages show with no coupon behind it would charge the full price.
            if ($couponId === null && $plan->hasActiveDiscount()) {
                Log::error('Plan synced with Stripe, but its offer has no coupon', ['plan_slug' => $plan->slug]);

                return [
                    'success' => false,
                    'message' => 'Stripe made the prices, but not the coupon of the plan\'s offer: the checkout would charge the full price. Save the plan again.',
                    'product_id' => $productId,
                    'price_monthly' => $monthlyPriceId,
                    'price_yearly' => $yearlyPriceId,
                ];
            }

            Log::info('Plan synced with Stripe', [
                'plan_slug' => $plan->slug,
                'product_id' => $productId,
                'price_monthly' => $monthlyPriceId,
                'price_yearly' => $yearlyPriceId,
                'coupon_id' => $couponId,
            ]);

            return [
                'success' => true,
                'message' => 'Plan synced with Stripe successfully.',
                'product_id' => $productId,
                'price_monthly' => $monthlyPriceId,
                'price_yearly' => $yearlyPriceId,
            ];
        } catch (ApiErrorException $e) {
            Log::error('Stripe sync failed', [
                'plan_slug' => $plan->slug,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Stripe API error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Sync product in Stripe.
     */
    private function syncProduct(StripeClient $stripe, Plan $plan): string
    {
        $metadata = [
            'listen_plan_slug' => $plan->slug,
            'listen_plan_id' => (string) $plan->id,
        ];

        // If product exists, update it
        if (!empty($plan->stripe_product_id)) {
            try {
                $stripe->products->update($plan->stripe_product_id, [
                    'name' => $this->productName($plan),
                    'statement_descriptor' => self::STATEMENT_DESCRIPTOR,
                    'description' => $this->buildProductDescription($plan),
                    'metadata' => $metadata,
                    'active' => $plan->is_active,
                ]);
                return $plan->stripe_product_id;
            } catch (ApiErrorException $e) {
                // Product might not exist, create new
                Log::warning('Existing Stripe product not found, creating new', [
                    'plan_slug' => $plan->slug,
                    'old_product_id' => $plan->stripe_product_id,
                ]);
            }
        }

        // Search for existing product by slug
        $existingProducts = $stripe->products->search([
            'query' => "metadata['listen_plan_slug']:'{$plan->slug}'",
            'limit' => 1,
        ]);

        if (count($existingProducts->data) > 0) {
            $productId = $existingProducts->data[0]->id;
            $stripe->products->update($productId, [
                'name' => $this->productName($plan),
                'statement_descriptor' => self::STATEMENT_DESCRIPTOR,
                'description' => $this->buildProductDescription($plan),
                'metadata' => $metadata,
                'active' => $plan->is_active,
            ]);
            return $productId;
        }

        // Create new product
        $product = $stripe->products->create([
            'name' => $this->productName($plan),
            'statement_descriptor' => self::STATEMENT_DESCRIPTOR,
            'description' => $this->buildProductDescription($plan),
            'metadata' => $metadata,
        ]);

        return $product->id;
    }

    /**
     * The plan as customers read it in Stripe's emails, receipts and invoices:
     * "Listen Starter".
     */
    public function productName(Plan $plan): string
    {
        $name = trim((string) $plan->name);

        return str_starts_with(strtolower($name), 'listen') ? $name : 'Listen ' . $name;
    }

    /**
     * Sync price in Stripe.
     */
    private function syncPrice(StripeClient $stripe, Plan $plan, string $interval, string $productId): string
    {
        $isYearly = $interval === 'year';
        $existingPriceId = $isYearly ? $plan->stripe_price_yearly : $plan->stripe_price_monthly;

        // Calculate price
        $monthlyPriceCents = $plan->price_cents;
        if ($isYearly) {
            $priceCents = (int) round($monthlyPriceCents * 12 * SiteSetting::yearlyDiscountMultiplier());
        } else {
            $priceCents = $monthlyPriceCents;
        }

        $lookupKey = "listen_{$plan->slug}_{$interval}ly";
        $metadata = [
            'listen_plan_slug' => $plan->slug,
            'listen_plan_id' => (string) $plan->id,
            'listen_interval' => $interval,
        ];

        // Check if existing price matches
        if (!empty($existingPriceId)) {
            try {
                $existingPrice = $stripe->prices->retrieve($existingPriceId);
                if ($existingPrice->unit_amount === $priceCents && $existingPrice->active) {
                    return $existingPriceId; // Price hasn't changed
                }
                // Price changed - archive old one and create new
                $stripe->prices->update($existingPriceId, ['active' => false]);
            } catch (ApiErrorException $e) {
                // Price doesn't exist, will create new
            }
        }

        // Search for existing active price
        $existingPrices = $stripe->prices->search([
            'query' => "product:'{$productId}' AND metadata['listen_plan_slug']:'{$plan->slug}' AND metadata['listen_interval']:'{$interval}' AND active:'true'",
            'limit' => 1,
        ]);

        if (count($existingPrices->data) > 0) {
            $existing = $existingPrices->data[0];
            if ($existing->unit_amount === $priceCents) {
                return $existing->id;
            }
            // Archive the old price
            $stripe->prices->update($existing->id, ['active' => false]);
        }

        // Create new price (transfer_lookup_key moves key from any existing price)
        $price = $stripe->prices->create([
            'product' => $productId,
            'unit_amount' => $priceCents,
            'currency' => 'usd',
            'recurring' => [
                'interval' => $interval === 'year' ? 'year' : 'month',
            ],
            'lookup_key' => $lookupKey,
            'transfer_lookup_key' => true, // Transfer from existing price if any
            'metadata' => $metadata,
        ]);

        return $price->id;
    }

    /**
     * Sync discount coupon for a plan.
     * Creates or updates a Stripe coupon when a plan has an active discount.
     * Deletes the coupon when the discount is removed or expired, except a standing offer's
     * (kept for as long as the buyer stays subscribed): that one stays in Stripe, as a move to
     * a lower plan booked while the offer ran names it for the renewal still to come, and
     * without it that renewal would be charged the main price. It is only no longer given.
     */
    private function syncCoupon(StripeClient $stripe, Plan $plan): ?string
    {
        $hasDiscount = $plan->hasActiveDiscount();
        $existingCouponId = $plan->stripe_coupon_id;

        // If no active discount, clean up existing coupon
        if (! $hasDiscount) {
            if (! empty($existingCouponId) && ! $this->isStandingCoupon($existingCouponId)) {
                try {
                    $stripe->coupons->delete($existingCouponId);
                } catch (ApiErrorException $e) {
                    // Coupon might already be deleted
                    Log::warning('Could not delete Stripe coupon', [
                        'coupon_id' => $existingCouponId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            return null;
        }

        $duration = $plan->stripeCouponDuration();
        $couponData = $duration + [
            'percent_off' => (float) $plan->discount_percentage,
            'name' => $plan->name . ' - ' . $plan->discount_percentage . '% Off',
            'metadata' => [
                'listen_plan_slug' => $plan->slug,
                'listen_plan_id' => (string) $plan->id,
            ],
        ];
        // A first-payment coupon keeps the original id; other durations get their own.
        $couponData['id'] = 'listen_' . $plan->slug . '_discount_' . $plan->discount_percentage . match ($duration['duration']) {
            'repeating' => '_m' . $duration['duration_in_months'],
            'forever' => '_forever',
            default => '',
        };

        // No "redeem by" date on the coupon: the site itself stops giving an offer when it
        // ends (Plan::hasActiveDiscount(), then plans:expire-discounts). A date here would
        // have to follow every change of the offer's end date, and an offer extended on the
        // site would stop working at the checkout on its old date.
        $asWanted = fn (object $coupon): bool => (float) $coupon->percent_off === (float) $plan->discount_percentage
            && (string) $coupon->duration === $duration['duration']
            && (int) ($coupon->duration_in_months ?? 0) === (int) ($duration['duration_in_months'] ?? 0)
            && $coupon->valid
            // One made with an end date would stop working on that date.
            && empty($coupon->redeem_by);

        // The plan's coupon, or the one an earlier offer of the same terms left in Stripe
        // (a standing offer that ran out and is on again): used as it is when it matches.
        foreach (array_unique(array_filter([(string) $existingCouponId, $couponData['id']])) as $candidate) {
            try {
                $existing = $stripe->coupons->retrieve($candidate);
            } catch (ApiErrorException $e) {
                continue; // Not in Stripe: made below.
            }
            if ($asWanted($existing)) {
                return $candidate;
            }
            // Another offer now. A standing offer's coupon stays for the moves booked with it,
            // unless the new coupon needs its id.
            if (! $this->isStandingCoupon($candidate) || $candidate === $couponData['id']) {
                try {
                    $stripe->coupons->delete($candidate);
                } catch (ApiErrorException $e) {
                    // Already gone.
                }
            }
        }

        try {
            $coupon = $stripe->coupons->create($couponData);
            return $coupon->id;
        } catch (ApiErrorException $e) {
            Log::error('Failed to create Stripe coupon', [
                'plan_slug' => $plan->slug,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /** A coupon of a standing offer (the id this service gives one): "…_forever". */
    private function isStandingCoupon(string $couponId): bool
    {
        return str_ends_with($couponId, '_forever');
    }

    /**
     * Get the active coupon ID for a plan (for use during checkout).
     */
    public function getActiveCouponId(Plan $plan): ?string
    {
        if (! $plan->hasActiveDiscount() || empty($plan->stripe_coupon_id)) {
            return null;
        }

        return $plan->stripe_coupon_id;
    }

    /**
     * Build product description from plan features.
     */
    private function buildProductDescription(Plan $plan): string
    {
        $features = [];

        if ($plan->monthly_chars > 0) {
            $features[] = number_format($plan->monthly_chars) . ' characters/month';
        }

        if ($plan->voice_tier === 'hd') {
            $features[] = 'HD Voice Quality';
        }

        if ($plan->commercial_use_allowed) {
            $features[] = 'Commercial Use Allowed';
        }

        return implode(' • ', $features) ?: 'Listen.studio subscription plan';
    }

    /**
     * Sync all active paid plans with Stripe. Plans left out because this is
     * not the live site count as skipped, not failed.
     *
     * @return array{synced: int, failed: int, skipped: int, errors: array}
     */
    public function syncAllPlans(): array
    {
        $plans = Plan::query()->subscriptionPlans()->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->get();

        $synced = 0;
        $failed = 0;
        $skipped = 0;
        $errors = [];

        foreach ($plans as $plan) {
            $result = $this->syncPlan($plan);
            if ($result['success']) {
                $synced++;
            } elseif (! empty($result['skipped'])) {
                $skipped++;
            } else {
                $failed++;
                $errors[$plan->slug] = $result['message'];
            }
        }

        return [
            'synced' => $synced,
            'failed' => $failed,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Get the price ID for a plan and billing cycle.
     *
     * @param Plan $plan
     * @param string $cycle 'monthly' or 'yearly'
     * @return string|null
     */
    public function getPriceId(Plan $plan, string $cycle): ?string
    {
        if ($cycle === 'yearly') {
            return $plan->stripe_price_yearly;
        }
        return $plan->stripe_price_monthly;
    }
}
