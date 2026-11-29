<?php

namespace App\Support;

use App\Models\BillingSubscription;
use App\Models\ManualPaymentRequest;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\StripePricePlans;

/**
 * Who the email inviting members to pay yearly goes to (App\Services\Newsletter\YearlyInviteEmail),
 * the newsletter's "Members on a monthly plan" audience: every member on a paid plan who pays
 * for it monthly, by card or by manual payment, for their own plan billed yearly.
 *
 * Left out, because the email would not be true for them or its button would not work:
 * - a member who already pays yearly;
 * - a free trial (nothing paid yet), or a card renewal still unpaid;
 * - a plan the team gave (nothing paid by the member);
 * - a pack, a free plan, a plan no longer on sale or without a yearly price.
 *
 * A card member who has asked to cancel, or booked a lower plan for the renewal, is included:
 * paying yearly calls the cancellation or the booking off (BillingController, tested).
 */
final class YearlyInvite
{
    public const WAY_CARD = 'card';

    public const WAY_MANUAL = 'manual';

    /**
     * Everyone the email is for, as it stands now: the audience, worked out when it is sent.
     *
     * @return list<int>
     */
    public static function memberIds(): array
    {
        $card = BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')->pluck('user_id');
        $manual = Subscription::query()->where('status', 'active')->where('billing_payment_state', 'manual_override')
            ->where('current_period_end', '>', now())->pluck('user_id');

        return User::query()->whereIn('id', $card->merge($manual)->unique()->values())->orderBy('id')->get()
            ->filter(fn (User $user): bool => self::offer($user) !== null)
            ->map(fn (User $user): int => (int) $user->id)
            ->values()
            ->all();
    }

    /**
     * The member's own monthly plan and how they pay for it, or null when the email is not for them.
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
        if ($card && $card->valid()) {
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

        // Paid by manual payment: the plan running now, set by an approved monthly payment.
        $row = Subscription::query()->where('user_id', $user->id)->latest('id')->with('plan')->first();
        if (! $row || $row->status !== 'active' || (string) $row->billing_payment_state !== 'manual_override'
            || $row->current_period_end === null || $row->current_period_end->isPast()) {
            return null;
        }
        $paid = ManualPaymentRequest::query()->where('user_id', $user->id)
            ->where('status', ManualPaymentRequest::STATUS_APPROVED)
            ->where('approved_subscription_id', $row->id)->where('plan_id', $row->plan_id)
            ->latest('id')->first();
        if (! $paid || strtolower((string) $paid->billing_cycle) !== 'monthly') {
            // No payment behind it: given by the team. Or already yearly.
            return null;
        }

        return self::result($row->plan, self::WAY_MANUAL, $percent);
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
