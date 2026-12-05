<?php

namespace App\Http\Controllers;

use App\Exceptions\SubscriptionStillLiveException;
use App\Models\BillingSubscription;
use App\Models\BillingTrial;
use App\Models\CancelOffer;
use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Services\Billing\CancelOffers;
use App\Services\Billing\CardDecline;
use App\Services\Billing\ExtraCredits;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\RenewalGrace;
use App\Services\Billing\SavedPaymentMethodRecorder;
use App\Services\Billing\StripePricePlans;
use App\Services\Billing\TrialEligibilityService;
use App\Services\Billing\TrialOutcomeService;
use App\Services\Billing\UnpaidRenewalOffers;
use App\Services\Billing\UnusedCredits;
use App\Services\BillingLifecycleService;
use App\Services\BillingSyncService;
use App\Services\DemoHistoryImporter;
use App\Services\LocalizedPricingService;
use App\Services\PlanAccessService;
use App\Services\StripeWebhookEmailService;
use App\Support\DiscountTerms;
use App\Support\VoiceTier;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Exceptions\IncompletePayment;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;

class BillingController extends Controller
{
    public function __construct(
        private readonly BillingSyncService $billingSyncService,
        private readonly DemoHistoryImporter $demoHistoryImporter,
        private readonly LocalizedPricingService $localizedPricingService,
        private readonly PlanAccessService $planAccessService,
        private readonly StripeWebhookEmailService $stripeWebhookEmailService,
        private readonly TrialEligibilityService $trialEligibility,
        private readonly SavedPaymentMethodRecorder $savedCards,
        private readonly TrialOutcomeService $trialOutcomes,
        private readonly StripePricePlans $stripePrices,
        private readonly PlanChanges $planChanges,
        private readonly UnusedCredits $unusedCredits,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $this->billingSyncService->syncIfStale($user);

        $activePlan = $this->planAccessService->resolveActivePlanForUserId((int) $user->id);
        $subscription = $this->currentDefaultSubscription($user);
        $activePlan = $this->resolveConsistentActivePlan($activePlan, $subscription);
        $stripeKey = (string) config('services.stripe.key', '');
        $stripeSecret = (string) config('services.stripe.secret', '');
        $stripeReady = trim($stripeKey) !== '' && trim($stripeSecret) !== '';

        // The card renewals use, as Manage Subscription finds it: the subscription's own card
        // first, so a member whose card is kept only on the subscription is not asked for it again.
        $defaultPaymentMethod = $this->loadDefaultPaymentMethod($user, $stripeReady, $subscription && $subscription->valid() ? $subscription : null);
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);
        $selectedPlan = trim((string) $request->query('plan', ''));
        $validPlanSlugs = Plan::query()->subscriptionPlans()
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->pluck('slug')
            ->all();
        $locale = app()->getLocale();
        // A member without a paid plan looking at a plan's checkout: noted, so a reminder can
        // follow if they leave without paying (Newsletter → Purchase follow-ups).
        // Not when a browser only fetches the page ahead of time (the site prefetches a page's
        // other language): nobody opened anything then.
        $prefetched = str_contains(strtolower((string) $request->header('Sec-Purpose', (string) $request->header('Purpose', ''))), 'prefetch')
            || strtolower((string) $request->header('X-Moz', '')) === 'prefetch';
        if (! $prefetched && in_array($selectedPlan, $validPlanSlugs, true) && (! $activePlan || (int) $activePlan->price_cents <= 0)) {
            $chosenPlan = Plan::query()->where('slug', $selectedPlan)->first();
            if ($chosenPlan) {
                app(\App\Services\Billing\PurchaseFollowUps::class)->checkoutOpened($user, $chosenPlan, (string) $request->query('billing_cycle', 'monthly'), $locale);
            }
        }
        $scheduled = $this->planChanges->scheduledFor($user);
        // A plan paid by hand or given by the team that still runs: a lower plan starts when it ends.
        $heldUntil = $this->planChanges->heldUntil($user);
        // A move down pays the lower plan's full price: those plans show no offer.
        $withoutOffer = $this->planChanges->plansWithoutOffer($user, $activePlan);
        $overdueNotice = $this->overdueRenewalNotice($user);

        return view('billing', [
            // The extra-credits window, opened by ?extra_credits=1: the address the credits-ended email
            // and the Android app send members to. Neither app opens /billing itself (unlike /dashboard),
            // so on a phone it stays in the browser, where it can be paid.
            'canBuyExtraCredits' => app(ExtraCredits::class)->status((int) $user->id) === ExtraCredits::STATUS_OK,
            'activePlan' => $activePlan,
            'currentPlanSlug' => (string) ($activePlan?->slug ?? 'free'),
            'activeTierLabel' => VoiceTier::label((string) ($activePlan?->voice_tier ?: 'standard')),
            'plans' => $this->resolveCheckoutPlans($stripeReady, $countryContext, $withoutOffer),
            'yearlyDiscountPercent' => SiteSetting::yearlyDiscountPercent(),
            'selectedPlan' => in_array($selectedPlan, $validPlanSlugs, true) ? $selectedPlan : '',
            'stripeReady' => $stripeReady,
            'stripeKey' => $stripeKey,
            'defaultPaymentMethod' => $defaultPaymentMethod,
            'countryContext' => $countryContext,
            'paymentBrandAssets' => $this->localizedPricingService->paymentBrandAssets(),
            'trialOffer' => $this->trialEligibility->offerFor($user),
            // On a paid plan, a higher plan costs the difference today and a lower one starts at
            // the renewal; on a trial, a lower plan moves the trial (the order details say which).
            'paidPlanChange' => $stripeReady && (($subscription && $subscription->valid()) || $heldUntil !== null),
            'currentCycle' => $activePlan && (int) $activePlan->price_cents > 0 && ! $activePlan->isPack() ? $this->planChanges->currentCycle($user, $subscription) : null,
            // Paid by hand (or given) and still running: a lower plan paid by InstaPay or Vodafone
            // Cash starts the day it ends, and the payment panel says so.
            'heldStart' => $heldUntil !== null && $activePlan ? [
                'date' => $this->planChanges->date($heldUntil, $locale),
                'current' => $activePlan->getLocalizedName($locale) ?: (string) $activePlan->name,
            ] : null,
            // The plans below the member's own (PlanChanges::direction); their own plan
            // monthly, when they pay yearly, is told apart on the page.
            'lowerPlanSlugs' => array_values(array_diff($withoutOffer, [(string) ($activePlan?->slug ?? '')])),
            'planChange' => $scheduled ? $this->planChanges->describe($scheduled, $countryContext, $locale) : null,
            // Apple Pay and Google Pay pay whatever is due today by card (a new plan, a higher
            // plan's difference) and hand over the card for a free trial; the page decides for
            // each choice (a lower plan, a resumed one or a trial's end stays with the card
            // boxes). Not while a renewal is overdue: that is paid from Manage Subscription.
            'walletPay' => $stripeReady && $overdueNotice === null,
            // A running free trial: another plan ends it only once the member agrees, which
            // the card boxes ask; the wallet stays out of it.
            'runningTrial' => (bool) ($subscription && $subscription->valid() && $subscription->onTrial()),
            'paymentOverdueNotice' => $overdueNotice,
        ]);
    }

    /**
     * While a failed renewal's grace days keep the member's plan on, its payment
     * is made from Manage Subscription (a card update pays the unpaid invoice).
     * Checkout never replaces that subscription: it would cancel it and void the
     * invoice before charging the new card, so one more decline would end the
     * plan before its grace days run out. Once Stripe has ended the subscription
     * there is nothing left to pay, and a new plan can be bought. What the member
     * is told, or null.
     */
    private function overdueRenewalNotice(User $user): ?string
    {
        $plan = Subscription::query()->where('user_id', $user->id)->latest('id')->with('plan')->first();
        if (! RenewalGrace::keeps($plan) || ! $this->renewalStillOwed($this->currentDefaultSubscription($user))) {
            return null;
        }

        return __('ui.billing.pay_overdue_first', ['date' => $this->formatCarbonDate($plan->billing_grace_ends_at)]);
    }

    public function manage(Request $request, CancelOffers $cancelOffers, UnpaidRenewalOffers $unpaidOffers)
    {
        $user = $request->user();
        $userId = (int) $user->id;
        $this->billingSyncService->syncIfStale($user, true);

        $stripeKey = (string) config('services.stripe.key', '');
        $stripeSecret = (string) config('services.stripe.secret', '');
        $stripeReady = trim($stripeKey) !== '' && trim($stripeSecret) !== '';
        $locale = (string) app()->getLocale();
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);

        $subscription = $this->currentDefaultSubscription($user);
        $stripeValid = (bool) ($subscription?->valid() ?? false);
        $onGracePeriod = (bool) ($subscription?->onGracePeriod() ?? false);

        // Show the plan the member actually gets (the one every limit uses),
        // and log it if Stripe says otherwise so a broken sync gets noticed.
        $accessPlan = $this->planAccessService->resolveAccessPlanForUserId($userId);
        $stripePlan = $this->resolveConsistentActivePlan($accessPlan, $subscription);
        if ($stripePlan && $accessPlan && (string) $stripePlan->slug !== (string) $accessPlan->slug && ! $accessPlan->isPack()) {
            Log::warning('Manage subscription: Stripe plan and enforced plan differ.', [
                'user_id' => $userId,
                'stripe_plan' => $stripePlan->slug,
                'enforced_plan' => $accessPlan->slug,
            ]);
        }

        // A card plan behind on payment is not a plan paid by hand: during its grace
        // days it is still on, and the page says until when (RenewalGrace).
        $local = Subscription::query()->where('user_id', $userId)->where('status', 'active')->latest('id')->with('plan')->first();
        $inGrace = RenewalGrace::keeps($local);
        $cardPaymentMissing = $local !== null
            && (string) $local->billing_payment_state === 'past_due'
            && $this->renewalStillOwed($subscription);
        $manual = $stripeValid || $inGrace || $cardPaymentMissing ? null : $this->manualSubscriptionState($user);
        $hasStripeCustomer = $user->hasStripeId();

        $periodEnd = null;
        $renews = $stripeValid && ! $onGracePeriod
            && in_array(strtolower((string) $subscription?->stripe_status), ['active', 'trialing'], true);
        if ($renews && $stripeReady && $hasStripeCustomer) {
            try {
                $periodEnd = $subscription->currentPeriodEnd();
            } catch (\Throwable $exception) {
                Log::warning('Unable to resolve Stripe current period end for manage subscription page.', [
                    'user_id' => $userId,
                    'subscription_id' => $subscription->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $billingProfileRemoved = ! $hasStripeCustomer
            && (bool) ($subscription?->id)
            && trim((string) ($subscription?->stripe_id ?? '')) !== '';

        $stripeInvoices = $this->loadInvoices($user, $stripeReady, $countryContext, $locale);
        $scheduled = $this->planChanges->scheduledFor($user);
        $upcomingCharge = $stripeReady && $renews ? $this->resolveUpcomingCharge($subscription, $countryContext, $locale, $scheduled) : null;
        // In a failed renewal's grace days the member can cancel too: the plan then ends now.
        $cancelEndsNow = $this->cancelEndsNow($user, $subscription);

        return view('manage-subscription', [
            'activePlan' => $accessPlan,
            'activePlanName' => $accessPlan
                ? ($accessPlan->getLocalizedName($locale) ?: $accessPlan->name)
                : __('ui.dashboard.free_plan'),
            'activeTierLabel' => VoiceTier::label($this->planAccessService->resolveTierForPlan($accessPlan)),
            'stripeReady' => $stripeReady,
            'stripeKey' => $stripeKey,
            'defaultPaymentMethod' => $this->loadDefaultPaymentMethod($user, $stripeReady, $stripeValid ? $subscription : null),
            'invoices' => array_merge($stripeInvoices['rows'], $this->cardPurchaseReceipts($user, $countryContext, $locale), $this->manualPaymentReceipts($user, $locale)),
            'billing' => $this->billingSummary($user, $subscription, $stripeValid, $manual, $stripeInvoices['last_paid'], $upcomingCharge, $locale),
            'hasCancelableSubscription' => ($stripeValid && ! $onGracePeriod) || $cancelEndsNow,
            'cancelEndsNow' => $cancelEndsNow,
            // The one offer shown before the reason, to a member it is for (CancelOffers). If it
            // cannot be worked out (its table not there yet, on the day it is deployed), the page
            // opens all the same, with the dialog as it always was.
            'cancelOffer' => $stripeReady && $stripeValid && ! $onGracePeriod && ! $cancelEndsNow
                ? rescue(fn () => $this->cancelOfferForPage($cancelOffers->termsFor($user), $countryContext, $locale,
                    $cancelOffers->keeps($accessPlan, $this->planAccessService->freePlan(), $locale)))
                // A renewal still unpaid in its grace days: the share off what is owed, paid now
                // (UnpaidRenewalOffers). Cancelling ends the plan today, and the page says so.
                : ($stripeReady && $cancelEndsNow
                    ? rescue(fn () => $this->cancelOfferForPage($unpaidOffers->termsFor($user), $countryContext, $locale,
                        $cancelOffers->keeps($accessPlan, $this->planAccessService->freePlan(), $locale), CancelOffer::KIND_UNPAID))
                    : null),
            'isCancellationScheduled' => $onGracePeriod,
            'billingProfileRemoved' => $billingProfileRemoved,
            'subscriptionStatus' => $manual['status'] ?? $this->subscriptionStatusLabel($subscription, $hasStripeCustomer),
            'subscriptionEndsAt' => $onGracePeriod && $subscription?->ends_at ? $this->formatCarbonDate($subscription->ends_at) : null,
            'subscriptionRenewsAt' => $periodEnd ? $this->formatCarbonDate($periodEnd) : null,
            'upcomingCharge' => $upcomingCharge,
            'trialNotice' => $this->trialNotice($user, $locale),
            // Once Stripe has ended the subscription, a card update pays nothing: the
            // plan still stays on until the date the member was told.
            'paymentGraceNotice' => $inGrace ? __($cardPaymentMissing ? 'ui.manage_subscription.payment_grace_notice' : 'ui.manage_subscription.payment_grace_ended_notice', [
                'plan' => $local->plan->getLocalizedName($locale) ?: (string) $local->plan->name,
                'date' => $this->formatCarbonDate($local->billing_grace_ends_at),
            ]) : null,
            'manual' => $manual,
            'planChange' => $scheduled ? $this->planChanges->describe($scheduled, $countryContext, $locale) : null,
        ]);
    }

    /**
     * "Keep my plan": the lower plan waiting for the renewal is called off, and the
     * current plan renews as before. Nothing is charged.
     */
    public function keepPlan(Request $request)
    {
        $user = $request->user();
        $scheduled = $this->planChanges->scheduledFor($user);
        if (! $scheduled || ! $scheduled->canBeKept()) {
            return response()->json(['ok' => false, 'message' => __('ui.plan_change.nothing_to_keep')], 422);
        }

        $lock = Cache::lock('billing-subscribe:'.$user->id, 60);
        if (! $lock->get()) {
            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_payment_in_progress')], 409);
        }

        try {
            $this->planChanges->cancel($user, 'kept');
            $this->billingSyncService->syncIfStale($user, true);
        } catch (\Throwable $exception) {
            Log::warning('Unable to keep the current plan.', ['user_id' => $user->id, 'error' => $exception->getMessage()]);

            return response()->json(['ok' => false, 'message' => __('ui.plan_change.keep_failed')], 422);
        } finally {
            $lock->release();
        }

        $locale = app()->getLocale();
        $current = $scheduled->fromPlan;

        return response()->json([
            'ok' => true,
            'message' => __('ui.plan_change.kept_message', [
                'plan' => $current ? ($current->getLocalizedName($locale) ?: (string) $current->name) : __('ui.billing.plan'),
                'date' => $this->planChanges->date($scheduled->starts_at, $locale),
            ]),
        ]);
    }

    /**
     * "20% off (−$1.80)" for an invoice with a discount, or null.
     */
    private function discountLabel(mixed $stripeInvoice, string $currency): ?string
    {
        $discount = 0;
        foreach ((array) ($stripeInvoice->total_discount_amounts ?? []) as $row) {
            $discount += (int) (is_object($row) ? ($row->amount ?? 0) : ($row['amount'] ?? 0));
        }
        $subtotal = (int) ($stripeInvoice->subtotal ?? 0);
        if ($discount <= 0 || $subtotal <= 0) {
            return null;
        }

        return __('ui.manage_subscription.discount_value', [
            'percent' => (int) round($discount / $subtotal * 100),
            'amount' => $this->savedAmount($this->formatInvoiceTotalLabel($discount, $currency)),
        ]);
    }

    /** "−119 EGP" kept left-to-right inside Arabic text. */
    private function savedAmount(string $formatted): string
    {
        return "\u{2066}−".$formatted."\u{2069}";
    }

    /**
     * What the member paid last, what they pay next and how often, for card and manual plans.
     *
     * @return array<string, mixed>
     */
    private function billingSummary(User $user, ?BillingSubscription $subscription, bool $stripeValid, ?array $manual, ?array $lastCard, ?array $upcoming, string $locale): array
    {
        $cycle = null;
        $since = null;
        $last = $lastCard;
        $next = null;

        if ($stripeValid && $subscription) {
            $cycle = $this->billingSubscriptionPlan($subscription)['cycle'] ?? null;
            $since = $subscription->created_at ? $this->formatCarbonDate($subscription->created_at) : null;
            if ($upcoming) {
                $next = ['amount' => $upcoming['total'], 'date' => $upcoming['date'] ?? null, 'discount' => $upcoming['discount'] ?? null, 'manual' => false];
            }
        } elseif ($manual && ! empty($manual['plan_slug'])) {
            $payments = \App\Models\ManualPaymentRequest::query()
                ->forPlans()
                ->where('user_id', $user->id)
                ->where('status', \App\Models\ManualPaymentRequest::STATUS_APPROVED)
                ->orderBy('id')
                ->get();
            $first = $payments->first();
            $latest = $payments->last();
            if ($latest) {
                $snapshot = is_array($latest->price_snapshot) ? $latest->price_snapshot : [];
                $currency = strtoupper((string) ($latest->currency ?: 'EGP'));
                $amount = (int) $latest->expected_amount_minor;
                $full = (int) ($snapshot['full_amount_minor'] ?? 0);
                $cycle = in_array((string) $latest->billing_cycle, ['monthly', 'yearly'], true) ? (string) $latest->billing_cycle : null;
                $last = [
                    'amount' => $this->formatMinor($amount, $currency),
                    'date' => $this->formatCarbonDate($latest->reviewed_at ?? $latest->created_at),
                    'method' => $this->localizedPricingService->paymentMethodMeta((string) $latest->payment_method)['label'],
                    'discount' => $full > $amount ? __('ui.manage_subscription.discount_value', [
                        'percent' => (int) ($snapshot['discount_percent'] ?? round((1 - $amount / $full) * 100)),
                        'amount' => $this->savedAmount($this->formatMinor($full - $amount, $currency)),
                    ]) : null,
                ];
                $since = $this->formatCarbonDate($first->reviewed_at ?? $first->created_at);

                // Not renewed automatically: what renewing costs today, and by when.
                // A plan the team gave has no price to renew at.
                $plan = empty($manual['granted']) ? Plan::query()->where('slug', $manual['plan_slug'])->first() : null;
                $quote = $plan ? $this->localizedPricingService->egpPriceQuote($plan, $cycle ?? 'monthly', (string) $latest->payment_method, $locale) : null;
                if ($quote) {
                    $next = [
                        'amount' => $this->formatMinor((int) $quote['amount_minor'], (string) $quote['currency']),
                        'date' => $manual['ends_at'] ?? null,
                        'discount' => (int) ($quote['discount_percent'] ?? 0) > 0 ? __('ui.manage_subscription.discount_value', [
                            'percent' => (int) $quote['discount_percent'],
                            'amount' => $this->savedAmount($this->formatMinor((int) $quote['full_amount_minor'] - (int) $quote['amount_minor'], (string) $quote['currency'])),
                        ]) : null,
                        'manual' => true,
                    ];
                }
            }
        }

        return [
            'cycle' => $cycle ? __('ui.billing.'.$cycle) : null,
            'since' => $since,
            'last' => $last,
            'next' => $next,
        ];
    }

    private function formatMinor(int $amountMinor, string $currency): string
    {
        $currency = strtoupper($currency);

        return $currency === 'USD'
            ? $this->formatInvoiceTotalLabel($amountMinor, 'USD')
            : number_format($amountMinor / 100, $amountMinor % 100 === 0 ? 0 : 2).' '.$currency;
    }

    /**
     * A plan paid by InstaPay / Vodafone Cash: no Stripe subscription, an end
     * date set when the payment was approved, and no automatic renewal.
     *
     * @return array{status:?string, ends_at:?string, expired:bool, plan_slug:?string, plan_name?:string, pending_plan:?string, paid_manually:bool, granted?:bool}|null
     */
    private function manualSubscriptionState(User $user): ?array
    {
        $local = Subscription::query()->where('user_id', $user->id)->latest('id')->with('plan')->first();
        $pending = \App\Models\ManualPaymentRequest::query()
            ->forPlans()
            ->where('user_id', $user->id)
            ->where('status', \App\Models\ManualPaymentRequest::STATUS_PENDING)
            ->whereNotNull('submitted_at')
            ->latest('id')
            ->with('plan')
            ->first();
        $pendingPlan = $pending?->plan ? ($pending->plan->getLocalizedName((string) app()->getLocale()) ?: $pending->plan->name) : null;

        if (! $local || (int) ($local->plan?->price_cents ?? 0) <= 0) {
            return $pendingPlan ? ['status' => null, 'ends_at' => null, 'expired' => false, 'plan_slug' => null, 'pending_plan' => $pendingPlan, 'paid_manually' => false] : null;
        }

        // A paid plan without a card subscription: paid by InstaPay / Vodafone Cash, or set by an admin.
        $end = $local->current_period_end;
        $expired = (string) $local->status !== 'active' || ($end !== null && $end->isPast());
        // Given by the Listen team: nothing was paid for this plan, by hand or by card.
        $granted = ! \App\Models\ManualPaymentRequest::query()
                ->forPlans()
                ->where('user_id', $user->id)
                ->where('plan_id', $local->plan_id)
                ->where('status', \App\Models\ManualPaymentRequest::STATUS_APPROVED)
                ->exists()
            && ! BillingSubscription::query()
                ->where('user_id', $user->id)
                ->whereNotIn('stripe_status', ['canceled', 'incomplete_expired'])
                ->exists()
            && ! $this->planAccessService->userHasUnpaidTrialWindow((int) $user->id);
        $paidManually = ! $granted && (string) $local->billing_payment_state === 'manual_override';

        return [
            'status' => $expired ? 'Expired' : ($paidManually ? 'Active manual' : 'Active'),
            'ends_at' => $end ? $this->formatCarbonDate($end) : null,
            'expired' => $expired,
            'plan_slug' => (string) $local->plan?->slug,
            'plan_name' => $local->plan ? ($local->plan->getLocalizedName((string) app()->getLocale()) ?: (string) $local->plan->name) : '',
            'pending_plan' => $pendingPlan,
            'paid_manually' => $paidManually,
            'granted' => $granted,
        ];
    }

    /**
     * One-time card payments (extra credits, a pack): Stripe makes no invoice for
     * them, so they are listed from their own records, with the card invoices.
     *
     * @return array<int, array<string, string>>
     */
    private function cardPurchaseReceipts(User $user, array $countryContext, string $locale): array
    {
        return \App\Models\CharPackPurchase::query()
            ->where('user_id', $user->id)
            ->where('method', \App\Models\CharPackPurchase::METHOD_CARD)
            ->whereIn('status', [\App\Models\CharPackPurchase::STATUS_PAID, \App\Models\CharPackPurchase::STATUS_REFUNDED])
            ->latest('paid_at')
            ->limit(24)
            ->with('plan')
            ->get()
            ->map(fn (\App\Models\CharPackPurchase $purchase): array => [
                'id' => '',
                'date' => $this->formatCarbonDate($purchase->paid_at ?? $purchase->created_at),
                'status' => $purchase->status === \App\Models\CharPackPurchase::STATUS_REFUNDED ? 'REFUNDED' : 'PAID',
                'total' => $this->formatChargedAmount((int) $purchase->amount_minor, (string) $purchase->currency, $countryContext, $locale),
                'purpose' => $purchase->isExtraCredits()
                    ? trans_choice('ui.extra_credits.receipt_label', $purchase->minutes())
                    : (string) ($purchase->plan?->getLocalizedName($locale) ?: ($purchase->plan?->name ?? '')),
                'pay_url' => '',
            ])
            ->all();
    }

    /**
     * Approved InstaPay / Vodafone Cash payments, listed with the card invoices.
     *
     * @return array<int, array<string, string>>
     */
    private function manualPaymentReceipts(User $user, string $locale): array
    {
        return \App\Models\ManualPaymentRequest::query()
            ->where('user_id', $user->id)
            ->where('status', \App\Models\ManualPaymentRequest::STATUS_APPROVED)
            ->latest('id')
            ->limit(24)
            ->with('plan')
            ->get()
            ->map(function ($payment) use ($locale): array {
                $currency = strtoupper((string) ($payment->currency ?: 'EGP'));
                $amount = (int) $payment->expected_amount_minor;

                // Extra credits are named by what they bought, not by the plan they were bought on.
                $what = $payment->isExtraCredits()
                    ? trans_choice('ui.extra_credits.receipt_label', (int) (($payment->price_snapshot ?? [])['minutes'] ?? 0))
                    : ($payment->plan ? ($payment->plan->getLocalizedName($locale) ?: $payment->plan->name) : '');

                return [
                    'id' => '',
                    'date' => $this->formatCarbonDate($payment->reviewed_at ?? $payment->created_at),
                    'status' => 'PAID',
                    'total' => number_format($amount / 100, $amount % 100 === 0 ? 0 : 2).' '.$currency,
                    'purpose' => trim(($what !== '' ? $what.' · ' : '').__('ui.manage_subscription.manual_payment_label')),
                    'pay_url' => '',
                ];
            })
            ->all();
    }

    public function subscribe(Request $request)
    {
        if (! $this->isStripeReady()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_not_configured'),
            ], 422);
        }

        $user = $request->user();
        // The Google Ads click, for when Stripe says the invoice is paid (AdsPurchases).
        app(\App\Services\Billing\AdsPurchases::class)->rememberClick($user, $request);

        $validated = $request->validate([
            'plan' => ['required', 'string', 'max:50'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
            'payment_method' => ['nullable', 'string', 'max:255'],
            'save_card' => ['nullable', 'boolean'],
            'end_trial' => ['nullable', 'boolean'],
            'proration_date' => ['nullable', 'integer'],
            'ads_event_id' => ['nullable', 'string', 'max:100'],
        ]);
        // Where the member is buying from, for the ChatGPT Ads event sent once Stripe says it is paid.
        rescue(fn () => app(\App\Services\Billing\ChatGptAdsConversions::class)->rememberCheckout($user, $request, (string) $validated['plan'], (string) $validated['billing_cycle']));
        // The moment the member's order details were worked out, so the charge matches them.
        $prorationDate = isset($validated['proration_date']) ? (int) $validated['proration_date'] : null;

        // A renewal payment still overdue in its grace days: paid from Manage Subscription.
        $overdue = $this->overdueRenewalNotice($user);
        if ($overdue !== null) {
            return response()->json([
                'ok' => false,
                'payment_overdue' => true,
                'manage_url' => route('manage-subscription.page'),
                'message' => $overdue,
            ], 409);
        }

        // Dynamically validate plan slug exists as an active paid plan
        $planRecord = Plan::query()->subscriptionPlans()
            ->where('slug', $validated['plan'])
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->first();

        if (! $planRecord) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_invalid_plan'),
            ], 422);
        }

        $priceId = $this->resolveStripePriceId($validated['plan'], $validated['billing_cycle']);
        if ($priceId === '') {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_price_not_configured'),
            ], 422);
        }

        // One payment at a time for each member: a second click or tab never starts
        // a second subscription while the first one is still going through.
        $lock = Cache::lock('billing-subscribe:'.$user->id, 60);
        if (! $lock->get()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_payment_in_progress'),
            ], 409);
        }

        try {
            return $this->subscribeWhileLocked($request, $user, $validated, $planRecord, $priceId, $prorationDate);
        } finally {
            $lock->release();
        }
    }

    /**
     * The payment itself, while the member's payment lock is held (subscribe()).
     *
     * @param  array<string, mixed>  $validated
     */
    private function subscribeWhileLocked(Request $request, User $user, array $validated, Plan $planRecord, string $priceId, ?int $prorationDate)
    {
        $paymentMethod = trim((string) ($validated['payment_method'] ?? ''));
        $saveCard = $validated['save_card'] ?? true;

        // Resolve active discount coupon for this plan/cycle.
        $couponId = $this->resolveCheckoutCouponId($planRecord, (string) $validated['billing_cycle']);

        try {
            $this->ensureStripeCustomer($user);

            if ($paymentMethod !== '') {
                $this->assertCardPaymentMethod($paymentMethod);
                // Only save card as default if user consented
                if ($saveCard) {
                    $user->updateDefaultPaymentMethod($paymentMethod);
                }
            }

            $subscription = $this->currentDefaultSubscription($user);
            if (! $subscription || ! $subscription->valid()) {
                // Our copy can be out of date: Stripe decides. A subscription it still
                // runs is used as it is, so nobody is ever charged for a second one.
                $subscription = $this->liveSubscriptionInStripe($user) ?? $subscription;
            }
            // The same plan and cycle, at today's price or an older one the member kept.
            $samePlan = $subscription && $this->isOnPlan($subscription, $priceId, (string) $planRecord->slug, (string) $validated['billing_cycle']);
            $charged = true;
            $cycle = (string) $validated['billing_cycle'];

            // Upgrades now, downgrades at renewal (App\Services\Billing\PlanChanges).
            ['heldUntil' => $heldUntil, 'fromPlan' => $fromPlan, 'fromCycle' => $fromCycle] = $this->changeFrom($user, $subscription);
            $direction = PlanChanges::direction($fromPlan, $fromCycle, $planRecord, $cycle);
            $scheduled = $this->planChanges->scheduledFor($user);

            // The lower plan already waits for this renewal: nothing more to do.
            if ($scheduled && (int) $scheduled->to_plan_id === (int) $planRecord->id && $scheduled->billing_cycle === $cycle) {
                return response()->json([
                    'ok' => true,
                    'charged' => false,
                    'scheduled' => true,
                    'message' => __('ui.plan_change.already_scheduled', [
                        'plan' => $this->planDisplayName($planRecord),
                        'date' => $this->planChanges->date($scheduled->starts_at, app()->getLocale()),
                    ]),
                ]);
            }

            // A lower plan paid by hand already waits for its day: it is paid for, so any
            // other plan needs the team (a card plan would call it off on that day).
            if ($scheduled && $scheduled->source === PlanChange::SOURCE_MANUAL) {
                return response()->json([
                    'ok' => false,
                    'message' => __('ui.plan_change.paid_change_waiting', [
                        'plan' => $scheduled->toPlan ? $this->planDisplayName($scheduled->toPlan) : '',
                        'date' => $this->planChanges->date($scheduled->starts_at, app()->getLocale()),
                    ]),
                ], 409);
            }

            if ($subscription && $subscription->valid() && ! $samePlan && $direction === PlanChanges::DOWN) {
                return $subscription->onTrial()
                    ? $this->moveTrialDown($user, $subscription, $planRecord, $cycle, $priceId, $paymentMethod)
                    : $this->scheduleDowngrade($user, $subscription, $fromPlan, $planRecord, $cycle, $priceId, $paymentMethod);
            }

            if ($heldUntil !== null && $direction === PlanChanges::DOWN) {
                return $this->scheduleCardStart($user, $fromPlan, $planRecord, $cycle, $priceId, $heldUntil, $paymentMethod);
            }

            // Choosing the plan already running while a lower one waits: the member keeps it.
            if ($samePlan && $scheduled && $scheduled->canBeKept() && $subscription->valid() && ! $subscription->onGracePeriod()) {
                $this->planChanges->cancel($user, 'kept');

                return response()->json([
                    'ok' => true,
                    'charged' => false,
                    'message' => __('ui.plan_change.kept_message', [
                        'plan' => $this->planDisplayName($planRecord),
                        'date' => $this->planChanges->date($scheduled->starts_at, app()->getLocale()),
                    ]),
                ]);
            }

            // Same plan while a cancellation is scheduled: undo the cancellation, charge nothing now.
            if ($subscription && $subscription->onGracePeriod() && $samePlan) {
                $subscription->resume();
                $charged = false;
            }

            if ($subscription && $subscription->valid() && $subscription->onTrial() && ($samePlan || ! $request->boolean('end_trial'))) {
                // Never end a free trial without the member saying so: the same plan
                // keeps the trial (nothing is charged), another plan asks first.
                if ($paymentMethod !== '' && $samePlan) {
                    $this->setSubscriptionPaymentMethod($user, $subscription, $paymentMethod);
                }
                $this->billingSyncService->syncIfStale($user, true);
                $trialEnds = $this->formatDateLabel($subscription->trial_ends_at?->toDateString());
                if ($samePlan) {
                    return response()->json([
                        'ok' => false,
                        'already_on_trial' => true,
                        'message' => __('ui.backend.billing_already_on_trial', ['plan' => $planRecord->name, 'date' => $trialEnds]),
                    ], 409);
                }

                return response()->json([
                    'ok' => false,
                    'requires_trial_end_confirmation' => true,
                    'message' => __('ui.backend.billing_trial_end_confirm', ['plan' => $planRecord->name, 'date' => $trialEnds]),
                ], 409);
            }

            if ($subscription && $subscription->valid() && ! $samePlan) {
                // Another plan (or a confirmed "pay now" on a trial): the difference is charged
                // today, and the plan changes only once it is paid.
                if ($paymentMethod !== '') {
                    $this->setSubscriptionPaymentMethod($user, $subscription, $paymentMethod);
                }
                $notCharged = $this->changePlanAndCharge($user, $subscription, $priceId, $couponId, $prorationDate, $charged);
                if ($notCharged !== null) {
                    return $notCharged;
                }
            } elseif ($subscription && $subscription->valid()) {
                $charged = false;
                if ($paymentMethod !== '') {
                    $this->setSubscriptionPaymentMethod($user, $subscription, $paymentMethod);
                }
            } else {
                if ($subscription) {
                    $this->retireStaleSubscription($subscription);
                }

                // A card plan booked to start later gives way to the plan bought now.
                if ($scheduled && $scheduled->source === PlanChange::SOURCE_CARD_START) {
                    $this->planChanges->cancel($user, 'replaced');
                }
                $this->createNewSubscription($user, $priceId, $paymentMethod, $couponId);
            }
        } catch (IncompletePayment $exception) {
            $this->billingSyncService->syncIfStale($user, true);
            if (! $exception->payment->requiresAction()) {
                // Declined: nothing to confirm in the browser. Say why, and what to do next.
                return $this->declined($this->declineKind($exception));
            }

            return response()->json([
                'ok' => false,
                'requires_action' => true,
                'client_secret' => $exception->payment->client_secret,
                'message' => __('ui.backend.billing_auth_required'),
            ], 402);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $firstMessage = is_array($errors['payment_method'] ?? null)
                ? (string) ($errors['payment_method'][0] ?? '')
                : '';

            return response()->json([
                'ok' => false,
                'message' => $firstMessage !== '' ? $firstMessage : __('ui.backend.billing_add_payment_method'),
            ], 422);
        } catch (CardException $exception) {
            // The bank refused the card before any payment was made (saving it, for example).
            $this->billingSyncService->syncIfStale($user, true);

            return $this->declined(CardDecline::kind($exception->getDeclineCode(), $exception->getStripeCode()));
        } catch (SubscriptionStillLiveException $exception) {
            Log::error('Checkout stopped: Stripe still charges this member for another subscription.', [
                'user_id' => $user->id,
                'plan' => $validated['plan'] ?? null,
                'stripe_subscriptions' => $exception->subscriptionIds,
            ]);
            $this->billingSyncService->syncIfStale($user, true);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_already_subscribed'),
            ], 409);
        } catch (\Throwable $exception) {
            Log::warning('Unable to update Stripe subscription.', [
                'user_id' => $user->id,
                'plan' => $validated['plan'] ?? null,
                'billing_cycle' => $validated['billing_cycle'] ?? null,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_update_subscription_failed'),
            ], 422);
        }

        $this->clearApprovedManualOverride($user);
        if ($saveCard && $paymentMethod !== '') {
            $this->savedCards->rememberQuietly($user, $paymentMethod, 'subscription');
        }
        $this->billingSyncService->syncIfStale($user, true);
        $activePlan = $this->planAccessService->resolveActivePlanForUserId((int) $user->id);

        if (! $activePlan || $activePlan->slug !== $validated['plan']) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_plan_not_active_yet'),
            ], 409);
        }

        // Critical: tag demo voices for paid history visibility immediately after upgrade.
        $this->demoHistoryImporter->syncStorageForPlan((int) $user->id, $activePlan, 200);

        // NOTE: The frontend fires a Google Ads conversion event (gtag)
        // when it receives { ok: true } from this endpoint. Do NOT return
        // ok:true unless the subscription is fully active.
        return response()->json([
            'ok' => true,
            'charged' => $charged,
            'message' => __('ui.backend.billing_subscription_updated'),
            'plan' => [
                'slug' => (string) $activePlan->slug,
                'name' => (string) $activePlan->name,
                'voice_tier' => VoiceTier::label((string) $activePlan->voice_tier),
            ],
        ]);
    }

    /**
     * Step 1 of replacing the card: a SetupIntent the page confirms with the
     * bank (3D Secure when asked). Nothing changes until the bank approves.
     */
    public function paymentMethodIntent(Request $request, \App\Services\Billing\StripeCardUpdateGateway $stripe)
    {
        if (! $this->isStripeReady()) {
            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_not_configured')], 422);
        }

        $user = $request->user();
        try {
            $intent = $stripe->createSetupIntent($stripe->ensureCustomer($user), (int) $user->id);
        } catch (\Throwable $exception) {
            Log::warning('Unable to start a card update.', ['user_id' => $user->id, 'error' => $exception->getMessage()]);

            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_update_card_failed')], 422);
        }

        return response()->json(['ok' => true, 'client_secret' => $intent['client_secret']]);
    }

    /**
     * Step 2: the bank approved the new card, so it now renews the subscription.
     * A card the bank refused never gets here, and the old card keeps renewing.
     * A member behind on payment is charged right away with the new card.
     */
    public function updatePaymentMethod(Request $request, \App\Services\Billing\StripeCardUpdateGateway $stripe)
    {
        if (! $this->isStripeReady()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_not_configured'),
            ], 422);
        }

        $user = $request->user();
        $validated = $request->validate([
            'setup_intent' => ['required', 'string', 'max:255'],
        ]);

        try {
            $customerId = $stripe->ensureCustomer($user);
            $intent = $stripe->retrieveSetupIntent((string) $validated['setup_intent']);
        } catch (\Throwable $exception) {
            Log::warning('Unable to read the card update from Stripe.', ['user_id' => $user->id, 'error' => $exception->getMessage()]);

            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_update_card_failed')], 422);
        }

        // Only this member's own, bank-approved card update.
        if ($intent['customer'] !== $customerId || $intent['purpose'] !== 'card_update' || $intent['payment_method'] === '') {
            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_update_card_failed')], 422);
        }
        if ($intent['status'] !== 'succeeded') {
            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_card_not_approved')], 422);
        }

        $paymentMethod = $intent['payment_method'];
        $subscription = $this->currentDefaultSubscription($user);
        $subscriptionId = $subscription && ! $subscription->ended() ? trim((string) $subscription->stripe_id) : '';

        try {
            $stripe->useForRenewals($customerId, $subscriptionId !== '' ? $subscriptionId : null, $paymentMethod);
        } catch (\Throwable $exception) {
            Log::warning('Unable to set the approved card for renewals.', ['user_id' => $user->id, 'error' => $exception->getMessage()]);

            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_update_card_failed')], 422);
        }

        // A lower plan booked for the renewal is charged to the new card too.
        rescue(fn () => $this->planChanges->followCard($user, $paymentMethod));
        $this->savedCards->rememberQuietly($user, $paymentMethod, 'update');
        $message = __('ui.backend.billing_payment_method_updated');

        // Behind on payment: pay now with the new card instead of waiting for a retry.
        $behind = $subscriptionId !== '' && in_array(strtolower((string) $subscription->stripe_status), ['past_due', 'unpaid', 'incomplete'], true);
        if ($behind) {
            try {
                $result = $stripe->payOpenInvoices($customerId, $subscriptionId, $paymentMethod);
                if ($result['attempted'] > 0) {
                    $message = $result['paid'] === $result['attempted']
                        ? __('ui.backend.billing_card_updated_and_paid')
                        : __('ui.backend.billing_card_updated_payment_failed');
                }
            } catch (\Throwable $exception) {
                Log::warning('Unable to pay open invoices with the updated card.', ['user_id' => $user->id, 'error' => $exception->getMessage()]);
                $message = __('ui.backend.billing_card_updated_payment_failed');
            }
        }

        $this->billingSyncService->syncIfStale($user, true);

        return response()->json(['ok' => true, 'message' => $message]);
    }

    public function cancel(Request $request, BillingLifecycleService $billingLifecycle, CancelOffers $cancelOffers)
    {
        $user = $request->user();
        // Why they are leaving, from the cancel dialog: a reason is required, the note is not.
        $answer = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', SubscriptionCancellation::REASONS)],
            'note' => ['nullable', 'string', 'max:'.SubscriptionCancellation::NOTE_MAX],
        ]);

        $subscription = $this->currentDefaultSubscription($user);
        // A renewal still unpaid in its grace days: no paid period is left to run to
        // its end, so the subscription and the plan end now, as when the grace runs out.
        if ($this->cancelEndsNow($user, $subscription)) {
            $record = $this->recordCancellation($user, $answer, true, (string) $subscription?->stripe_id);
            if (! $billingLifecycle->cancelDuringGrace($user)) {
                $record->delete();

                return response()->json([
                    'ok' => false,
                    'message' => __('ui.backend.billing_cancel_failed'),
                ], 422);
            }
            $record->update(['cancelled_at' => now(), 'ends_at' => now()]);
            // The offer to pay the renewal for less, if they saw it, is marked as declined.
            rescue(fn () => app(UnpaidRenewalOffers::class)->declined($user, (string) $subscription?->stripe_id, $record));

            return response()->json([
                'ok' => true,
                'ended' => true,
                'message' => __('ui.backend.billing_canceled_unpaid'),
            ]);
        }

        if (! $subscription || ! $subscription->valid()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_no_active_subscription'),
            ], 422);
        }

        // Already set to end (a second press, or a second tab): nothing more to do, and no
        // second reason is saved or second request sent to Stripe.
        if ($subscription->onGracePeriod()) {
            return response()->json([
                'ok' => true,
                'message' => __('ui.backend.billing_cancellation_scheduled'),
            ]);
        }

        $booked = $this->planChanges->scheduledFor($user);
        // Saved before Stripe is told, so the email knows the reason whichever way it is sent
        // (from here, or from Stripe's webhook, which can arrive first).
        $record = $this->recordCancellation($user, $answer, false, (string) $subscription->stripe_id);
        try {
            // Cancelling ends the plan at the renewal: a lower plan waiting for it is moot.
            $this->planChanges->releaseScheduleFor($subscription, 'cancelled');
            try {
                $subscription->cancel();
            } catch (\Throwable $exception) {
                // Not cancelled after all: the lower plan the member had booked is booked again.
                if ($booked && $booked->source === PlanChange::SOURCE_CARD && $booked->toPlan && ! $booked->fresh()?->isScheduled()) {
                    rescue(fn () => $this->planChanges->scheduleOnSubscription($user, $subscription, $booked->fromPlan, $booked->toPlan,
                        (string) $booked->billing_cycle, (string) $booked->stripe_price_id));
                }
                throw $exception;
            }
            $this->billingSyncService->syncIfStale($user, true);
            $subscription->refresh();
            $record->update(['cancelled_at' => now(), 'ends_at' => $subscription->ends_at]);
            // The offer they saw first, if any, is marked as declined with this cancellation.
            rescue(fn () => $cancelOffers->declined($user, (string) $subscription->stripe_id, $record));
            $this->stripeWebhookEmailService->sendCancellationScheduledForUser($user, $subscription);
        } catch (\Throwable $exception) {
            // Not cancelled: nothing to keep (a cancelled one is marked before the email).
            if ($record->cancelled_at === null) {
                $record->delete();
            }
            Log::warning('Unable to cancel Stripe subscription renewal.', [
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_cancel_failed'),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => __('ui.backend.billing_cancellation_scheduled'),
        ]);
    }

    /** The cancel dialog opened on its offer: noted, so the admin sees how many took it. */
    public function cancelOfferShown(Request $request, CancelOffers $cancelOffers, UnpaidRenewalOffers $unpaidOffers)
    {
        // The offer before the renewal, or, with the renewal unpaid, the one to pay it for less.
        rescue(fn () => $cancelOffers->shown($request->user()) ?? $unpaidOffers->shown($request->user()));

        return response()->json(['ok' => true]);
    }

    /**
     * "Keep my plan with 30% off" in the cancel dialog: the next renewal is lowered, nothing
     * is charged today and nothing is cancelled.
     */
    public function acceptCancelOffer(Request $request, CancelOffers $cancelOffers)
    {
        $user = $request->user();
        try {
            $offer = $cancelOffers->accept($user);
        } catch (\DomainException) {
            return response()->json(['ok' => false, 'gone' => true, 'message' => __('ui.backend.billing_cancel_offer_gone')], 409);
        } catch (\Throwable $exception) {
            Log::warning('Unable to put the cancel offer on the subscription.', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_cancel_offer_failed')], 422);
        }

        $locale = (string) app()->getLocale();
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);
        $currency = strtoupper((string) $offer->currency);

        return response()->json([
            'ok' => true,
            'message' => __('ui.backend.billing_cancel_offer_done', [
                'date' => $offer->applies_at ? $this->formatCarbonDate($offer->applies_at) : '',
                // Each amount kept in its own order inside an Arabic sentence.
                'pay' => "\u{2066}".$this->formatLocalizedInvoiceAmount($offer->price_cents - $offer->off_cents, $currency, $countryContext, $locale)."\u{2069}",
                'price' => "\u{2066}".$this->formatLocalizedInvoiceAmount($offer->price_cents, $currency, $countryContext, $locale)."\u{2069}",
            ]),
        ]);
    }

    /**
     * "Pay … and keep my plan" in the cancel dialog, with the renewal unpaid in its grace days:
     * the amount owed is lowered by the share and paid now with the card on file. Declined
     * again, the member is given the invoice's payment page, at the lower amount.
     */
    public function payUnpaidOffer(Request $request, UnpaidRenewalOffers $unpaidOffers)
    {
        $user = $request->user();
        try {
            $result = $unpaidOffers->pay($user);
        } catch (\DomainException) {
            return response()->json(['ok' => false, 'gone' => true, 'message' => __('ui.backend.billing_cancel_offer_gone')], 409);
        } catch (\Throwable $exception) {
            Log::warning('Unable to take the unpaid renewal offer.', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_cancel_offer_failed')], 422);
        }

        $terms = $result['terms'];
        if (! $result['paid']) {
            $payUrl = (string) ($result['invoice']->hosted_invoice_url ?? $terms['pay_url'] ?? '');

            return response()->json([
                'ok' => false,
                'declined' => true,
                'message' => __('ui.backend.billing_unpaid_offer_declined'),
                'pay_url' => str_starts_with($payUrl, 'https://') ? $payUrl : null,
            ], 402);
        }

        $locale = (string) app()->getLocale();
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);
        $currency = strtoupper((string) $terms['currency']);
        $plan = $result['offer']->plan_id ? Plan::query()->find($result['offer']->plan_id) : null;

        return response()->json([
            'ok' => true,
            'paid' => true,
            'message' => __('ui.backend.billing_unpaid_offer_done', [
                'plan' => $plan ? ($plan->getLocalizedName($locale) ?: $plan->name) : (string) $result['offer']->plan_name,
                'date' => $this->formatCarbonDate($terms['renews_at']),
                // Each amount kept in its own order inside an Arabic sentence.
                'pay' => "\u{2066}".$this->formatLocalizedInvoiceAmount((int) $terms['pay_cents'], $currency, $countryContext, $locale)."\u{2069}",
                'price' => "\u{2066}".$this->formatLocalizedInvoiceAmount((int) $terms['price_cents'], $currency, $countryContext, $locale)."\u{2069}",
            ]),
        ]);
    }

    /**
     * The cancel offer as the dialog words it: the share, the renewal's date, and the price
     * before and after, in the money the page shows everything else in. For an unpaid renewal
     * (KIND_UNPAID), the price is what is owed and the share comes off it now.
     *
     * @param  array<string, mixed>|null  $terms
     * @param  list<array{label:string, stay:string, leave:?string}>  $keeps  what staying keeps (CancelOffers::keeps)
     * @return array{kind:string, percent:int, day:string, price:string, pay:string, keeps:array}|null
     */
    private function cancelOfferForPage(?array $terms, array $countryContext, string $locale, array $keeps = [], string $kind = CancelOffer::KIND_RENEWAL): ?array
    {
        if (! $terms) {
            return null;
        }
        $currency = strtoupper((string) $terms['currency']);
        $unpaid = $kind === CancelOffer::KIND_UNPAID;

        return [
            'kind' => $kind,
            'percent' => (int) $terms['percent'],
            // The renewal's day, without the year: it sits in the comparison's narrow column.
            'day' => Carbon::parse($terms['renews_at'])->setTimezone('UTC')->locale($locale)->translatedFormat('j M'),
            'pay' => $this->formatLocalizedInvoiceAmount((int) $terms['pay_cents'], $currency, $countryContext, $locale),
            'price' => $this->formatLocalizedInvoiceAmount((int) ($unpaid ? $terms['due_cents'] : $terms['price_cents']), $currency, $countryContext, $locale),
            'keeps' => $keeps,
        ];
    }

    public function resume(Request $request)
    {
        $user = $request->user();

        $subscription = $this->currentDefaultSubscription($user);
        if (! $subscription || ! $subscription->onGracePeriod()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_no_cancellation_to_resume'),
            ], 422);
        }

        try {
            $subscription->resume();
            $this->billingSyncService->syncIfStale($user, true);
            // They kept their plan: the cancellation no longer counts (Billing → Cancellations).
            rescue(fn () => app(\App\Services\Billing\CancellationLog::class)->markResumed((string) $subscription->stripe_id), null, false);
        } catch (\Throwable $exception) {
            Log::warning('Unable to resume Stripe subscription.', [
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.billing_resume_failed'),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => __('ui.backend.billing_subscription_resumed'),
        ]);
    }

    public function sync(Request $request)
    {
        $user = $request->user();
        $this->billingSyncService->syncIfStale($user, true);
        $activePlan = $this->planAccessService->resolveActivePlanForUserId((int) $user->id);
        $this->demoHistoryImporter->syncStorageForPlan((int) $user->id, $activePlan, 200);

        return response()->json([
            'ok' => true,
            'plan' => [
                'slug' => (string) ($activePlan?->slug ?? 'free'),
                'name' => (string) ($activePlan?->name ?? 'FREE'),
                'voice_tier' => VoiceTier::label((string) ($activePlan?->voice_tier ?: 'standard')),
            ],
        ]);
    }

    public function viewInvoice(Request $request, string $invoiceId)
    {
        $invoice = $request->user()->findInvoice($invoiceId);
        abort_if(! $invoice, 404);

        $stripeInvoice = $invoice->asStripeInvoice();
        $hostedUrl = trim((string) ($stripeInvoice->hosted_invoice_url ?? ''));

        if ($hostedUrl !== '') {
            return redirect()->away($hostedUrl);
        }

        return $this->safeDownloadInvoice($request, $invoiceId);
    }

    public function downloadInvoice(Request $request, string $invoiceId)
    {
        return $this->safeDownloadInvoice($request, $invoiceId);
    }

    private function createNewSubscription(User $user, string $priceId, string $paymentMethod, ?string $couponId = null): void
    {
        $paymentMethod = trim($paymentMethod);
        $this->ensureStripeCustomer($user);

        if ($paymentMethod === '') {
            $defaultPaymentMethod = $user->defaultPaymentMethod();
            $paymentMethod = $defaultPaymentMethod?->id ?: '';
        }

        if ($paymentMethod === '') {
            throw ValidationException::withMessages([
                'payment_method' => __('ui.backend.billing_add_payment_method'),
            ]);
        }

        // Never start a second subscription while Stripe still charges for one.
        $live = $this->liveStripeSubscriptions($user, ['active', 'trialing', 'past_due', 'unpaid']);
        if ($live !== []) {
            throw new SubscriptionStillLiveException(array_map(fn ($sub) => (string) $sub->id, $live));
        }

        $builder = $user->newSubscription('default', $priceId);

        if ($couponId) {
            $builder->withCoupon($couponId);
        }

        $builder->create($paymentMethod);
    }

    /**
     * Moves the subscription to another plan and charges the difference today,
     * like this: the new plan from today, less what the unused credits of the
     * current one are worth (App\Services\Billing\UnusedCredits). The new plan
     * starts with its full credits and the billing date becomes today. Ending a
     * trial charges the new plan in full. The change is applied only if the
     * payment succeeds; a declined card leaves the subscription exactly as it was.
     * Returns null when paid, or the response to send when it was not.
     */
    private function changePlanAndCharge(User $user, BillingSubscription $subscription, string $priceId, ?string $couponId, ?int $prorationDate, bool &$charged): ?\Illuminate\Http\JsonResponse
    {
        $stripeId = (string) $subscription->stripe_id;
        $stripe = Cashier::stripe();
        $current = $stripe->subscriptions->retrieve($stripeId, []);
        // The renewal that started this period is still being charged: nothing changes yet,
        // or it would be charged on top of the new plan with nothing given back for it.
        if (! $subscription->onTrial() && $this->unusedCredits->renewalBeingCharged($current)) {
            $charged = false;

            return response()->json(['ok' => false, 'wait' => true, 'message' => __('ui.backend.billing_renewal_in_progress')], 409);
        }
        // A lower plan waiting for the renewal gives way to this one, and the schedule
        // that carried it lets the subscription go before it is changed.
        $this->planChanges->releaseScheduleOf($current, (int) $user->id, 'upgraded');
        $item = $current->items->data[0] ?? null;
        $oldPrice = (string) ($item->price->id ?? $subscription->stripe_price ?? '');
        $endTrial = $subscription->onTrial();

        // Before the update: the invoice.paid webhook can land first and lock the trial record.
        $this->trialOutcomes->followPrice($stripeId, $priceId);

        // What the unused credits of the plan being left are worth, as the order details showed it.
        $credit = $endTrial ? null : $this->upgradeCredit($user, $current, $priceId, $prorationDate);
        $payload = $this->planChangeDetails($current, $priceId, $endTrial, $prorationDate, $credit !== null) + [
            'payment_behavior' => 'pending_if_incomplete',
            'expand' => ['latest_invoice.payments'],
        ];
        $discounts = $this->planChangeDiscounts($current, $priceId, $couponId);
        if ($discounts !== null) {
            $payload['discounts'] = $discounts;
        }
        if ($credit !== null && $credit['minor'] > 0) {
            // The same request as the change itself, so the money back is on this invoice or on none.
            $payload['add_invoice_items'] = [[
                'price_data' => [
                    'currency' => $credit['currency'],
                    'product' => $this->unusedCredits->stripeProduct((string) ($item->price->product ?? '')),
                    'unit_amount' => -$credit['minor'],
                ],
                'quantity' => 1,
                // An offer on the new plan takes nothing off the money back.
                'discountable' => false,
            ]];
        }

        // Before the update too: the plan's new dates can reach the site (the webhook)
        // before this request goes on, and the new plan must then start with its full credits.
        if ($credit !== null) {
            $this->unusedCredits->mark((int) $user->id, $credit['standing']);
        }

        try {
            $updated = $stripe->subscriptions->update($stripeId, $payload);
        } catch (\Throwable $exception) {
            $this->trialOutcomes->followPrice($stripeId, $oldPrice);
            if ($credit !== null) {
                $this->unusedCredits->unmark((int) $user->id, $credit['standing']['period']);
            }
            throw $exception;
        }

        if (empty($updated->pending_update)) {
            // A move to a cheaper plan can cost nothing today: its credit pays the next renewals.
            $paid = $updated->latest_invoice->amount_paid ?? null;
            $charged = $paid === null || (int) $paid > 0;

            return null;
        }

        // Not paid yet: the subscription and its plan stay as they were.
        $this->trialOutcomes->followPrice($stripeId, $oldPrice);
        $invoice = $updated->latest_invoice ?? null;
        $intent = $this->invoicePaymentIntent($invoice);

        if ($intent && in_array((string) $intent->status, ['requires_action', 'requires_confirmation'], true)) {
            $this->trialOutcomes->followPrice($stripeId, $priceId);

            return response()->json([
                'ok' => false,
                'requires_action' => true,
                'client_secret' => (string) $intent->client_secret,
                'message' => __('ui.backend.billing_auth_required'),
            ], 402);
        }

        // Declined: void the invoice so the pending change is dropped and nothing is owed.
        $invoiceId = is_object($invoice) ? (string) ($invoice->id ?? '') : (string) $invoice;
        if ($invoiceId !== '') {
            try {
                $stripe->invoices->voidInvoice($invoiceId, []);
            } catch (\Throwable $exception) {
                Log::warning('Could not void the invoice of a declined plan change.', [
                    'user_id' => $user->id,
                    'invoice' => $invoiceId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
        // Not paid: the credits of the plan the member keeps go on as they were.
        if ($credit !== null) {
            $this->unusedCredits->unmark((int) $user->id, $credit['standing']['period']);
        }
        $this->billingSyncService->syncIfStale($user, true);
        $kind = CardDecline::ofIntent($intent);

        if ($endTrial) {
            return $this->declined($kind, __('ui.billing.decline_trial_continues', [
                'date' => $this->formatDateLabel($subscription->trial_ends_at?->toDateString()),
            ]));
        }

        $currentPlan = $this->billingSubscriptionPlan($subscription)['plan'] ?? null;

        return $this->declined($kind, __('ui.billing.decline_still_on_plan', [
            'plan' => $currentPlan ? $this->planDisplayName($currentPlan) : __('ui.billing.plan'),
        ]));
    }

    /**
     * A lower plan (or yearly to monthly) on a running card plan: nothing is charged
     * today and nothing is refunded. The member keeps their plan and its credits until
     * the renewal, and the lower plan starts there (PlanChanges). A cancellation
     * waiting for that day is undone: the plan now goes on, at the lower price.
     */
    private function scheduleDowngrade(User $user, BillingSubscription $subscription, ?Plan $fromPlan, Plan $plan, string $cycle, string $priceId, string $paymentMethod): \Illuminate\Http\JsonResponse
    {
        $resumed = false;
        if ($subscription->onGracePeriod()) {
            $subscription->resume();
            $resumed = true;
        }

        try {
            if ($paymentMethod !== '') {
                $this->setSubscriptionPaymentMethod($user, $subscription, $paymentMethod);
            }
            $change = $this->planChanges->scheduleOnSubscription($user, $subscription, $fromPlan, $plan, $cycle, $priceId, $paymentMethod);
        } catch (\Throwable $exception) {
            // Back as it was: a cancellation the member had asked for stays asked for.
            if ($resumed) {
                rescue(fn () => $subscription->cancel(), null, false);
            }
            throw $exception;
        }

        $this->bookedEmail($change);
        $this->billingSyncService->syncIfStale($user, true);
        $locale = app()->getLocale();

        return response()->json([
            'ok' => true,
            'charged' => false,
            'scheduled' => true,
            'message' => __('ui.plan_change.scheduled_message', [
                'plan' => $this->planDisplayName($plan),
                'date' => $this->planChanges->date($change->starts_at, $locale),
                'current' => $fromPlan ? $this->planDisplayName($fromPlan) : __('ui.billing.plan'),
            ]),
        ]);
    }

    /**
     * What the member is on now, for a plan change: their card plan while it runs, else
     * the plan paid by hand or given that still runs (null otherwise). Checkout and its
     * preview read it alike, so the preview never says otherwise than the charge.
     *
     * @return array{running: ?array, heldUntil: ?Carbon, fromPlan: ?Plan, fromCycle: ?string}
     */
    private function changeFrom(User $user, ?BillingSubscription $subscription): array
    {
        $running = $subscription && $subscription->valid() ? $this->billingSubscriptionPlan($subscription) : null;
        $heldUntil = $running === null ? $this->planChanges->heldUntil($user) : null;

        return [
            'running' => $running,
            'heldUntil' => $heldUntil,
            'fromPlan' => $running['plan'] ?? ($heldUntil !== null ? $this->planAccessService->resolveActivePlanForUserId((int) $user->id) : null),
            'fromCycle' => $running['cycle'] ?? ($heldUntil !== null ? $this->planChanges->currentCycle($user, $subscription) : null),
        ];
    }

    /**
     * The booking email (Stripe sends none for a schedule), with the price as the member
     * saw it on this page, after the page has answered.
     */
    private function bookedEmail(PlanChange $change): void
    {
        rescue(function () use ($change): void {
            $this->planChanges->rememberTerms($change, $this->localizedPricingService->resolveCountryContext(request()));
            app(\App\Services\Billing\PlanChangeEmails::class)->queueBooked($change);
        });
    }

    /**
     * A lower plan on a free trial: the trial moves to it right away, nothing is
     * charged and the trial ends on the same day; its first payment is the lower
     * plan's full price (a move down has no welcome offer; a standing one is its price).
     */
    private function moveTrialDown(User $user, BillingSubscription $subscription, Plan $plan, string $cycle, string $priceId, string $paymentMethod): \Illuminate\Http\JsonResponse
    {
        $resumed = false;
        if ($subscription->onGracePeriod()) {
            // A trial the member had cancelled goes on, on the lower plan.
            $subscription->resume();
            $resumed = true;
        }

        try {
            if ($paymentMethod !== '') {
                $this->setSubscriptionPaymentMethod($user, $subscription, $paymentMethod);
            }

            $stripe = Cashier::stripe();
            $stripeId = (string) $subscription->stripe_id;
            $current = $stripe->subscriptions->retrieve($stripeId, []);
            $this->planChanges->releaseScheduleOf($current, (int) $user->id, 'trial_moved');
            $item = $current->items->data[0] ?? null;
            $oldPrice = (string) ($item->price->id ?? $subscription->stripe_price ?? '');

            // Before the update, as for any plan change on a trial (the webhook can land first).
            $this->trialOutcomes->followPrice($stripeId, $priceId);
            try {
                $stripe->subscriptions->update($stripeId, [
                    'items' => [array_filter(['id' => (string) ($item->id ?? ''), 'price' => $priceId])],
                    'proration_behavior' => 'none',
                    // A move down pays the lower plan's full price: no welcome offer, neither
                    // the higher plan's nor the lower one's. A standing offer on the lower
                    // plan is its price, and comes with it.
                    'discounts' => ($standing = $plan->standingCouponId($cycle)) !== null ? [['coupon' => $standing]] : '',
                ]);
            } catch (\Throwable $exception) {
                $this->trialOutcomes->followPrice($stripeId, $oldPrice);
                throw $exception;
            }
        } catch (\Throwable $exception) {
            // Back as it was: a cancellation the member had asked for stays asked for.
            if ($resumed) {
                rescue(fn () => $subscription->cancel(), null, false);
            }
            throw $exception;
        }

        $this->billingSyncService->syncIfStale($user, true);

        return response()->json([
            'ok' => true,
            'charged' => false,
            'trial_moved' => true,
            'message' => __('ui.plan_change.trial_moved_message', [
                'plan' => $this->planDisplayName($plan),
                'date' => $this->formatDateLabel($subscription->trial_ends_at?->toDateString()) ?? '',
            ]),
        ]);
    }

    /**
     * A member on a plan paid by hand or given by the team chose a lower plan by card:
     * it starts the day the current plan ends, and the card is charged then. The card
     * is kept on the account for that day.
     */
    private function scheduleCardStart(User $user, ?Plan $fromPlan, Plan $plan, string $cycle, string $priceId, Carbon $startsAt, string $paymentMethod): \Illuminate\Http\JsonResponse
    {
        $this->ensureStripeCustomer($user);
        if ($paymentMethod !== '') {
            // Saved for the day it is charged, also when the member left "save card" off.
            $user->addPaymentMethod($paymentMethod);
        } else {
            $paymentMethod = (string) ($user->defaultPaymentMethod()?->id ?? '');
        }
        if ($paymentMethod === '') {
            throw ValidationException::withMessages(['payment_method' => __('ui.backend.billing_add_payment_method')]);
        }

        $this->bookedEmail($this->planChanges->scheduleCardStart($user, $fromPlan, $plan, $cycle, $priceId, $startsAt, $paymentMethod));
        $locale = app()->getLocale();

        return response()->json([
            'ok' => true,
            'charged' => false,
            'scheduled' => true,
            'message' => __('ui.plan_change.card_start_message', [
                'plan' => $this->planDisplayName($plan),
                'date' => $this->planChanges->date($startsAt, $locale),
                'current' => $fromPlan ? $this->planDisplayName($fromPlan) : __('ui.billing.plan'),
            ]),
        ]);
    }

    /**
     * A card the bank refused: nothing was charged. The member reads why and
     * what to do in their language; the kind (CardDecline) lets the page offer
     * the next step, such as another way to pay or a smaller amount.
     */
    private function declined(string $kind, ?string $after = null): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'ok' => false,
            'decline' => $kind,
            'message' => trim(__('ui.billing.decline_'.$kind).' '.(string) $after),
        ], 422);
    }

    /**
     * Why the bank refused a new subscription's first payment. When Cashier's
     * own confirmation of the payment fails, it keeps the payment as it was
     * before, without the bank's answer: then Stripe is asked for it.
     */
    private function declineKind(IncompletePayment $exception): string
    {
        $intent = $exception->payment->asStripePaymentIntent();
        if (empty($intent->last_payment_error)) {
            try {
                $intent = $exception->payment->asStripePaymentIntent(['latest_charge']);
            } catch (\Throwable $error) {
                Log::warning('Could not look up why a card was declined.', ['error' => $error->getMessage()]);
            }
        }

        return CardDecline::ofIntent($intent);
    }

    /**
     * The subscription change itself, shared by the order details and the payment
     * so both work out the same amount.
     *
     * $byCredits: the money back is worked out by the site from the credits not
     * used and sent as a line of its own, so Stripe gives nothing back for the
     * time left. Without it (a plan with no credits of its own, or before the
     * migration ran) Stripe gives back the time left, as it always did.
     *
     * @return array<string, mixed>
     */
    private function planChangeDetails(object $current, string $priceId, bool $endTrial, ?int $prorationDate, bool $byCredits = false): array
    {
        $item = $current->items->data[0] ?? null;
        $details = [
            'items' => [array_filter(['id' => (string) ($item->id ?? ''), 'price' => $priceId])],
            'proration_behavior' => 'always_invoice',
            'cancel_at_period_end' => false,
        ];

        if ($endTrial) {
            $details['trial_end'] = 'now';

            return $details;
        }

        $details['billing_cycle_anchor'] = 'now';
        if ($byCredits) {
            $details['proration_behavior'] = 'none';

            return $details;
        }

        // Only a recent moment inside this billing period; otherwise Stripe uses now.
        $periodStart = (int) ($item->current_period_start ?? $current->current_period_start ?? 0);
        if ($prorationDate !== null && $prorationDate <= time() && $prorationDate >= time() - 3600 && $prorationDate >= $periodStart) {
            $details['proration_date'] = $prorationDate;
        }

        return $details;
    }

    /**
     * What Stripe is asked to preview for a move to another plan: the change the
     * payment makes (planChangeDetails()), with the money back for unused credits
     * and the new plan's offer, as changePlanAndCharge() sends them.
     *
     * @param  array{minor:int, currency:string}|null  $credit
     * @return array<string, mixed>
     */
    private function planChangePreviewParams(User $user, object $current, string $priceId, ?int $prorationDate, ?array $credit, ?string $couponId): array
    {
        $params = [
            'customer' => (string) $user->stripe_id,
            'subscription' => (string) ($current->id ?? ''),
            'subscription_details' => $this->planChangeDetails($current, $priceId, false, $prorationDate, $credit !== null),
        ];
        if ($credit !== null && $credit['minor'] > 0) {
            $params['invoice_items'] = [[
                'amount' => -$credit['minor'],
                'currency' => $credit['currency'],
                'description' => UnusedCredits::STRIPE_PRODUCT_NAME,
                // An offer on the new plan takes nothing off the money back.
                'discountable' => false,
            ]];
        }
        $discounts = $this->planChangeDiscounts($current, $priceId, $couponId);
        if ($discounts !== null) {
            $params['discounts'] = $discounts;
        }

        return $params;
    }

    /**
     * The discounts a move to another plan leaves on the subscription, as Stripe is sent
     * them. With the new plan's offer: that coupon, in place of what was there. On a move
     * to yearly billing: nothing of a plan's own offer, since an offer is for monthly
     * billing and a standing one (kept for as long as the member stays subscribed) would
     * otherwise come off every yearly payment too; any other discount stays. Null: the
     * subscription's discounts are left as they are.
     *
     * @return list<array<string, string>>|string|null
     */
    private function planChangeDiscounts(object $current, string $priceId, ?string $couponId): array|string|null
    {
        if ($couponId) {
            return [['coupon' => $couponId]];
        }
        if (empty($current->discounts) || ! Plan::query()->where('stripe_price_yearly', $priceId)->exists()) {
            return null;
        }

        $held = Cashier::stripe()->subscriptions->retrieve((string) $current->id, ['expand' => ['discounts']]);
        $keep = [];
        $dropped = false;
        foreach ($held->discounts ?? [] as $discount) {
            $coupon = is_object($discount) ? ($discount->source->coupon ?? $discount->coupon ?? null) : null;
            $coupon = is_object($coupon) ? (string) ($coupon->id ?? '') : (string) $coupon;
            if ($coupon !== '' && (preg_match('/^listen_[a-z0-9_]+_discount_\d+/', $coupon) === 1
                || Plan::query()->where('stripe_coupon_id', $coupon)->exists())) {
                $dropped = true;

                continue;
            }
            if (is_object($discount) && (string) ($discount->id ?? '') !== '') {
                $keep[] = ['discount' => (string) $discount->id];
            }
        }

        return $dropped ? ($keep !== [] ? $keep : '') : null;
    }

    /**
     * What the member gets back for the credits they have not used on the plan
     * they leave, or null when the move is not counted in credits (a plan with
     * no credits of its own, or before the migration ran).
     *
     * The order details work it out and keep it for an hour under the moment
     * they were shown ($quotedAt, sent back with the payment), so the card is
     * charged what the member saw. Credits used after that count on the new
     * plan (the period is marked at the standing the price was worked out at).
     *
     * @return array{minor:int, currency:string, standing:array{period:string, used:int, allowance:int, unused:int, months_left:int, months_total:int}}|null
     */
    private function upgradeCredit(User $user, object $current, string $priceId, ?int $quotedAt, bool $remember = false): ?array
    {
        $standing = $this->unusedCredits->standing((int) $user->id);
        if ($standing === null) {
            return null;
        }

        $key = 'upgrade_credit:'.$user->id.':'.sha1((string) ($current->id ?? '').'|'.$priceId.'|'.(int) $quotedAt);
        if (! $remember && $quotedAt !== null && $quotedAt <= time() && $quotedAt >= time() - 3600) {
            $quoted = Cache::get($key);
            // Still the same period, and no credits given back since (a refund lowers what was used).
            if (is_array($quoted) && ($quoted['standing']['period'] ?? null) === $standing['period']
                && (int) ($quoted['standing']['used'] ?? PHP_INT_MAX) <= $standing['used']) {
                return $quoted;
            }
        }

        $paid = $this->unusedCredits->paidOnCard($current);
        $credit = [
            'minor' => $paid !== null ? UnusedCredits::worth($paid['minor'], $standing) : 0,
            'currency' => (string) ($paid['currency'] ?? strtolower((string) ($current->currency ?? 'usd'))),
            'standing' => $standing,
        ];
        if ($remember && $quotedAt !== null) {
            Cache::put($key, $credit, now()->addHour());
        }

        return $credit;
    }

    /**
     * What moving to another plan costs today, shown before the member pays: the
     * new plan, what the unused credits of the current one are worth, and the total.
     */
    public function planChangePreview(Request $request)
    {
        if (! $this->isStripeReady()) {
            return response()->json(['ok' => false, 'message' => __('ui.backend.billing_not_configured')], 422);
        }

        $user = $request->user();
        $validated = $request->validate([
            'plan' => ['required', 'string', 'max:50'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $plan = Plan::query()->subscriptionPlans()
            ->where('slug', $validated['plan'])
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->first();
        $cycle = (string) $validated['billing_cycle'];
        $priceId = $plan ? $this->resolveStripePriceId((string) $plan->slug, $cycle) : '';
        $subscription = $this->currentDefaultSubscription($user);

        // A lower plan costs nothing today: it starts at the renewal (or moves a trial, or
        // follows a plan paid by hand), and the page says when and what it costs then.
        if ($plan && $priceId !== '') {
            $scheduledPreview = $this->scheduledChangePreview($request, $user, $subscription, $plan, $cycle);
            if ($scheduledPreview !== null) {
                return response()->json($scheduledPreview);
            }
        }

        // Only a paid plan changes with a credit; anything else pays the plan's price as shown.
        if ($priceId === '' || ! $subscription || ! $subscription->valid() || $subscription->onTrial()
            || trim((string) $user->stripe_id) === ''
            || $this->isOnPlan($subscription, $priceId, (string) $plan->slug, $cycle)) {
            return response()->json(['ok' => true, 'change' => false]);
        }

        $countryContext = $this->localizedPricingService->resolveCountryContext($request);
        $locale = app()->getLocale();
        $prorationDate = time();

        try {
            $stripe = Cashier::stripe();
            $current = $stripe->subscriptions->retrieve((string) $subscription->stripe_id, []);
            if (! $subscription->onTrial() && $this->unusedCredits->renewalBeingCharged($current)) {
                return response()->json(['ok' => false, 'change' => true, 'wait' => true, 'message' => __('ui.backend.billing_renewal_in_progress')], 409);
            }
            $credit = $this->upgradeCredit($user, $current, $priceId, $prorationDate, true);
            $invoice = $stripe->invoices->createPreview($this->planChangePreviewParams(
                $user, $current, $priceId, $prorationDate, $credit, $this->resolveCheckoutCouponId($plan, $cycle)
            ));
        } catch (\Throwable $exception) {
            Log::warning('Unable to preview a plan change.', [
                'user_id' => $user->id,
                'plan' => $plan->slug,
                'billing_cycle' => $cycle,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['ok' => false, 'change' => true], 422);
        }

        $currency = strtoupper((string) ($invoice->currency ?? 'usd'));
        $money = fn (int $cents): string => $this->formatLocalizedInvoiceAmount(abs($cents), $currency, $countryContext, $locale);

        // Counted in credits (UnusedCredits) or, without them, in the time left.
        $byCredits = $credit !== null;
        $charge = 0;
        $credit = 0;
        $renews = 0;
        foreach ($invoice->lines->data ?? [] as $line) {
            $amount = (int) ($line->amount ?? 0);
            if ($amount >= 0) {
                $charge += $amount;
                $renews = max($renews, (int) ($line->period->end ?? 0));
            } else {
                $credit += $amount;
            }
        }
        $discount = 0;
        foreach ($invoice->total_discount_amounts ?? [] as $row) {
            $discount += (int) ($row->amount ?? 0);
        }
        $total = (int) ($invoice->total ?? ($charge + $credit - $discount));
        $due = max(0, (int) ($invoice->amount_due ?? $total));
        $balanceUsed = $total > 0 ? max(0, $total - $due) : 0;

        $currentPlan = $this->billingSubscriptionPlan($subscription)['plan'] ?? null;
        $currentName = $currentPlan ? $this->planDisplayName($currentPlan) : __('ui.billing.plan');
        $cycleName = $cycle === 'yearly' ? __('ui.billing.order_yearly') : __('ui.billing.order_monthly');

        $lines = [[
            'kind' => 'plan',
            'label' => __('ui.billing.order_plan_line', ['plan' => $this->planDisplayName($plan), 'cycle' => $cycleName]),
            'amount' => $money($charge),
        ]];
        if ($credit < 0) {
            $lines[] = ['kind' => 'credit', 'label' => __($byCredits ? 'ui.billing.order_unused_credits_line' : 'ui.billing.order_credit_line', ['plan' => $currentName]), 'amount' => $money($credit)];
        }
        if ($discount > 0) {
            $lines[] = ['kind' => 'credit', 'label' => __('ui.billing.order_discount_line'), 'amount' => $money($discount)];
        }
        if ($balanceUsed > 0) {
            $lines[] = ['kind' => 'credit', 'label' => __('ui.billing.order_balance_line'), 'amount' => $money($balanceUsed)];
        }

        $shown = $money($due);

        return response()->json([
            'ok' => true,
            'change' => true,
            'proration_date' => $prorationDate,
            'lines' => $lines,
            // What happens to the credits: the new plan starts full, or (counted in time) carries them on.
            'note' => __($byCredits ? 'ui.billing.order_full_credits_note' : 'ui.billing.order_usage_note'),
            'total' => $shown,
            'total_cents' => $due,
            // The currency the difference is charged in (what the phone wallet's sheet shows).
            'currency' => $currency,
            'credit_left' => $total < 0 ? $money($total) : null,
            'renews_on' => $renews > 0 ? $this->formatCarbonDate(Carbon::createFromTimestamp($renews)) : null,
        ]);
    }

    /**
     * The order details of a move to a lower plan, or null when the move is not one
     * (an upgrade, a new plan, the same plan): nothing is due today, and the lower
     * plan starts at the renewal, on a trial at once, or when a plan paid by hand ends.
     *
     * @return array<string, mixed>|null
     */
    private function scheduledChangePreview(Request $request, User $user, ?BillingSubscription $subscription, Plan $plan, string $cycle): ?array
    {
        ['running' => $running, 'heldUntil' => $heldUntil, 'fromPlan' => $fromPlan, 'fromCycle' => $fromCycle] = $this->changeFrom($user, $subscription);
        if ($running === null && $heldUntil === null) {
            return null;
        }
        if (PlanChanges::direction($fromPlan, $fromCycle, $plan, $cycle) !== PlanChanges::DOWN) {
            return null;
        }

        $locale = app()->getLocale();
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);
        $name = $this->planDisplayName($plan);
        $current = $fromPlan ? $this->planDisplayName($fromPlan) : __('ui.billing.plan');
        $terms = $this->planChanges->terms($plan, $cycle, $countryContext, $locale);

        if ($running !== null && $subscription->onTrial()) {
            $date = $this->formatDateLabel($subscription->trial_ends_at?->toDateString()) ?? '';
            $kind = 'trial';
            $note = __('ui.plan_change.preview_trial', ['plan' => $name, 'date' => $date, 'terms' => $terms]);
            $button = __('ui.plan_change.button_trial', ['plan' => $name]);
        } elseif ($running !== null) {
            $live = Cashier::stripe()->subscriptions->retrieve((string) $subscription->stripe_id, []);
            $endsAt = (int) ($live->items->data[0]->current_period_end ?? $live->current_period_end ?? 0);
            $date = $endsAt > 0 ? $this->planChanges->date(Carbon::createFromTimestamp($endsAt), $locale) : '';
            $kind = 'renewal';
            $note = __('ui.plan_change.preview_renewal', ['current' => $current, 'plan' => $name, 'date' => $date, 'terms' => $terms]);
            $button = __('ui.plan_change.button_switch', ['date' => $date]);
        } else {
            $date = $this->planChanges->date($heldUntil, $locale);
            $kind = 'plan_end';
            $note = __('ui.plan_change.preview_plan_end', ['current' => $current, 'plan' => $name, 'date' => $date, 'terms' => $terms]);
            $button = __('ui.plan_change.button_switch', ['date' => $date]);
        }

        return [
            'ok' => true,
            'change' => true,
            'scheduled' => true,
            'kind' => $kind,
            'starts_on' => $date,
            'total' => $this->formatLocalizedInvoiceAmount(0, 'USD', $countryContext, $locale),
            'total_cents' => 0,
            'lines' => [],
            'note' => $note,
            'button' => $button,
        ];
    }

    private function planDisplayName(Plan $plan): string
    {
        return $plan->getLocalizedName() ?: (string) $plan->name;
    }

    private function invoicePaymentIntent(mixed $invoice): ?object
    {
        if (! is_object($invoice)) {
            return null;
        }

        $payments = $invoice->payments->data ?? [];
        $last = is_array($payments) && $payments !== [] ? end($payments) : null;
        $intentId = $last->payment->payment_intent ?? null;
        if (is_object($intentId)) {
            return $intentId;
        }
        if (! is_string($intentId) || $intentId === '') {
            return null;
        }

        try {
            return Cashier::stripe()->paymentIntents->retrieve($intentId, []);
        } catch (\Throwable) {
            return null;
        }
    }

    private function setSubscriptionPaymentMethod(User $user, BillingSubscription $subscription, string $paymentMethod): void
    {
        $paymentMethod = trim($paymentMethod);
        if ($paymentMethod === '') {
            return;
        }

        $this->assertCardPaymentMethod($paymentMethod);
        $user->updateDefaultPaymentMethod($paymentMethod);
        $stripeSubscriptionId = trim((string) $subscription->stripe_id);
        if ($stripeSubscriptionId === '') {
            return;
        }

        Cashier::stripe()->subscriptions->update($stripeSubscriptionId, [
            'default_payment_method' => $paymentMethod,
        ]);
        // A lower plan booked for the renewal is charged to this card too.
        rescue(fn () => $this->planChanges->followCard($user, $paymentMethod));
    }

    private function currentDefaultSubscription(User $user): ?BillingSubscription
    {
        return BillingSubscription::query()
            ->where('user_id', $user->id)
            ->where('type', 'default')
            ->latest('id')
            ->first();
    }

    /**
     * Whether the card subscription is still behind on payment, as our copy of it
     * says: Stripe goes on retrying the card, and paying the open invoice keeps
     * the plan. Not once it has ended (Stripe's own retries can end it first).
     */
    private function renewalStillOwed(?BillingSubscription $subscription): bool
    {
        return $subscription !== null && ! $subscription->ended()
            && in_array(strtolower((string) $subscription->stripe_status), ['past_due', 'unpaid'], true);
    }

    /**
     * The cancellation and the reason the member gave in the dialog (Billing → Cancellations).
     * Marked cancelled once Stripe has it.
     *
     * @param  array{reason?: string|null, note?: string|null}  $answer
     */
    private function recordCancellation(User $user, array $answer, bool $endsNow, string $stripeSubscriptionId = ''): SubscriptionCancellation
    {
        $plan = Subscription::query()->with('plan')->where('user_id', $user->id)->latest('id')->first()?->plan;
        $note = trim((string) ($answer['note'] ?? ''));

        return SubscriptionCancellation::create([
            'user_id' => $user->id,
            'plan_id' => $plan?->id,
            'plan_name' => $plan?->name,
            // Stripe tells the same cancellation a moment later; this keeps it counted once.
            'stripe_subscription_id' => $stripeSubscriptionId !== '' ? $stripeSubscriptionId : null,
            'source' => SubscriptionCancellation::SOURCE_SITE,
            'reason' => ($answer['reason'] ?? null) ?: null,
            'note' => $note !== '' ? $note : null,
            'locale' => app()->getLocale(),
            'ended_now' => $endsNow,
        ]);
    }

    /**
     * Whether cancelling ends the plan now: a failed renewal's grace days keep it
     * on while Stripe still has the renewal unpaid, so it has no paid period left.
     */
    private function cancelEndsNow(User $user, ?BillingSubscription $subscription): bool
    {
        return RenewalGrace::keeps(Subscription::query()->where('user_id', $user->id)->latest('id')->with('plan')->first())
            && $this->renewalStillOwed($subscription);
    }

    /**
     * The member's subscription Stripe still runs, saved to our copy, when ours
     * has none. One that charges now wins over one that is behind on payment.
     */
    private function liveSubscriptionInStripe(User $user): ?BillingSubscription
    {
        $live = collect($this->liveStripeSubscriptions($user, ['active', 'trialing', 'past_due', 'unpaid']))
            ->sortBy(fn ($sub) => in_array((string) $sub->status, ['active', 'trialing'], true) ? 0 : 1)
            ->first();
        if (! $live) {
            return null;
        }

        $this->billingSyncService->persistBillingSubscription($user, $live);

        return BillingSubscription::query()->where('stripe_id', (string) $live->id)->first();
    }

    /**
     * The member's Stripe subscriptions in these statuses, newest first.
     *
     * @param  list<string>  $statuses
     * @return list<object>
     */
    private function liveStripeSubscriptions(User $user, array $statuses): array
    {
        $customerId = trim((string) $user->stripe_id);
        if ($customerId === '') {
            return [];
        }

        $list = Cashier::stripe()->subscriptions->all(['customer' => $customerId, 'status' => 'all', 'limit' => 20]);

        return collect(isset($list->data) ? $list->data : [])
            ->filter(fn ($sub) => in_array((string) ($sub->status ?? ''), $statuses, true))
            ->sortByDesc(fn ($sub) => (int) ($sub->created ?? 0))
            ->values()
            ->all();
    }

    /**
     * Whether the subscription already is this plan and cycle, at today's price
     * or at an older price the member kept.
     */
    private function isOnPlan(BillingSubscription $subscription, string $priceId, string $planSlug, string $cycle): bool
    {
        if ($subscription->hasPrice($priceId)) {
            return true;
        }

        $current = $this->billingSubscriptionPlan($subscription);

        return $current !== null && (string) $current['plan']->slug === $planSlug && $current['cycle'] === $cycle;
    }

    private function retireStaleSubscription(BillingSubscription $subscription): void
    {
        $stripeId = trim((string) $subscription->stripe_id);
        $stripeStatus = strtolower((string) $subscription->stripe_status);

        // Stripe decides, not our copy: a subscription we marked canceled can still be charging.
        if ($stripeId !== '') {
            try {
                $stripeStatus = strtolower((string) (Cashier::stripe()->subscriptions->retrieve($stripeId, [])->status ?? $stripeStatus));
            } catch (\Throwable) {
                // Stripe could not be read: keep our copy's status.
            }
        }

        if ($stripeId !== '' && ! in_array($stripeStatus, ['canceled', 'incomplete_expired'], true)) {
            try {
                // Replaced by the plan bought now: not a cancellation.
                \App\Services\Billing\CancellationLog::siteEnds($stripeId);
                Cashier::stripe()->subscriptions->cancel($stripeId, []);
            } catch (ApiErrorException $exception) {
                Log::warning('Unable to cancel stale Stripe subscription before recreate.', [
                    'subscription_id' => $subscription->id,
                    'stripe_subscription_id' => $stripeId,
                    'error' => $exception->getMessage(),
                ]);
            } catch (\Throwable $exception) {
                Log::warning('Unexpected error while retiring stale Stripe subscription.', [
                    'subscription_id' => $subscription->id,
                    'stripe_subscription_id' => $stripeId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($stripeId !== '') {
            $this->voidOpenInvoices($stripeId);
        }

        $subscription->items()->delete();
        $subscription->delete();
    }

    /**
     * Canceling only pauses collection on open invoices; void them so an old
     * invoice can never be paid on top of the new subscription.
     */
    private function voidOpenInvoices(string $stripeSubscriptionId): void
    {
        try {
            $open = Cashier::stripe()->invoices->all(['subscription' => $stripeSubscriptionId, 'status' => 'open', 'limit' => 20]);
            foreach ($open->data ?? [] as $invoice) {
                Cashier::stripe()->invoices->voidInvoice((string) $invoice->id, []);
            }
        } catch (\Throwable $exception) {
            Log::warning('Unable to void open invoices of a replaced subscription.', [
                'stripe_subscription_id' => $stripeSubscriptionId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function ensureStripeCustomer(User $user): void
    {
        if ($user->hasStripeId()) {
            return;
        }

        $user->createAsStripeCustomer();
        $user->refresh();
    }

    private function assertCardPaymentMethod(string $paymentMethodId): void
    {
        $paymentMethodId = trim($paymentMethodId);
        if ($paymentMethodId === '') {
            return;
        }

        try {
            $paymentMethod = Cashier::stripe()->paymentMethods->retrieve($paymentMethodId, []);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'payment_method' => __('ui.backend.billing_invalid_payment_method'),
            ]);
        }

        $type = strtolower((string) ($paymentMethod->type ?? ''));
        if ($type !== 'card') {
            throw ValidationException::withMessages([
                'payment_method' => __('ui.backend.billing_only_cards_supported'),
            ]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    /** @param  list<string>  $withoutOffer  plans shown at their full price (PlanChanges::plansWithoutOffer) */
    private function resolveCheckoutPlans(bool $stripeReady, array $countryContext, array $withoutOffer = []): array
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
                $monthlyPriceId = $this->resolveStripePriceId($slug, 'monthly');
                $yearlyPriceId = $this->resolveStripePriceId($slug, 'yearly');
                return $monthlyPriceId !== '' || $yearlyPriceId !== '';
            })
            ->map(function (Plan $plan) use ($stripeReady, $countryContext, $locale, $withoutOffer) {
                if (in_array((string) $plan->slug, $withoutOffer, true)) {
                    $plan = $plan->withoutOffer();
                }
                $slug = (string) $plan->slug;
                $yearlyDiscountPercent = SiteSetting::yearlyDiscountPercent();

                $monthlyPriceId = $this->resolveStripePriceId($slug, 'monthly');
                $yearlyPriceId = $this->resolveStripePriceId($slug, 'yearly');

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
     * The plan's offer coupon, for monthly billing only: a yearly plan keeps its
     * usual yearly saving and gets no offer on top.
     */
    private function resolveCheckoutCouponId(Plan $plan, string $billingCycle): ?string
    {
        if (! $plan->hasActiveDiscount() || strtolower(trim($billingCycle)) === 'yearly') {
            return null;
        }

        $couponId = trim((string) $plan->stripe_coupon_id);

        return $couponId !== '' ? $couponId : null;
    }

    /** @var array<string, ?array> This request's Stripe prices (fetchStripePrice). */
    private array $priceMeta = [];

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

    /**
     * The card invoices, and a summary of the last one paid.
     *
     * @return array{rows: array<int, array<string, string>>, last_paid: ?array<string, string>}
     */
    private function loadInvoices(User $user, bool $stripeReady, array $countryContext = [], string $locale = 'en'): array
    {
        if (! $stripeReady || ! $user->hasStripeId()) {
            return ['rows' => [], 'last_paid' => null];
        }

        try {
            $lastPaid = null;
            // Paid and unpaid ones: an open invoice is what a past-due member has to pay.
            $rows = collect($user->invoices(true))->map(function ($invoice) use ($countryContext, $locale, &$lastPaid) {
                $stripeInvoice = $invoice->asStripeInvoice();
                $status = strtolower((string) ($stripeInvoice->status ?? 'paid'));
                if ($status === 'draft') {
                    return null;
                }
                $currency = strtoupper((string) ($stripeInvoice->currency ?? 'USD'));
                $totalCents = (int) ($stripeInvoice->total ?? 0);
                $invoiceDate = $invoice->date();

                // Invoices come newest first: the first paid one is the last payment.
                if ($lastPaid === null && $status === 'paid' && (int) ($stripeInvoice->amount_paid ?? 0) > 0) {
                    $paidAt = (int) ($stripeInvoice->status_transitions->paid_at ?? 0);
                    $lastPaid = [
                        'amount' => $this->formatChargedAmount((int) $stripeInvoice->amount_paid, $currency, $countryContext, $locale),
                        'date' => $paidAt > 0 ? $this->formatCarbonDate(Carbon::createFromTimestamp($paidAt)) : ($invoiceDate ? $this->formatCarbonDate($invoiceDate) : ''),
                        'method' => __('ui.manage_subscription.paid_by_card'),
                        'discount' => $this->discountLabel($stripeInvoice, $currency),
                    ];
                }

                return [
                    'id' => (string) $invoice->id,
                    'date' => $invoiceDate ? $this->formatCarbonDate($invoiceDate) : '-',
                    'status' => strtoupper($status),
                    'total' => $this->formatChargedAmount($totalCents, $currency, $countryContext, $locale),
                    'purpose' => $this->resolveInvoicePurposeLabel($stripeInvoice, $locale),
                    'pay_url' => $status === 'open' ? (string) ($stripeInvoice->hosted_invoice_url ?? '') : '',
                ];
            })->filter()->values()->all();

            return ['rows' => $rows, 'last_paid' => $lastPaid];
        } catch (\Throwable $exception) {
            Log::warning('Unable to load Stripe invoices for manage subscription page.', [
                'user_id' => $user->id,
                'stripe_id' => $user->stripe_id,
                'error' => $exception->getMessage(),
            ]);

            return ['rows' => [], 'last_paid' => null];
        }
    }

    private function loadDefaultPaymentMethod(User $user, bool $stripeReady, ?BillingSubscription $subscription = null): mixed
    {
        if (! $stripeReady || ! $user->hasStripeId()) {
            return null;
        }

        try {
            // The card renewals use: the subscription's own card wins over the customer's.
            if ($subscription && trim((string) $subscription->stripe_id) !== '') {
                $stripeSubscription = Cashier::stripe()->subscriptions->retrieve((string) $subscription->stripe_id, ['expand' => ['default_payment_method']]);
                $own = $stripeSubscription->default_payment_method ?? null;
                if (is_object($own) && isset($own->card)) {
                    return $own;
                }
            }

            return $user->defaultPaymentMethod();
        } catch (\Throwable $exception) {
            Log::warning('Unable to load default Stripe payment method.', [
                'user_id' => $user->id,
                'stripe_id' => $user->stripe_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array{total:string,currency:string,date:?string}|null
     */
    private function resolveUpcomingCharge(?BillingSubscription $subscription, array $countryContext = [], string $locale = 'en', ?PlanChange $scheduled = null): ?array
    {
        if (! $subscription || ! $subscription->valid()) {
            return null;
        }

        try {
            if ($scheduled && $scheduled->source === PlanChange::SOURCE_CARD && $scheduled->stripe_schedule_id
                && trim((string) $subscription->user?->stripe_id) !== '') {
                // The renewal the schedule will charge: the lower plan, at its full price.
                $stripeInvoice = Cashier::stripe()->invoices->createPreview([
                    'customer' => (string) $subscription->user->stripe_id,
                    'schedule' => (string) $scheduled->stripe_schedule_id,
                ]);
            } else {
                $upcoming = $subscription->upcomingInvoice();
                if (! $upcoming) {
                    return null;
                }

                $stripeInvoice = $upcoming->asStripeInvoice();
            }
            $periodEndTs = (int) ($stripeInvoice->period_end ?? 0);
            $currency = strtoupper((string) ($stripeInvoice->currency ?? 'USD'));
            $totalCents = (int) ($stripeInvoice->total ?? 0);

            return [
                'total' => $this->formatLocalizedInvoiceAmount($totalCents, $currency, $countryContext, $locale),
                'discount' => $this->discountLabel($stripeInvoice, $currency),
                'currency' => $currency,
                'date' => $periodEndTs > 0 ? $this->formatCarbonDate(Carbon::createFromTimestamp($periodEndTs)) : null,
            ];
        } catch (\Throwable $exception) {
            Log::warning('Unable to load upcoming invoice for manage subscription page.', [
                'subscription_id' => $subscription->id,
                'stripe_subscription_id' => $subscription->stripe_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function subscriptionStatusLabel(?BillingSubscription $subscription, bool $hasStripeCustomer = true): string
    {
        if (! $subscription) {
            return 'No subscription';
        }

        if ($subscription->ended()) {
            return 'No subscription';
        }

        if ($subscription->onGracePeriod()) {
            return 'Cancellation scheduled';
        }

        if (! $hasStripeCustomer && ! $subscription->valid()) {
            return 'No subscription';
        }

        return match (strtolower((string) $subscription->stripe_status)) {
            'active' => 'Active',
            'trialing' => 'Trialing',
            'past_due' => 'Past due',
            'incomplete' => 'Incomplete payment',
            'incomplete_expired' => 'Incomplete expired',
            'canceled' => 'Canceled',
            'unpaid' => 'Unpaid',
            default => ucfirst((string) $subscription->stripe_status),
        };
    }

    private function isStripeReady(): bool
    {
        return trim((string) config('services.stripe.key', '')) !== ''
            && trim((string) config('services.stripe.secret', '')) !== '';
    }

    private function safeDownloadInvoice(Request $request, string $invoiceId)
    {
        try {
            return $request->user()->downloadInvoice($invoiceId, [
                'vendor' => config('app.name', 'Listen'),
                'product' => __('ui.manage_subscription.invoice_product'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Unable to render PDF invoice locally, redirecting to Stripe hosted invoice when possible.', [
                'user_id' => $request->user()->id,
                'invoice_id' => $invoiceId,
                'error' => $exception->getMessage(),
            ]);

            $invoice = $request->user()->findInvoice($invoiceId);
            $hostedUrl = trim((string) ($invoice?->asStripeInvoice()->hosted_invoice_url ?? ''));

            if ($hostedUrl !== '') {
                return redirect()->away($hostedUrl);
            }

            abort(422, __('ui.manage_subscription.invoice_download_failed'));
        }
    }

    private function formatDateLabel(?string $date): ?string
    {
        $date = trim((string) $date);
        if ($date === '') {
            return null;
        }

        try {
            return $this->formatCarbonDate(Carbon::parse($date));
        } catch (\Throwable) {
            return $date;
        }
    }

    private function formatCarbonDate(\DateTimeInterface $date): string
    {
        return Carbon::parse($date)
            ->clone()
            // UTC, the time Stripe bills in, so dates match the member's receipts and charges.
            ->setTimezone('UTC')
            ->locale((string) app()->getLocale())
            ->translatedFormat('j M Y');
    }

    private function formatInvoiceTotalLabel(int $amountCents, string $currency): string
    {
        $formatted = Cashier::formatAmount(abs($amountCents), strtolower(trim($currency) !== '' ? $currency : 'USD'));

        if ($amountCents < 0) {
            return __('ui.billing.credit_prefix').' '.$formatted;
        }

        return $formatted;
    }

    /**
     * Format an invoice/charge amount in the user's local currency when possible.
     *
     * If the Stripe charge is in USD and the user's local display currency differs
     * (e.g. EGP for Egypt), convert and format in the local currency so prices match
     * what was shown on the pricing page. For non-USD charges, fall back to Stripe's amount.
     */
    private function formatLocalizedInvoiceAmount(int $amountCents, string $stripeCurrency, array $countryContext, string $locale): string
    {
        $stripeCurrency = strtoupper(trim($stripeCurrency) !== '' ? $stripeCurrency : 'USD');

        // When the Stripe charge is in USD and there's a local display currency, convert
        if ($stripeCurrency === 'USD' && ! empty($countryContext)) {
            $quote = $this->localizedPricingService->convertedQuoteFromUsd(
                abs($amountCents),
                'monthly', // cycle doesn't affect conversion, just formatting metadata
                $countryContext,
                'stripe',
                $locale
            );

            $formatted = (string) ($quote['amount_formatted'] ?? '');
            if ($formatted !== '') {
                if ($amountCents < 0) {
                    return __('ui.billing.credit_prefix').' '.$formatted;
                }

                return $formatted;
            }
        }

        // Fallback to Stripe's native formatting
        return $this->formatInvoiceTotalLabel($amountCents, $stripeCurrency);
    }

    /**
     * A past payment in the member's own money first, as every price on the site
     * reads, and the dollars the card really paid in brackets after it, so it
     * matches the bank statement: "EGP 1,095 (US$19.80)".
     */
    private function formatChargedAmount(int $amountCents, string $stripeCurrency, array $countryContext, string $locale): string
    {
        $charged = $this->formatInvoiceTotalLabel($amountCents, $stripeCurrency);
        $local = $this->formatLocalizedInvoiceAmount($amountCents, $stripeCurrency, $countryContext, $locale);

        // Each amount kept in its own reading order inside an Arabic line.
        return $local !== $charged ? "\u{2066}{$local}\u{2069} (\u{2066}{$charged}\u{2069})" : $charged;
    }

    private function resolveInvoicePurposeLabel(mixed $stripeInvoice, string $locale = 'en'): string
    {
        if (! is_object($stripeInvoice)) {
            return __('ui.manage_subscription.subscription');
        }

        try {
            $lines = $stripeInvoice->lines->data ?? [];
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    // Strategy 1: resolve from Stripe metadata (new invoices)
                    $planSlug = $this->extractMetaValue($line, 'listen_plan_slug');

                    // Strategy 2: parse plan name from Stripe description (old invoices)
                    // e.g. "Starter Plan (at $9.00 / month) × 1"
                    if ($planSlug === '') {
                        $desc = trim((string) ($line->description ?? ''));
                        $planSlug = $this->guessSlugFromDescription($desc);
                    }

                    if ($planSlug !== '') {
                        $plan = Plan::where('slug', $planSlug)->first();
                        if ($plan) {
                            $localizedName = $plan->getLocalizedName($locale);
                            $interval = $this->extractMetaValue($line, 'listen_interval');
                            if ($interval === '') {
                                $interval = (string) ($line->price->recurring->interval ?? 'month');
                            }
                            $cycleLabel = $interval === 'year'
                                ? __('ui.pricing.yearly')
                                : __('ui.pricing.monthly');

                            return $localizedName . ' — ' . $cycleLabel;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to default
        }

        return __('ui.manage_subscription.subscription');
    }

    /**
     * Try to match a Stripe description like "Starter Plan (at $9.00 / month) × 1"
     * to a known plan slug from the database.
     */
    private function guessSlugFromDescription(string $description): string
    {
        if ($description === '') {
            return '';
        }

        // Cache plans for this request
        static $planNames = null;
        if ($planNames === null) {
            $planNames = Plan::pluck('slug', 'name')->toArray(); // ['Starter Plan' => 'starter', ...]
        }

        foreach ($planNames as $name => $slug) {
            if (stripos($description, (string) $name) !== false) {
                return (string) $slug;
            }
        }

        return '';
    }

    /**
     * Safely extract a metadata value from a Stripe line item, checking
     * the line metadata, then the price metadata, then the product metadata.
     */
    private function extractMetaValue(mixed $line, string $key): string
    {
        // Line-level metadata
        $val = $line->metadata->{$key} ?? $line->metadata[$key] ?? null;
        if ($val !== null && trim((string) $val) !== '') {
            return trim((string) $val);
        }

        // Price-level metadata
        try {
            $val = $line->price->metadata->{$key} ?? $line->price->metadata[$key] ?? null;
            if ($val !== null && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        } catch (\Throwable) {
        }

        // Product-level metadata (often not expanded)
        try {
            $val = $line->price->product->metadata->{$key} ?? $line->price->product->metadata[$key] ?? null;
            if ($val !== null && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function resolveConsistentActivePlan(?Plan $activePlan, ?BillingSubscription $subscription): ?Plan
    {
        if (! $subscription || ! $subscription->valid()) {
            return $activePlan;
        }

        $mappedPlan = $this->resolvePlanFromBillingSubscription($subscription);
        if (! $mappedPlan) {
            return $activePlan;
        }

        if (! $activePlan || (string) $activePlan->slug !== (string) $mappedPlan->slug) {
            return $mappedPlan;
        }

        return $activePlan;
    }

    private function resolvePlanFromBillingSubscription(BillingSubscription $subscription): ?Plan
    {
        return $this->billingSubscriptionPlan($subscription)['plan'] ?? null;
    }

    /**
     * The plan and cycle of a member's Stripe subscription, also when it is on
     * a price the plan has since replaced.
     *
     * @return array{plan: Plan, cycle: string}|null
     */
    private function billingSubscriptionPlan(BillingSubscription $subscription): ?array
    {
        $priceId = trim((string) $subscription->stripe_price);

        if ($priceId === '') {
            $firstItem = $subscription->items()->latest('id')->first();
            $priceId = trim((string) ($firstItem?->stripe_price ?? ''));
        }

        return $priceId === '' ? null : $this->stripePrices->planFor($priceId, true);
    }

    /**
     * Resolve Stripe Price ID from Plan model first, then admin dashboard (SiteSetting), then .env config.
     */
    private function resolveStripePriceId(string $planSlug, string $cycle): string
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

    private function trialNotice(User $user, string $locale = 'en'): ?string
    {
        if (! $this->planAccessService->userHasUnpaidTrialWindow((int) $user->id)) {
            return null;
        }

        $trial = BillingTrial::query()
            ->where('user_id', $user->id)
            ->whereNull('paid_at')
            ->whereIn('status', [BillingTrial::STATUS_TRIALING, BillingTrial::STATUS_CANCELED])
            ->latest('id')
            ->first();
        // The limits that are really applied during the trial.
        $quota = $this->planAccessService->resolveQuotaPlanForUserId((int) $user->id);
        $plan = $trial?->plan ?: $this->trialEligibility->creatorPlan();
        $planName = $plan ? ($plan->getLocalizedName($locale) ?: (string) $plan->name) : '';

        if ($trial && $trial->status === BillingTrial::STATUS_CANCELED) {
            return __('ui.billing.trial_canceled_notice', [
                'plan' => $planName,
                'date' => $trial->trial_ends_at ? $this->formatCarbonDate($trial->trial_ends_at) : '—',
            ]);
        }

        $credits = \App\Support\PlanUsageGuard::planChars($quota);
        $minutes = \App\Support\Credits::minutesFor($credits);
        $minuteCap = (int) ($quota?->monthly_minutes ?? 0);
        if ((bool) ($quota?->getAttribute('enforce_trial_minute_cap') ?? false) && $minuteCap > 0) {
            $minutes = min($minutes, $minuteCap);
        }

        return __('ui.billing.trial_active_notice', [
            'plan' => $planName,
            'quota' => $quota ? ($quota->getLocalizedName($locale) ?: (string) $quota->name) : '',
            'credits' => number_format($credits),
            'per_request' => number_format(\App\Support\PlanUsageGuard::maxCharsPerRequest($quota)),
            'minutes' => number_format($minutes),
        ]);
    }

    private function clearApprovedManualOverride(User $user): void
    {
        Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where('billing_payment_state', 'manual_override')
            ->update([
                'billing_payment_state' => 'ok',
            ]);
    }
}
