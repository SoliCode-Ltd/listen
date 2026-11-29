<?php

namespace App\Support;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\StripePricePlans;

/**
 * Who the email inviting members to pay yearly goes to (App\Services\Newsletter\YearlyInviteEmail),
 * the newsletter's "Members paying monthly by card" audience: every member with a card
 * subscription in Stripe, active and on a monthly price, for their own plan billed yearly.
 *
 * Only card subscriptions in Stripe: never a plan paid by manual payment or assigned by the
 * team. Also left out: a member who already pays yearly, a free trial (nothing paid yet), a
 * card renewal still unpaid, a pack, a plan no longer on sale or without a yearly price.
 * A card member who has asked to cancel, or booked a lower plan for the renewal, is included:
 * paying yearly calls the cancellation or the booking off (BillingController, tested).
 */
final class YearlyInvite
{
    public const WAY_CARD = 'card';

    /**
     * Everyone the email is for, as it stands now: the audience, worked out when it is sent.
     *
     * @return list<int>
     */
    public static function memberIds(): array
    {
        $card = BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')->pluck('user_id');

        return User::query()->whereIn('id', $card->unique()->values())->orderBy('id')->get()
            ->filter(fn (User $user): bool => self::offer($user) !== null)
            ->map(fn (User $user): int => (int) $user->id)
            ->values()
            ->all();
    }

    /**
     * The member's own monthly card plan, or null when the email is not for them.
     *
     * @return array{plan: Plan, way: string, percent: int, url: string}|null
     */
    public static function offer(User $user): ?array
    {
        $percent = SiteSetting::yearlyDiscountPercent();
        if ($percent <= 0) {
            return null;
        }

        $card = BillingSubscription::query()->where('user_id', $user->id)->where('type', 'default')->latest('id')->first();
        if ($card && $card->valid() && trim((string) $card->stripe_id) !== '') {
            // Paid by card: an active subscription (not a trial, not an unpaid renewal) on a monthly price.
            if (strtolower((string) $card->stripe_status) !== 'active' || $card->onTrial()) {
                return null;
            }
            $price = trim((string) $card->stripe_price) ?: trim((string) ($card->items()->latest('id')->value('stripe_price') ?? ''));
            // Our own record of every price a plan has had: no call to Stripe.
            $running = $price !== '' ? app(StripePricePlans::class)->planFor($price) : null;
            if (($running['cycle'] ?? '') !== 'monthly') {
                return null;
            }

            return self::result($running['plan'] ?? null, self::WAY_CARD, $percent);
        }

        // No card subscription in Stripe (a plan paid by manual payment or assigned by the team): not for this email.
        return null;
    }

    /** @return array{plan: Plan, way: string, percent: int, url: string}|null */
    private static function result(?Plan $plan, string $way, int $percent): ?array
    {
        if (! $plan instanceof Plan || $plan->isPack() || ! $plan->is_active || (int) $plan->price_cents <= 0
            || trim((string) $plan->stripe_price_yearly) === '') {
            return null;
        }

        return [
            'plan' => $plan,
            'way' => $way,
            'percent' => $percent,
            'url' => route('billing.page', ['plan' => (string) $plan->slug, 'billing_cycle' => 'yearly']),
        ];
    }
}
