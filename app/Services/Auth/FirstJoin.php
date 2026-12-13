<?php

namespace App\Services\Auth;

use App\Models\BillingSubscription;
use App\Models\BillingTrial;
use App\Models\CharPackPurchase;
use App\Models\ManualPaymentRequest;
use App\Models\PayLink;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\CharPackService;
use App\Services\Billing\PayLinks;
use App\Services\PlanAccessService;
use App\Support\Auth\MemberSessions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The first Google, Apple or Firebase Google sign-in joined to an existing account by its email
 * (the account has none of the three ids yet). Called where the join happens, before it writes
 * its id, and before the member joining is signed in.
 *
 * - An account a pay link made: PayLinks::beforeFirstJoin, exactly as before.
 * - An account whose email was never confirmed and that has never paid (hasPaid): whoever made it
 *   may not own the mailbox. They could have signed up first with someone else's address and a
 *   password of their own, and the mailbox's owner, joining now, must not share the account with
 *   them. So the email is marked confirmed (the provider has just vouched for it), the password
 *   becomes a new random one ("Forgot password" sets one again), the remember-me token changes,
 *   every saved session ends (MemberSessions::endAll; a session kept elsewhere ends on its next
 *   page because the password changed: AuthenticateSession), and developer keys, the extension's
 *   key, connected AI apps and the phones that get its notices go (PayLinks::endPayerAccess). The
 *   member joining is signed in after this, on a session of their own.
 * - An account that has paid is left exactly as it was, confirmed or not: a stranger does not pay
 *   for someone else's account, and the many paying members who signed up with a password before
 *   confirmation emails existed must keep their password, their signed-in apps and their keys.
 * - Every other account (email confirmed, or a join that is not the first) is left exactly as it was.
 *
 * Nothing is sent, and the studio history, voices, agents, credits and plan are never touched.
 */
final class FirstJoin
{
    public static function before(User $user): void
    {
        if (filled($user->google_id) || filled($user->apple_id) || filled($user->firebase_uid)) {
            return;
        }

        if (PayLinks::madeByPayLink($user)) {
            PayLinks::beforeFirstJoin($user);

            return;
        }

        if ($user->email_verified_at !== null) {
            return;
        }

        // A member who paid keeps everything exactly as today.
        if (self::hasPaid($user)) {
            return;
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'password' => Hash::make(Str::password(32)),
            'remember_token' => Str::random(60),
        ])->save();
        MemberSessions::endAll($user);
        PayLinks::endPayerAccess($user);

        Log::info('Unconfirmed account that never paid: its first Google or Apple sign-in reset its password, ended its other sessions and let go its keys.', [
            'user_id' => $user->id,
        ]);
    }

    /**
     * Whether the account has ever had a successful payment. True when any of these holds:
     * - a charge kept in the payments ledger (payments.amount_minor above zero: PaymentLedger keeps
     *   each paid Stripe charge of the member's customer, and InstaPay / Vodafone Cash once approved);
     * - a character pack or extra credits paid (char_pack_purchases.status = paid);
     * - an InstaPay / Vodafone Cash payment the team approved (manual_payment_requests.status = approved);
     * - a free trial that charged (billing_trials.paid_at set);
     * - a Stripe subscription that took a payment (billing_subscriptions: active, past_due or unpaid,
     *   or cancelled without a trial; never one whose trial is unpaid, and never trialing, incomplete
     *   or incomplete_expired);
     * - a pay link that took money for this account (pay_links, PayLink::MONEY_TAKEN);
     * - an active plan with a price, or a pack, that no unpaid free trial gives (one the team
     *   granted, kept so that its keys keep working).
     * A free trial that has not charged yet is not a payment, nor one cancelled before it charged: it
     * needs only a card on file.
     */
    public static function hasPaid(User $user): bool
    {
        $userId = (int) $user->id;

        return Payment::query()->where('user_id', $userId)->where('amount_minor', '>', 0)->exists()
            || CharPackPurchase::query()->where('user_id', $userId)->where('status', CharPackPurchase::STATUS_PAID)->exists()
            || ManualPaymentRequest::query()->where('user_id', $userId)->where('status', ManualPaymentRequest::STATUS_APPROVED)->exists()
            || BillingTrial::query()->where('user_id', $userId)->whereNotNull('paid_at')->exists()
            || BillingSubscription::query()
                ->where('user_id', $userId)
                ->where(function ($query): void {
                    $query->whereIn('stripe_status', ['active', 'past_due', 'unpaid'])
                        ->orWhere(fn ($cancelled) => $cancelled->where('stripe_status', 'canceled')->whereNull('trial_ends_at'));
                })
                ->whereNotExists(fn ($trial) => $trial->selectRaw('1')->from('billing_trials')
                    ->whereColumn('billing_trials.stripe_subscription_id', 'billing_subscriptions.stripe_id')
                    ->whereNull('billing_trials.paid_at'))
                ->exists()
            || (PayLink::ready() && PayLink::query()->where('user_id', $userId)->whereIn('status', PayLink::MONEY_TAKEN)->exists())
            || self::grantedPaidPlan($userId);
    }

    /**
     * An active plan with a price, or a pack, while no unpaid free trial is open (a trial's plan is not
     * a payment): one still trialing, or one cancelled before it charged whose plan runs to its end date
     * (PlanAccessService::userHasUnpaidTrialWindow).
     */
    private static function grantedPaidPlan(int $userId): bool
    {
        if (BillingTrial::query()->where('user_id', $userId)->whereNull('paid_at')->where('status', BillingTrial::STATUS_TRIALING)->exists()
            || app(PlanAccessService::class)->userHasUnpaidTrialWindow($userId)) {
            return false;
        }

        $plan = app(PlanAccessService::class)->resolveActivePlanForUserId($userId);

        return ($plan !== null && ((int) $plan->price_cents > 0 || $plan->isPack()))
            || app(CharPackService::class)->activePackPlan($userId) !== null;
    }
}
