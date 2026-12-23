<?php

namespace App\Support;

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\StripePricePlans;
use Illuminate\Support\Facades\Cache;
use Laravel\Cashier\Cashier;

/**
 * Who the email inviting members to pay yearly goes to (App\Services\Newsletter\YearlyInviteEmail),
 * the newsletter's "Members paying monthly by card" audience: every member with a card
 * subscription in Stripe, active and on a monthly price, for their own plan billed yearly.
 *
 * Only card subscriptions in Stripe: never a plan paid by manual payment or assigned by the
 * team. Also left out: a member who already pays yearly, a free trial (nothing paid yet), a
 * card renewal still unpaid, a pack, a plan no longer on sale or without a yearly price, and a
 * member who pays less a month than the email reckons with (an older, lower price): its
 * saving would not be true for them.
 *
 * The saving the email names is Plan::yearlySavingPercent(): the yearly discount, or, while
 * plans are sold with a standing offer ("30% off every month"), what a year really saves a
 * member who holds that offer. Whoever pays the plan's price less its standing offer, or
 * more, is invited: the same amount on an older price counts too.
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
        $percent = Plan::yearlySavingPercent();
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
            if (($running['cycle'] ?? '') !== 'monthly' || ! ($running['plan'] ?? null) instanceof Plan) {
                return null;
            }
            // "50% less, a year for the price of 6 months" must be true for them: never a member
            // who pays less a month than the saving is worked out from (the yearly price is
            // today's, so it would save them less).
            if (! self::paysWhatTheSavingCountsOn($price, $running['plan'])) {
                return null;
            }

            return self::result($running['plan'], self::WAY_CARD, $percent);
        }

        // No card subscription in Stripe (a plan paid by manual payment or assigned by the team): not for this email.
        return null;
    }

    /**
     * Whether a member on this monthly price pays at least what the email's saving is worked
     * out from: the plan's price today, less its standing offer when it is sold with one
     * (Plan::getSoldPriceCents()). An older price is read from Stripe once and remembered for
     * six hours; one that cannot be read counts as lower, so nobody is told something that may
     * not be true.
     */
    private static function paysWhatTheSavingCountsOn(string $price, Plan $plan): bool
    {
        $counted = $plan->getSoldPriceCents();
        if ($price === trim((string) $plan->stripe_price_monthly)) {
            // Nobody on today's price pays less than it, less its standing offer. A standing
            // offer whose share is no longer known (cleared from the plan): its holders pay
            // less than anything the saving could be worked out from.
            return $plan->soldPriceIsKnown();
        }
        $known = rescue(fn () => Cache::remember('yearly_invite:price:'.$price, now()->addHours(6), function () use ($price): array {
            $object = Cashier::stripe()->prices->retrieve($price, []);

            return ['amount' => (int) ($object->unit_amount ?? 0), 'currency' => strtolower((string) ($object->currency ?? ''))];
        }), null, false);

        return is_array($known) && $known['currency'] === 'usd' && $known['amount'] > 0 && $known['amount'] >= $counted;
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
