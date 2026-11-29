<?php

namespace App\Support;

use App\Models\BillingSubscription;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\StripePricePlans;

/**
 * Who the one-time email inviting members to pay yearly goes to
 * (App\Services\Newsletter\YearlyInviteEmail): members who pay monthly by card and have
 * paid at least twice, for their own plan billed yearly at the yearly discount, through the
 * billing page's usual switch (what they haven't used of the month's credits comes off).
 *
 * Never a member on a trial, whose plan is set to end, whose renewal is unpaid, or who has a
 * plan change waiting.
 */
final class YearlyInvite
{
    /** Paid months before the invitation: the member has shown they keep the plan. */
    public const MIN_PAYMENTS = 2;

    /** Payments made by card (a Stripe charge), the way a monthly card plan is paid. */
    public const CARD_METHODS = [Payment::METHOD_CARD, Payment::METHOD_APPLE_PAY, Payment::METHOD_GOOGLE_PAY, Payment::METHOD_LINK];

    /**
     * Everyone the invitation is for, as it stands now: the newsletter's "Members paying
     * monthly by card" audience, worked out when it is sent.
     *
     * @return list<int>
     */
    public static function memberIds(): array
    {
        $ids = BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')
            ->distinct()->pluck('user_id');

        return User::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $user): bool => self::offer($user) !== null)
            ->map(fn (User $user): int => (int) $user->id)
            ->values()
            ->all();
    }

    /**
     * @return array{plan: Plan, plan_name: string, percent: int, months: int, url: string}|null
     */
    public static function offer(User $user): ?array
    {
        $percent = SiteSetting::yearlyDiscountPercent();
        if ($percent <= 0) {
            return null;
        }

        $subscription = BillingSubscription::query()->where('user_id', $user->id)->where('type', 'default')->latest('id')->first();
        if (! $subscription || ! $subscription->valid() || strtolower((string) $subscription->stripe_status) !== 'active'
            || $subscription->onTrial() || $subscription->onGracePeriod()) {
            return null;
        }

        $price = trim((string) $subscription->stripe_price) ?: trim((string) ($subscription->items()->latest('id')->value('stripe_price') ?? ''));
        // Our own record of every price a plan has had: no call to Stripe on a page load.
        $running = $price !== '' ? app(StripePricePlans::class)->planFor($price) : null;
        $plan = $running['plan'] ?? null;
        if (! $plan instanceof Plan || ($running['cycle'] ?? '') !== 'monthly' || ! $plan->is_active
            || (int) $plan->price_cents <= 0 || trim((string) $plan->stripe_price_yearly) === '') {
            return null;
        }

        if (app(PlanChanges::class)->scheduledFor($user) !== null) {
            return null;
        }

        $paid = Payment::query()->where('user_id', $user->id)->whereIn('method', self::CARD_METHODS)
            ->whereColumn('refunded_minor', '<', 'amount_minor')->count();
        if ($paid < self::MIN_PAYMENTS) {
            return null;
        }

        return [
            'plan' => $plan,
            'plan_name' => $plan->getLocalizedName() ?: (string) $plan->name,
            'percent' => $percent,
            'months' => (int) round(12 * $percent / 100),
            'url' => route('billing.page', ['plan' => (string) $plan->slug, 'billing_cycle' => 'yearly']),
        ];
    }
}
