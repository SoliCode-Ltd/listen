<?php

namespace App\Support;

use App\Models\BillingSubscription;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\StripePricePlans;
use App\Support\InApp\InApp;

/**
 * The studio's invitation to pay yearly, for members who already pay monthly by card
 * and have paid at least twice: their own plan, billed yearly at the yearly discount,
 * through the billing page's usual switch (the rest of the month is taken off the price).
 *
 * Never shown to a member on a trial, whose plan is set to end, whose renewal is unpaid,
 * who has a plan change waiting, who closed it, or in an app that shows nothing about plans.
 */
final class YearlyInvite
{
    /** Paid months before the invitation: the member has shown they keep the plan. */
    public const MIN_PAYMENTS = 2;

    /** Payments made by card (a Stripe charge), the way a monthly card plan is paid. */
    public const CARD_METHODS = [Payment::METHOD_CARD, Payment::METHOD_APPLE_PAY, Payment::METHOD_GOOGLE_PAY, Payment::METHOD_LINK];

    /**
     * What the studio shows, or null when nothing is.
     *
     * @return array{plan: Plan, plan_name: string, percent: int, months: int, url: string}|null
     */
    public static function for(?User $user): ?array
    {
        if ($user === null || rescue(fn () => InApp::hidesPlans(), true, false)) {
            return null;
        }

        return rescue(fn () => self::offer($user), null, false);
    }

    /**
     * @return array{plan: Plan, plan_name: string, percent: int, months: int, url: string}|null
     */
    public static function offer(User $user): ?array
    {
        $percent = SiteSetting::yearlyDiscountPercent();
        if ($percent <= 0 || $user->yearly_invite_dismissed_at !== null) {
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

    /** The member closed it: it stays closed. */
    public static function dismiss(User $user): void
    {
        $user->forceFill(['yearly_invite_dismissed_at' => now()])->save();
    }
}
