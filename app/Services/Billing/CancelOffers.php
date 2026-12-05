<?php

namespace App\Services\Billing;

use App\Models\BillingSubscription;
use App\Models\CancelOffer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Support\LiveServer;
use App\Support\PlanPricingLines;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * The one offer a member sees when they press "Cancel subscription": a share off their next
 * renewal, to stay. "Cancel anyway" is beside it, and leads to the reason and the cancellation
 * as before.
 *
 * Who sees it: a member paying monthly by card, whose plan renews as usual. Not on yearly
 * billing (already half price), a free trial, a renewal still unpaid, a subscription already
 * set to end, one that already has a discount (a welcome offer still running, or one the team
 * gave), or one with a lower plan booked for the renewal. Once per member in
 * ONCE_EVERY_MONTHS, and never from a server that is not the live site (LiveServer: staging
 * runs the live Stripe keys).
 *
 * A plan's standing offer (StandingDiscount: "30% off every month", kept for as long as the
 * member stays subscribed) is not such a discount: it is what that member pays. They see the
 * offer like anyone else, worked out on the price they really pay, and keep their standing
 * offer when they take it.
 *
 * Taking it charges nothing today and cancels nothing. At Stripe it is a coupon made for this
 * one subscription, used once: a fixed amount (the share of the price the member pays now) off
 * the next invoice of the plan they are on. A fixed amount, on that plan only, so that a move
 * to another plan or to yearly billing right after it is never bought at a share off.
 */
class CancelOffers
{
    public const PERCENT = 30;

    public const ONCE_EVERY_MONTHS = 12;

    /**
     * The offer this member would see now, or null when they see none.
     *
     * @return array{percent:int, price_cents:int, off_cents:int, pay_cents:int, currency:string,
     *     renews_at:Carbon, stripe_subscription_id:string, product:string, plan_id:?int, plan_name:?string,
     *     standing_discount:?string}|null standing_discount: the plan's standing offer they hold (the
     *     Stripe discount's id), which stays on the subscription
     */
    public function termsFor(User $user): ?array
    {
        if (! LiveServer::allowsCustomerActions()) {
            return null;
        }

        $subscription = $this->subscriptionOf($user);
        if (! $subscription || ! $subscription->valid() || $subscription->onGracePeriod() || $subscription->onTrial()
            || strtolower((string) $subscription->stripe_status) !== 'active'
            || trim((string) $subscription->stripe_id) === '') {
            return null;
        }
        // A lower plan waits for the renewal: the member already pays less from then on.
        if (app(PlanChanges::class)->scheduledFor($user) !== null) {
            return null;
        }
        if ($this->usedLately($user)) {
            return null;
        }

        try {
            $stripe = $this->stripeSubscription((string) $subscription->stripe_id);
        } catch (\Throwable $e) {
            // Stripe cannot say: the dialog is the one it always was.
            Log::warning('Cancel offer: could not read the subscription at Stripe.', [
                'user_id' => $user->id, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        $items = (array) ($stripe->items->data ?? []);
        $item = $items[0] ?? null;
        $price = $item->price ?? null;
        $monthly = (string) ($price->recurring->interval ?? '') === 'month' && (int) ($price->recurring->interval_count ?? 1) === 1;
        $listed = (int) ($price->unit_amount ?? 0) * max(1, (int) ($item->quantity ?? 1));
        $renewsAt = (int) ($item->current_period_end ?? $stripe->current_period_end ?? 0);
        $product = is_string($price->product ?? null) ? (string) $price->product : (string) ($price->product->id ?? '');

        if ((string) ($stripe->status ?? '') !== 'active'
            || ! empty($stripe->cancel_at_period_end) || ! empty($stripe->cancel_at)
            || ! empty($stripe->schedule) || ! empty($stripe->pause_collection)
            || count($items) !== 1 || ! $monthly || $listed <= 0 || $product === ''
            || $renewsAt <= now()->getTimestamp()) {
            return null;
        }
        // Any discount but the plan's standing offer: the member already pays less for now.
        $standing = StandingDiscount::on($stripe);
        if ($standing === false) {
            return null;
        }
        // What the member pays each month: the price, less the standing offer they hold.
        $amount = $standing ? StandingDiscount::priceAfter($listed, $standing['percent']) : $listed;
        if ($amount <= 0) {
            return null;
        }

        $off = (int) round($amount * self::PERCENT / 100);
        if ($off <= 0 || $off >= $amount) {
            return null;
        }
        $plan = Subscription::query()->with('plan')->where('user_id', $user->id)->latest('id')->first()?->plan;

        return [
            'percent' => self::PERCENT,
            'price_cents' => $amount,
            'off_cents' => $off,
            'pay_cents' => $amount - $off,
            'currency' => strtolower((string) ($price->currency ?? $stripe->currency ?? 'usd')),
            'renews_at' => Carbon::createFromTimestamp($renewsAt),
            'stripe_subscription_id' => (string) $subscription->stripe_id,
            'product' => $product,
            'plan_id' => $plan?->id,
            'plan_name' => $plan?->name,
            'standing_discount' => $standing ? $standing['id'] : null,
        ];
    }

    /** What the comparison beside the offer may list: a plan's biggest benefits first. */
    private const KEEPS = [
        'voice_minutes', 'voice_cloning', 'voice_agents', 'voice_design', 'speech_to_text',
        'dialogue', 'commercial_use', 'developer_api', 'download_formats', 'audio_kept',
    ];

    /**
     * What the member keeps by staying, next to what the free plan gives once theirs has
     * ended: only what their plan really has and the free plan has not, each worded as the
     * pricing page words it (PlanPricingLines), so every line is true for this member.
     *
     * @return list<array{label:string, stay:string, leave:?string}> leave null: not on the free plan
     */
    public function keeps(?Plan $plan, ?Plan $free, string $locale, int $limit = 5): array
    {
        if (! $plan) {
            return [];
        }
        // A free plan that is the demo only gives no minutes of its own.
        $freeGives = fn (string $key): ?string => ! $free || ($key === 'voice_minutes' && PlanPricingLines::isDemoOnlyFreePlan($free))
            ? null
            : PlanPricingLines::value($free, $key, $locale);

        $rows = [];
        foreach (self::KEEPS as $key) {
            $stay = PlanPricingLines::value($plan, $key, $locale);
            $leave = $freeGives($key);
            if ($stay === null || $stay === $leave) {
                continue;
            }
            $rows[] = [
                'label' => $key === 'voice_minutes'
                    ? __('ui.manage_subscription.cancel_offer_row_minutes', [], $locale)
                    : __('ui.pricing.lines.label_'.$key, [], $locale),
                // The pricing page marks some lines with a tick alone; here the tick is the row's own.
                'stay' => $stay === '✓' ? __('ui.manage_subscription.cancel_offer_included', [], $locale) : $stay,
                'leave' => $leave,
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    /** The member opened the dialog and saw the offer: noted once for this subscription. */
    public function shown(User $user): ?CancelOffer
    {
        $terms = $this->termsFor($user);

        return $terms ? $this->record($user, $terms) : null;
    }

    /**
     * "Keep my plan with 30% off": the next renewal is lowered at Stripe. Nothing is charged
     * and nothing is cancelled. A second press, or a second tab, lowers nothing more.
     *
     * @throws DomainException when the offer is not this member's to take (any more)
     */
    public function accept(User $user): CancelOffer
    {
        try {
            return Cache::lock('cancel-offer:'.$user->id, 30)->block(8, function () use ($user): CancelOffer {
                $terms = $this->termsFor($user);
                if (! $terms) {
                    throw new DomainException('The cancel offer is not available to this member.');
                }

                $couponId = $this->lowerNextRenewal($user, $terms);
                $offer = $this->record($user, $terms);
                $offer->update([
                    'accepted_at' => now(),
                    'applies_at' => $terms['renews_at'],
                    'stripe_coupon_id' => $couponId,
                ]);

                return $offer;
            });
        } catch (LockTimeoutException) {
            throw new DomainException('The cancel offer is being taken already.');
        }
    }

    /** The member cancelled all the same: the offer they saw is marked with that cancellation. */
    public function declined(User $user, string $stripeSubscriptionId, ?SubscriptionCancellation $cancellation = null): void
    {
        CancelOffer::query()->open()->renewalOffers()
            ->where('user_id', $user->id)
            ->where('stripe_subscription_id', $stripeSubscriptionId)
            ->update([
                'declined_at' => now(),
                'subscription_cancellation_id' => $cancellation?->id,
                'updated_at' => now(),
            ]);
    }

    /** Took an offer, of either kind, within the last ONCE_EVERY_MONTHS. */
    public function usedLately(User $user): bool
    {
        return CancelOffer::query()
            ->where('user_id', $user->id)
            ->where('accepted_at', '>=', now()->subMonths(self::ONCE_EVERY_MONTHS))
            ->exists();
    }

    /**
     * The fixed amount comes off the subscription's next invoice at Stripe. The coupon's id.
     * A standing offer the member holds stays on the subscription, ahead of it: Stripe takes
     * the share off first, then this amount off what is left (what the member really pays).
     *
     * @param  array<string, mixed>  $terms
     */
    protected function lowerNextRenewal(User $user, array $terms): string
    {
        $stripe = Cashier::stripe();
        $coupon = $stripe->coupons->create([
            'amount_off' => $terms['off_cents'],
            'currency' => $terms['currency'],
            'duration' => 'once',
            'max_redemptions' => 1,
            'applies_to' => ['products' => [$terms['product']]],
            'name' => $terms['percent'].'% off the next renewal',
            'metadata' => ['listen' => 'cancel offer', 'listen_user_id' => (string) $user->id],
        ]);
        $couponId = (string) $coupon->id;

        try {
            $kept = ! empty($terms['standing_discount']) ? [['discount' => (string) $terms['standing_discount']]] : [];
            $stripe->subscriptions->update($terms['stripe_subscription_id'], [
                'discounts' => [...$kept, ['coupon' => $couponId]],
                'proration_behavior' => 'none',
            ]);
        } catch (\Throwable $e) {
            // Not on the subscription: a coupon nobody can use is not left behind.
            rescue(fn () => $stripe->coupons->delete($couponId, []), null, false);

            throw $e;
        }

        return $couponId;
    }

    protected function stripeSubscription(string $id): object
    {
        // With its discounts themselves, to tell a plan's standing offer from any other.
        return Cashier::stripe()->subscriptions->retrieve($id, ['expand' => ['discounts']]);
    }

    private function subscriptionOf(User $user): ?BillingSubscription
    {
        return BillingSubscription::query()
            ->where('user_id', $user->id)
            ->where('type', 'default')
            ->latest('id')
            ->first();
    }

    /**
     * One row for the offer on this subscription while it is open: seen again, it is the same one.
     *
     * @param  array<string, mixed>  $terms
     */
    private function record(User $user, array $terms): CancelOffer
    {
        $offer = CancelOffer::query()->open()->renewalOffers()
            ->where('user_id', $user->id)
            ->where('stripe_subscription_id', $terms['stripe_subscription_id'])
            ->latest('id')
            ->first();

        $facts = [
            'plan_id' => $terms['plan_id'],
            'plan_name' => $terms['plan_name'],
            'percent' => $terms['percent'],
            'price_cents' => $terms['price_cents'],
            'off_cents' => $terms['off_cents'],
            'currency' => $terms['currency'],
            'locale' => app()->getLocale(),
        ];
        if ($offer) {
            $offer->update($facts);

            return $offer;
        }

        return CancelOffer::create($facts + [
            'user_id' => $user->id,
            'stripe_subscription_id' => $terms['stripe_subscription_id'],
            'shown_at' => now(),
        ]);
    }
}
