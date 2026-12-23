<?php

namespace App\Services\Billing;

use Laravel\Cashier\Cashier;

/**
 * The standing offer a member holds on their card subscription: a plan's own "x% off for as
 * long as you stay subscribed" (Plan::hasStandingOffer(), its Stripe coupon made by
 * StripeProductSyncService). Read from the subscription itself, never from the plan: a member
 * keeps the offer after the plan's offer has ended.
 *
 * It is that member's price, not a discount they were given on top of it: the cancel offer and
 * the unpaid renewal's offer are still theirs to take, worked out on what they really pay, and
 * taking one never removes it.
 */
final class StandingDiscount
{
    /**
     * What the subscription's discounts are: null when it has none, the standing offer when
     * that is its only one, false for anything else (another discount, or more than one).
     *
     * @param  object  $subscription  the Stripe subscription, best read with its discounts expanded
     * @return array{id:string, coupon:string, percent:float}|false|null
     */
    public static function on(object $subscription): array|false|null
    {
        $discounts = array_values((array) ($subscription->discounts ?? []));
        if ($discounts === [] && ! empty($subscription->discount)) {
            $discounts = [$subscription->discount];
        }
        if ($discounts === []) {
            return null;
        }
        if (count($discounts) !== 1) {
            return false;
        }

        $discount = $discounts[0];
        if (! is_object($discount)) {
            // Only its id was sent: read the discount itself.
            $id = trim((string) $discount);
            $discount = $id === '' ? null : rescue(
                fn () => self::find((array) (Cashier::stripe()->subscriptions->retrieve((string) $subscription->id, ['expand' => ['discounts']])->discounts ?? []), $id),
                null,
                false
            );
        }
        if (! is_object($discount) || trim((string) ($discount->id ?? '')) === '') {
            return false;
        }

        $coupon = $discount->source->coupon ?? $discount->coupon ?? null;
        if (! is_object($coupon)) {
            $couponId = trim((string) $coupon);
            $coupon = $couponId === '' ? null : rescue(fn () => Cashier::stripe()->coupons->retrieve($couponId, []), null, false);
        }
        if (! is_object($coupon) || ! self::isStanding($coupon) || ! empty($discount->end)) {
            return false;
        }

        return ['id' => (string) $discount->id, 'coupon' => (string) $coupon->id, 'percent' => (float) $coupon->percent_off];
    }

    /** A plan's own coupon, a share off, kept for as long as the member stays subscribed. */
    public static function isStanding(object $coupon): bool
    {
        $percent = (float) ($coupon->percent_off ?? 0);
        $plan = trim((string) ($coupon->metadata->listen_plan_slug ?? $coupon->metadata['listen_plan_slug'] ?? ''));

        return (string) ($coupon->duration ?? '') === 'forever'
            && $percent > 0 && $percent < 100
            && empty($coupon->amount_off)
            && $plan !== '';
    }

    /** What Stripe charges for an amount once the share is off (it rounds the share, as here). */
    public static function priceAfter(int $cents, float $percent): int
    {
        return max(0, $cents - (int) round($cents * $percent / 100));
    }

    /** @param  list<mixed>  $discounts */
    private static function find(array $discounts, string $id): ?object
    {
        foreach ($discounts as $discount) {
            if (is_object($discount) && (string) ($discount->id ?? '') === $id) {
                return $discount;
            }
        }

        return null;
    }
}
