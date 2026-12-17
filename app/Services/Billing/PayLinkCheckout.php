<?php

namespace App\Services\Billing;

use App\Models\PayLink;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Auth\MemberSignUp;
use App\Services\BillingSyncService;
use App\Services\DemoHistoryImporter;
use App\Services\LocalizedPricingService;
use App\Services\PlanAccessService;
use App\Support\Auth\MemberSessions;
use App\Support\Auth\SignUpContext;
use App\Support\LiveServer;
use App\Support\PaidMember;
use App\Support\StripeInvoice;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier;
use RuntimeException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Throwable;

/**
 * The payment a "Pay now" link takes, and the account it makes (App\Services\Billing\PayLinks
 * makes the links). Pressing Pay makes one Stripe customer for the link and a subscription as the
 * checkout makes one, and confirms its payment on the server, as Cashier does. Only once Stripe
 * says the money was taken is the account made, with the email typed on the page: the shared
 * sign-up's way, its Stripe customer linked, its plan switched on and checked.
 *
 * One finish path (finish()) makes the account, whoever calls it: the paying browser, which then
 * signs in on the spot, or, when the page was closed after paying, Stripe's webhook or the minute
 * sweep, from what was read from the payer's request. Every outcome is read from Stripe's
 * payment, never guessed, and nothing paid is ever cancelled here. A payment no account can
 * be made for is never attached to an existing account: the row waits in the admin's list for the
 * team's refund (paid_unclaimed).
 */
class PayLinkCheckout
{
    public const GRACE_MINUTES = 5;        // the paying browser's time to finish (it signs the payer in) before the webhook or the sweep does

    public const BINDING_MINUTES = 30;     // another browser may take over an unpaid link after this much quiet (touched_at)

    public const SIGN_IN_MINUTES = 60;     // the paying browser's one sign-in, counted from claimed_at

    public const PLAN_WAIT_MINUTES = 30;   // a paid row whose plan is not on yet is claimed anyway, with Log::error, this long after paid_at

    public const MAX_DECLINES = 3;         // then the link is locked

    public const MAX_ATTEMPTS = 6;         // Pay presses that reach Stripe, then locked

    public const IP_DECLINES_DAY = 5;      // card-testing guard, all links, by $request->ip()

    public const SITE_DECLINES_HOUR = 10;  // card-testing guard, site-wide: this many declines in an hour pause pay links for an hour

    public const PAUSED_KEY = 'pay-links-paused';

    public const MAX_EMAIL_CHECKS = 20;    // per link

    public const MAX_EMAIL_CHANGES = 3;

    public const WEBHOOK_EVENTS = ['invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created', 'customer.subscription.updated', 'invoice.payment_failed'];

    /** A backstop's failed create is counted at most once in this many minutes (the page's polls never). */
    private const CREATE_FAILURE_MINUTES = 5;

    /** Failed creates, counted by the backstop, before a paid row with no account goes to the team. */
    private const MAX_CREATE_FAILURES = 3;

    /** Subscription statuses Stripe keeps charging. */
    private const LIVE = ['active', 'trialing', 'past_due', 'unpaid'];

    public function __construct(
        private readonly PayLinks $links,
        private readonly CheckoutPlans $plans,
        private readonly LocalizedPricingService $pricing,
        private readonly MemberSignUp $signUp,
        private readonly BillingSyncService $billingSync,
        private readonly PlanAccessService $planAccess,
        private readonly PaymentLedger $ledger,
        private readonly AdsPurchases $adsPurchases,
        private readonly ChatGptAdsConversions $chatGptAds,
        private readonly SavedPaymentMethodRecorder $savedCards,
        private readonly DemoHistoryImporter $demoHistory,
    ) {}

    /**
     * The account this email already has, whatever its case, on any database: the indexed exact
     * match first, so a case-insensitive collation answers from the index; LOWER() last, only for
     * an address with no account there.
     */
    public function accountFor(string $email): ?User
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }
        $lower = mb_strtolower($email);

        return User::query()->where('email', $email)->first()
            ?? ($lower !== $email ? User::query()->where('email', $lower)->first() : null)
            ?? User::query()->whereRaw('LOWER(email) = ?', [$lower])->first();
    }

    /**
     * The page's email step: new (the card boxes open), existing (sign in first), or why not.
     * Each check is counted on the link, at most MAX_EMAIL_CHECKS.
     *
     * @return array{status: string, message?: string}
     */
    public function checkEmail(PayLink $link, string $email): array
    {
        if (($state = $this->linkState($link)) !== null) {
            return ['status' => $state];
        }
        if (! $this->countEmailCheck($link)) {
            return ['status' => 'too_many'];
        }

        $email = trim($email);
        if (($problem = $this->emailProblem($email)) !== null) {
            return ['status' => 'invalid', 'message' => $problem];
        }

        return ['status' => $this->accountFor($email) !== null ? 'existing' : 'new'];
    }

    /**
     * "Sign in to continue": the plan waits for the member on the checkout once they have signed
     * in (url.intended). False when the email has no account, when the link cannot be paid now
     * (nothing is written to it then), or past the link's email checks: its answer says whether
     * an address has an account, so it is counted as the email step's is.
     */
    public function handOver(PayLink $link, Request $request, string $email): bool
    {
        if ($this->linkState($link) !== null || ! $this->countEmailCheck($link)) {
            return false;
        }
        if ($this->accountFor($email) === null) {
            return false;
        }

        $request->session()->put('url.intended', route('billing.page', [
            'plan' => (string) $link->plan_slug,
            'billing_cycle' => (string) $link->billing_cycle,
        ]));
        $link->forceFill(['handed_over_at' => now()])->save();

        return true;
    }

    /**
     * Pay pressed: $input holds email, payment_method (pm_…), quote (the page's fingerprint),
     * amount (the cents shown), name (the wallet's, if any) and wallet. $sessionHash is the sha256
     * of the paying browser's own value (PayLinkController).
     *
     * Both locks (the link's and the email's) are held while Stripe is asked, and let go before
     * the account is made: finish() takes them again.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function pay(PayLink $link, Request $request, array $input, string $sessionHash): array
    {
        $ip = (string) $request->ip();

        if (($state = $this->linkState($link)) !== null) {
            return ['status' => $state];
        }
        if ((int) Cache::get(self::ipDeclinesKey($ip), 0) >= self::IP_DECLINES_DAY) {
            return ['status' => 'too_many'];
        }
        $email = trim((string) ($input['email'] ?? ''));
        if (($problem = $this->emailProblem($email)) !== null) {
            return ['status' => 'invalid', 'message' => $problem];
        }
        if ($sessionHash === '') {
            return ['status' => 'error'];
        }

        $linkLock = Cache::lock('pay-link:'.$link->id, 90);
        if (! $linkLock->get()) {
            return ['status' => 'busy'];
        }
        $emailLock = null;
        try {
            $link->refresh();
            if (($state = $this->linkState($link)) !== null) {
                return ['status' => $state];
            }

            // Another browser holds the link while it pays or polls (touched_at), never by when it took it.
            $bound = filled($link->session_hash);
            $sameBrowser = $bound && hash_equals((string) $link->session_hash, $sessionHash);
            if ($bound && ! $sameBrowser && $link->status === PayLink::PAYING
                && $link->touched_at !== null && $link->touched_at->gt(now()->subMinutes(self::BINDING_MINUTES))) {
                return ['status' => 'busy'];
            }
            $takeover = $bound && ! $sameBrowser;

            // The price shown is the price charged (first check: the page's quote against a fresh one,
            // since a link lives for days): nothing is made at Stripe otherwise.
            $quote = $this->links->quote((string) $link->plan_slug, (string) $link->billing_cycle, $this->pricing->resolveCountryContext($request), (string) $link->locale);
            if ($quote === null) {
                return ['status' => 'unavailable'];
            }
            if ((string) ($input['quote'] ?? '') !== $quote['fingerprint'] || (int) ($input['amount'] ?? 0) !== $quote['base_usd_cents']) {
                return ['status' => 'price_changed', 'quote' => $quote];
            }

            $emailLock = Cache::lock(self::emailLockKey($email), 120);
            if (! $emailLock->get()) {
                $emailLock = null;

                return ['status' => 'busy_email'];
            }
            // The answer below says whether an address has an account: a new address counts against
            // the link's email checks, as the email step's own does. Pressing Pay again with the
            // address the link is being paid with is no new guess.
            if (mb_strtolower($email) !== mb_strtolower(trim((string) $link->email)) && ! $this->countEmailCheck($link)) {
                return ['status' => 'too_many'];
            }
            // An email with an account signs in instead: its card is never taken here.
            if ($this->accountFor($email) !== null) {
                return ['status' => 'existing'];
            }
            if ($this->emailBusyElsewhere($link, $email)) {
                return ['status' => 'busy_email'];
            }

            $outcome = $this->charge($link, $request, $input, $email, $sessionHash, $sameBrowser, $takeover, $quote, $ip);
        } finally {
            $emailLock?->release();
            $linkLock->release();
        }

        return match ($outcome['status']) {
            // Money was taken: the account is made now, by this browser's own request.
            'paid' => $this->finishFromBrowser($link, $sessionHash, $ip),
            default => $outcome,
        };
    }

    /** The paying browser's finish (its poll after the bank's check, or a reload): only the browser that paid. */
    public function finishFromBrowser(PayLink $link, string $sessionHash, ?string $ip): array
    {
        $link->refresh();
        if ($sessionHash === '' || ! filled($link->session_hash) || ! hash_equals((string) $link->session_hash, $sessionHash)) {
            return ['status' => 'used'];
        }
        if (! in_array($link->status, [PayLink::CLAIMED, PayLink::UNCLAIMED], true)) {
            // While this browser keeps asking, no other may take the link, and the backstop waits.
            $link->forceFill(['touched_at' => now()])->save();
        }

        return $this->finish($link, 'browser', $ip);
    }

    /**
     * The one finish path (browser, webhook or sweep): reads what Stripe holds for the link,
     * marks it paid, makes or picks up its account, switches the plan on and claims the row.
     * Safe to run again after any failure: each step finds what an earlier run left.
     *
     * @return array<string, mixed>
     */
    public function finish(PayLink $link, string $via, ?string $ip = null): array
    {
        // Staging holds a copy of live's rows and live's keys: a copied row's browser coming back
        // there must make no account, send no mail and change nothing at Stripe.
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('pay link finish', ['pay_link' => $link->id]);

            return ['status' => 'unavailable'];
        }

        $browser = $via === 'browser';
        $lock = Cache::lock('pay-link:'.$link->id, 90);
        try {
            // The browser waits a little; the backstop comes back on its next run.
            $got = $browser ? $lock->block(8) : $lock->get();
        } catch (LockTimeoutException) {
            $got = false;
        }
        if (! $got) {
            return ['status' => 'pending'];
        }

        try {
            $link->refresh();
            $result = $this->finishLocked($link, $via, $ip);
        } finally {
            $lock->release();
        }

        if (($result['hook'] ?? false) === true) {
            unset($result['hook']);
            $this->afterClaim($link, $via);
        }

        return $result;
    }

    /**
     * Whether the paying browser may sign in with its session's value: once, within an hour
     * of the claim, and only into the account as finish() made it. A password reset, a Change, a
     * confirmed email or a Google or Apple sign-in means the mailbox's owner may have taken it over.
     */
    public function payerMaySignIn(PayLink $link, User $user): bool
    {
        return $link->status === PayLink::CLAIMED
            && (bool) $link->created_account
            && (int) $link->user_id === (int) $user->id
            && $link->signed_in_at === null
            && $link->claimed_at !== null
            && $link->claimed_at->gt(now()->subMinutes(self::SIGN_IN_MINUTES))
            && $user->email_verified_at === null
            && blank($user->google_id)
            && blank($user->apple_id)
            && filled($link->password_check)
            && hash_equals((string) $link->password_check, hash('sha256', (string) $user->password))
            && PaidMember::is($user);
    }

    /** The payer's one sign-in was used. */
    public function markSignedIn(PayLink $link): void
    {
        PayLink::query()->whereKey($link->id)->whereNull('signed_in_at')->update(['signed_in_at' => now()]);
        $link->refresh();
    }

    /**
     * Stripe's webhook for a pay link's customer (WEBHOOK_EVENTS): the backstop when the page was
     * closed. It finishes the link (which makes the account only after the browser's grace), counts
     * a decline confirmed in the browser (failedElsewhere), counts a renewal of a payment no account
     * holds, and flags a second paid link subscription. Never throws: the event's other handlers run
     * whatever happens here.
     */
    public function fromWebhook(object $event): void
    {
        $type = (string) ($event->type ?? '');
        if (! in_array($type, self::WEBHOOK_EVENTS, true)) {
            return;
        }
        // Staging holds a copy of live's rows and live's keys: it must never finish or message them.
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('pay link webhook', ['type' => $type]);

            return;
        }
        if (! PayLink::ready()) {
            return;
        }

        $object = $event->data->object ?? null;
        $customer = is_object($object) ? ($object->customer ?? '') : '';
        $customer = is_object($customer) ? (string) ($customer->id ?? '') : trim((string) $customer);
        if ($customer === '') {
            return;
        }

        $link = null;
        try {
            // The customer is one per link and made by us: no subscription id has to match.
            $link = PayLink::query()->where('stripe_customer_id', $customer)->first();
            if ($link === null) {
                return;
            }

            // A payment that failed while its bank check was open can have been confirmed with its
            // secret straight at Stripe, from a page or a script that never asks us to finish.
            if ($type === 'invoice.payment_failed') {
                if ($link->status === PayLink::PAYING) {
                    $this->failedElsewhere($link, StripeInvoice::subscriptionId($object));
                }

                return;
            }

            if (in_array($link->status, [PayLink::PAYING, PayLink::PAID, PayLink::EXPIRED, PayLink::LOCKED], true)) {
                $this->finish($link, 'webhook');

                return;
            }

            if ($link->status === PayLink::UNCLAIMED) {
                // invoice.paid only: Stripe also sends invoice.payment_succeeded for the same renewal.
                if ($type === 'invoice.paid' && StripeInvoice::billingReason($object) === 'subscription_cycle') {
                    // Still live in Stripe until the team acts: never refunded or cancelled here, the team
                    // refunds it by hand from the admin's list.
                    $link->increment('renewals');
                    Log::error('Pay link renewed while no account holds it.', ['pay_link' => $link->id]);
                }

                return;
            }

            if ($link->status === PayLink::CLAIMED) {
                $this->flagSecondSubscription($link, $type, $object);
            }
        } catch (Throwable $e) {
            Log::error('Pay link webhook step failed.', ['pay_link' => $link?->id, 'type' => $type, 'error' => class_basename($e)]);
        }
    }

    /**
     * The minute sweep: paid links whose page was closed get their account (money first),
     * abandoned bank checks are let go, expired links close. Never on a server that may not act
     * on customers.
     *
     * @return array{finished: int, expired: int, retired: int}
     */
    public function sweep(int $limit = 50): array
    {
        $counts = ['finished' => 0, 'expired' => 0, 'retired' => 0];
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('pay-links:sweep');

            return $counts;
        }
        if (! PayLink::ready()) {
            return $counts;
        }

        $grace = now()->subMinutes(self::GRACE_MINUTES);
        $left = max(0, $limit);

        // 1. Money with no account yet first, oldest first; those Stripe no longer shows paid last.
        $paid = PayLink::query()
            ->where('status', PayLink::PAID)
            ->where(fn ($query) => $query->whereNull('touched_at')->orWhere('touched_at', '<', $grace))
            ->orderByRaw("CASE WHEN reason = 'paid_not_found' THEN 1 ELSE 0 END")
            ->orderBy('id')
            ->limit($left)
            ->get();
        foreach ($paid as $link) {
            // Shown to the team already: read again at most once in 10 minutes.
            if ($link->reason === 'paid_not_found' && ! Cache::add('pay-link-swept:'.$link->id, 1, now()->addMinutes(10))) {
                continue;
            }
            $left--;
            $counts['finished'] += $this->sweepFinish($link) ? 1 : 0;
        }

        // Then links that may have been paid with the page closed: each looked at once in 10 minutes,
        // so abandoned bank checks never crowd out the rest.
        if ($left > 0) {
            foreach (PayLink::query()
                ->whereIn('status', [PayLink::PAYING, PayLink::EXPIRED, PayLink::LOCKED])
                ->whereNotNull('stripe_customer_id')
                ->where('touched_at', '<', $grace)
                ->where('touched_at', '>', now()->subDays(2))
                ->lazyById(100) as $link) {
                if ($left <= 0) {
                    break;
                }
                if (! Cache::add('pay-link-swept:'.$link->id, 1, now()->addMinutes(10))) {
                    continue;
                }
                $left--;
                $counts['finished'] += $this->sweepFinish($link) ? 1 : 0;
            }
        }

        // 2. A bank check abandoned for a day: its unpaid subscription is let go (never a paid one).
        foreach (PayLink::query()
            ->where('status', PayLink::PAYING)
            ->whereNotNull('stripe_customer_id')
            ->whereNotNull('stripe_subscription_id')
            ->where('touched_at', '<', now()->subDay())
            ->limit(max(1, $limit))
            ->get() as $link) {
            try {
                $outcome = $this->letGo($link);
                if ($outcome === 'paid') {
                    $counts['finished'] += $this->sweepFinish($link) ? 1 : 0;
                } elseif ($outcome === 'retired') {
                    $counts['retired']++;
                }
            } catch (Throwable $e) {
                $this->sweepFailed($link, 'abandoned', $e);
            }
        }

        // 3. Expired: never a payer in the middle of paying.
        foreach (PayLink::query()
            ->whereIn('status', PayLink::PAYABLE)
            ->where('expires_at', '<', now())
            ->where(fn ($query) => $query->whereNull('touched_at')->orWhere('touched_at', '<', now()->subMinutes(self::BINDING_MINUTES)))
            ->orderBy('id')
            ->limit(max(1, $limit) * 4)
            ->get() as $link) {
            try {
                if ($link->status === PayLink::PAYING && filled($link->stripe_customer_id)) {
                    $outcome = $this->letGo($link);
                    if ($outcome === 'paid') {
                        $counts['finished'] += $this->sweepFinish($link) ? 1 : 0;

                        continue;
                    }
                    if ($outcome === 'wait') {
                        continue;
                    }
                }

                $link->forceFill(['status' => PayLink::EXPIRED, 'reason' => 'expired'])->save();
                $counts['expired']++;
                if (filled($link->stripe_customer_id)) {
                    rescue(fn () => $this->detachCards($link), null, false);
                }
            } catch (Throwable $e) {
                $this->sweepFailed($link, 'expire', $e);
            }
        }

        return $counts;
    }

    /**
     * Change on the success page: the payer typed the wrong email. Only for the account this
     * payment made, while nobody else can have taken it over (no confirmed email, no Google or
     * Apple sign-in). Every other way into the account ends, as a password reset ends them.
     *
     * @return array{status: string, email?: string, message?: string}
     */
    public function changeEmail(PayLink $link, User $user, string $email, Request $request): array
    {
        $link->refresh();
        // Never on a server that may not act on customers: it would move a copied member's
        // address at Stripe with live's keys and mail them.
        if (! LiveServer::allowsCustomerActions()) {
            return ['status' => 'closed'];
        }
        if ($link->status !== PayLink::CLAIMED || ! $link->created_account || (int) $link->user_id !== (int) $user->id
            || $user->email_verified_at !== null || filled($user->google_id) || filled($user->apple_id)
            || (int) $link->email_changes >= self::MAX_EMAIL_CHANGES) {
            return ['status' => 'closed'];
        }

        $email = trim($email);
        if (($problem = $this->emailProblem($email)) !== null) {
            return ['status' => 'invalid', 'message' => $problem];
        }
        if (mb_strtolower($email) === mb_strtolower((string) $user->email)) {
            return ['status' => 'changed', 'email' => (string) $user->email];
        }

        $lock = Cache::lock(self::emailLockKey($email), 120);
        if (! $lock->get()) {
            return ['status' => 'taken'];
        }
        try {
            // Taken by an account, or about to be by another link's payment (its account would then
            // find this one holding the address, and go to the refund list).
            if ($this->accountFor($email) !== null || $this->emailBusyElsewhere($link, $email)) {
                return ['status' => 'taken'];
            }

            // A reset link already sent to the old address must not open the account any more.
            rescue(fn () => Password::broker()->deleteToken($user), null, false);
            $user->forceFill(['email' => $email])->save();

            // Nobody else may hold a session when the address moves: the reset's own defence.
            $plain = Str::password(32);
            $user->forceFill(['password' => Hash::make($plain), 'remember_token' => Str::random(60)])->save();
            // The guard checks the new password against its own copy of the account: this one.
            if ((int) Auth::guard('web')->id() === (int) $user->id) {
                Auth::guard('web')->setUser($user);
                rescue(fn () => Auth::guard('web')->logoutOtherDevices($plain), null, false);
            }
            MemberSessions::endAll($user, $request->hasSession() ? $request->session()->getId() : null);

            $link->forceFill([
                'email' => $email,
                'email_changes' => (int) $link->email_changes + 1,
                'password_check' => hash('sha256', (string) $user->fresh()?->password),
            ])->save();
        } finally {
            $lock->release();
        }

        rescue(fn () => Cashier::stripe()->customers->update((string) $user->stripe_id, ['email' => $email]), null, false);
        // The old confirmation link dies with the old address (its hash is the address's).
        $this->signUp->sendConfirmation($user, (string) $link->locale);

        return ['status' => 'changed', 'email' => $email];
    }

    // ---------------------------------------------------------------------------------------------
    // The payment

    /**
     * Steps 9-16 of Pay, under both locks: the card, earlier attempts, the attempts lock, binding, the customer, the
     * subscription, the price check against Stripe's invoice, the server's confirm and its outcome.
     * 'paid' means money was taken and the caller finishes once the locks are let go.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    private function charge(PayLink $link, Request $request, array $input, string $email, string $sessionHash, bool $sameBrowser, bool $takeover, array $quote, string $ip): array
    {
        $stripe = Cashier::stripe();
        $pmId = trim((string) ($input['payment_method'] ?? ''));
        $madeSub = null;
        $confirmSent = false;

        try {
            // A card (a wallet's is a card too), never another customer's.
            try {
                $pm = $stripe->paymentMethods->retrieve($pmId, []);
            } catch (InvalidRequestException) {
                return ['status' => 'invalid_card', 'message' => __('ui.backend.billing_invalid_payment_method')];
            }
            if (strtolower((string) ($pm->type ?? '')) !== 'card') {
                return ['status' => 'invalid_card', 'message' => __('ui.backend.billing_only_cards_supported')];
            }
            $pmCustomer = self::idOf($pm->customer ?? null);
            if ($pmCustomer !== '' && $pmCustomer !== (string) $link->stripe_customer_id) {
                return ['status' => 'invalid_card', 'message' => __('ui.backend.billing_invalid_payment_method')];
            }

            // Earlier attempts, before the row is touched: a paid one finishes for its own payer,
            // an unpaid one is let go (void first), and a new browser gets none of the old cards.
            if (filled($link->stripe_customer_id)) {
                $held = $this->linkSubscriptions($link, false);
                if (in_array($held['state'], ['live', 'paid_cancelled'], true)) {
                    return ['status' => 'paid'];
                }
                foreach ($held['incomplete'] as $old) {
                    $oldId = (string) $old->id;
                    $retired = $this->retire($oldId);
                    if ($retired === 'paid') {
                        return ['status' => 'paid'];
                    }
                    // A clean-up that failed leaves the attempt payable: never a second one beside an
                    // attempt the bank can still complete by itself (or that cannot be read now).
                    if ($retired === 'pending' || ($retired === 'failed' && ($takeover || $this->mayStillComplete($old)))) {
                        return ['status' => 'busy'];
                    }
                    if (in_array($retired, ['retired', 'gone'], true) && (string) $link->stripe_subscription_id === $oldId) {
                        $link->forceFill(['stripe_subscription_id' => null])->save();
                    }
                }
                if ($takeover) {
                    $this->detachCards($link);
                }
            }

            // Out of attempts: locked only now, once Stripe said none was paid (a paid one finished
            // above for its payer) and the unpaid ones were let go, so no paying card is detached.
            if ((int) $link->attempts >= self::MAX_ATTEMPTS) {
                $link->forceFill(['status' => PayLink::LOCKED, 'reason' => 'attempts'])->save();
                rescue(fn () => $this->detachCards($link), null, false);

                return ['status' => 'locked'];
            }

            $name = Str::limit(strip_tags(trim((string) ($input['name'] ?? ''))), 120, '');
            $fill = [
                'email' => $email,
                'name' => $name !== '' ? $name : null,
                'attempts' => (int) $link->attempts + 1,
                'touched_at' => now(),
                'capture' => $this->links->capture($request, $link),
                'status' => PayLink::PAYING,
                'stripe_payment_method_id' => $pmId,
            ];
            if (! $sameBrowser) {
                $fill += ['session_hash' => $sessionHash, 'bound_at' => now()];
            }
            $link->forceFill($fill)->save();
            $attempt = (int) $link->attempts;
            // A decline the webhook counted for the attempt before is no news for this one.
            Cache::forget(self::toldKey($link));

            // One customer per link, made the way Cashier makes a member's: the webhook and the sweep
            // find the link's payments by it.
            $customerId = (string) $link->stripe_customer_id;
            try {
                if ($customerId === '') {
                    $customer = $stripe->customers->create(array_filter([
                        'email' => $email,
                        'name' => $link->name ?: null,
                        'payment_method' => $pmId,
                        'invoice_settings' => ['default_payment_method' => $pmId],
                        'metadata' => PayLinks::metadata($link),
                    ], fn (mixed $value): bool => $value !== null), ['idempotency_key' => $this->idempotencyKey($link, 'customer-'.$attempt)]);
                    $customerId = (string) $customer->id;
                    $link->forceFill(['stripe_customer_id' => $customerId])->save();
                } else {
                    $stripe->customers->update($customerId, array_filter([
                        'email' => $email,
                        'name' => $link->name ?: null,
                        'metadata' => PayLinks::metadata($link),
                    ], fn (mixed $value): bool => $value !== null));
                    if ($pmCustomer !== $customerId) {
                        $stripe->paymentMethods->attach($pmId, ['customer' => $customerId]);
                    }
                    $stripe->customers->update($customerId, ['invoice_settings' => ['default_payment_method' => $pmId]]);
                }
            } catch (CardException $e) {
                // The bank refused the card while it was being saved: a decline, with nothing to let go.
                return $this->declineSteps($link, CardDecline::kind($e->getDeclineCode(), $e->getStripeCode()), null, $ip);
            }

            // The subscription, as the checkout makes a member's (Cashier's payload).
            $subscription = $stripe->subscriptions->create([
                'customer' => $customerId,
                'items' => [['price' => $quote['price_id']]],
                'billing_mode' => ['type' => 'classic'],
                'payment_behavior' => 'default_incomplete',
                'proration_behavior' => 'create_prorations',
                'off_session' => true,
                'expand' => ['latest_invoice.payments'],
                'metadata' => PayLinks::metadata($link),
            ] + ($quote['coupon_id'] ? ['discounts' => [['coupon' => $quote['coupon_id']]]] : []),
                ['idempotency_key' => $this->idempotencyKey($link, 'sub-'.$attempt)]);
            $madeSub = (string) $subscription->id;
            $link->forceFill([
                'stripe_subscription_id' => $madeSub,
                'amount_cents' => $quote['base_usd_cents'],
                'currency' => $quote['charge_currency'],
            ])->save();

            // The price shown is the price charged (second check: the new invoice against the amount
            // shown), before anything is charged.
            $invoice = is_object($subscription->latest_invoice ?? null) ? $subscription->latest_invoice : null;
            if ($quote['charge_currency'] === 'USD' && ($invoice === null || abs((int) ($invoice->amount_due ?? 0) - (int) $quote['base_usd_cents']) > 1)) {
                $retired = $this->retire($madeSub);
                if ($retired === 'paid') {
                    return ['status' => 'paid'];
                }
                $this->clearSubscription($link, $madeSub, $retired);
                Log::error('Pay link price did not match Stripe\'s invoice.', [
                    'pay_link' => $link->id,
                    'plan' => $link->plan_slug,
                    'amount_due' => $invoice?->amount_due,
                    'expected' => $quote['base_usd_cents'],
                ]);

                return ['status' => 'price_unconfirmed'];
            }
            if ((string) ($subscription->status ?? '') === 'active') {
                return ['status' => 'paid'];
            }

            // Confirmed on the server, as Cashier does.
            $intent = $this->intentOf($subscription);
            if ($intent === null) {
                throw new RuntimeException('The subscription has no payment to confirm.');
            }
            if (in_array((string) $intent->status, ['requires_confirmation', 'requires_payment_method'], true)) {
                // From here a timeout may come after Stripe charged: nothing is let go any more.
                $confirmSent = true;
                try {
                    $intent = $stripe->paymentIntents->confirm((string) $intent->id, ['payment_method' => $pmId],
                        ['idempotency_key' => $this->idempotencyKey($link, 'confirm-'.$attempt)]);
                } catch (CardException) {
                    $intent = $stripe->paymentIntents->retrieve((string) $intent->id, []);
                }
            }

            // Decided on the payment, as Cashier decides (processing is money on its way, not a
            // decline), never on the subscription's status.
            $status = (string) $intent->status;

            return match (true) {
                $status === 'succeeded' => ['status' => 'paid'],
                $status === 'processing' => ['status' => 'pending'],
                $status === 'requires_action' => ['status' => 'requires_action', 'client_secret' => (string) $intent->client_secret],
                in_array($status, ['requires_payment_method', 'canceled'], true) => $this->declineSteps($link, $this->declineKind($intent), $madeSub, $ip, $intent),
                // Not decided (requires_confirmation after a confirm): the next press or the sweep lets it go.
                default => ['status' => 'error'],
            };
        } catch (Throwable $e) {
            Log::warning('Pay link payment failed.', ['pay_link' => $link->id, 'error' => class_basename($e), 'confirm_sent' => $confirmSent]);
            // A timeout on the confirm, or on a read after it, may come after Stripe charged:
            // finish() decides from Stripe (the page's poll, the webhook or the sweep).
            if ($confirmSent) {
                return ['status' => 'pending'];
            }
            if ($madeSub !== null) {
                $retired = $this->retire($madeSub);
                if ($retired === 'paid') {
                    return ['status' => 'pending'];
                }
                rescue(fn () => $this->clearSubscription($link, $madeSub, $retired), null, false);
            }

            return ['status' => 'error'];
        }
    }

    /**
     * A declined card (the payment is requires_payment_method or canceled): the attempt is let go,
     * the decline counted on the link, the address and the site. Only money overrides it: when the
     * bank's last word came after the read, 'paid' or 'pending' is answered instead. A clean-up that
     * fails still counts the decline: it never spares a card tester the counters. One failure is
     * counted once, whoever reads it ($intent: the page's finish, Pay, or Stripe's webhook).
     *
     * @return array<string, mixed>
     */
    private function declineSteps(PayLink $link, string $kind, ?string $subscriptionId, ?string $ip, ?object $intent = null): array
    {
        if ($subscriptionId !== null && $subscriptionId !== '') {
            $retired = $this->retire($subscriptionId);
            if ($retired === 'paid' || $retired === 'pending') {
                return ['status' => $retired];
            }
            if (in_array($retired, ['retired', 'gone'], true) && (string) $link->stripe_subscription_id === $subscriptionId) {
                $link->stripe_subscription_id = null;
            }
        }

        // A clean-up that failed keeps the attempt named, so the same failure can be read again (the
        // page's next poll, Stripe's event for it): its payment and charge are counted once.
        $failure = $intent !== null ? (string) ($intent->id ?? '').':'.self::idOf($intent->latest_charge ?? null) : '';
        if ($failure !== ':' && $failure !== '' && ! Cache::add('pay-link-decline:'.$failure, 1, now()->addDay())) {
            $link->save();

            return ['status' => 'declined', 'decline' => $kind, 'locked' => $link->status === PayLink::LOCKED];
        }

        $link->declines = (int) $link->declines + 1;

        if ($ip !== null && $ip !== '') {
            $ipKey = self::ipDeclinesKey($ip);
            Cache::add($ipKey, 0, now()->addDay());
            Cache::increment($ipKey);
        }

        Cache::add('pay-link-declines-site', 0, now()->addHour());
        $site = (int) Cache::increment('pay-link-declines-site');
        if ($site >= self::SITE_DECLINES_HOUR) {
            Cache::put(self::PAUSED_KEY, true, now()->addHour());
            if (Cache::add('pay-links-paused-logged', true, now()->addHour())) {
                Log::error('Pay links paused for an hour: too many declined cards.', ['declines' => $site]);
            }
        }

        $locked = (int) $link->declines >= self::MAX_DECLINES;
        if ($locked) {
            $link->status = PayLink::LOCKED;
            $link->reason = 'declines';
        }
        $link->save();
        if ($locked) {
            rescue(fn () => $this->detachCards($link), null, false);
        }

        return ['status' => 'declined', 'decline' => $kind, 'locked' => $locked];
    }

    /**
     * Stripe's invoice.payment_failed for a link being paid: the payment of its current attempt
     * failed, maybe confirmed with its secret straight at Stripe (the page's bank check, or a
     * script trying card after card that never asks us to finish). Counted as the page's own
     * finish counts a decline, and the attempt let go, so its secret confirms nothing any more.
     * Under the link's lock, only for the subscription the row names, and only once Stripe's own
     * payment reads as refused. When Pay or the page's finish holds the lock it decides itself.
     */
    private function failedElsewhere(PayLink $link, string $subscriptionId): void
    {
        $lock = Cache::lock('pay-link:'.$link->id, 90);
        if (! $lock->get()) {
            return;
        }

        try {
            $link->refresh();
            if ($link->status !== PayLink::PAYING || $subscriptionId === '' || (string) $link->stripe_subscription_id !== $subscriptionId) {
                return;
            }
            $held = $this->linkSubscriptions($link);
            $intent = $held['pi'];
            if ($held['state'] !== 'incomplete' || (string) ($held['sub']->id ?? '') !== $subscriptionId
                || ! in_array((string) ($intent->status ?? ''), ['requires_payment_method', 'canceled'], true)) {
                return;
            }

            $before = (int) $link->declines;
            $kind = $this->declineKind($intent);
            $this->declineSteps($link, $kind, $subscriptionId, (string) (((array) ($link->capture ?? []))['ip'] ?? ''), $intent);
            if ((int) $link->declines > $before) {
                // The page, if it comes back to finish, is told of it once (never counted again).
                Cache::put(self::toldKey($link), $kind, now()->addMinutes(15));
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Nothing was paid. The paying page is told once of a decline Stripe's webhook counted before
     * its own finish came (a bank check that failed in the page): the attempt is gone by then.
     *
     * @return array<string, mixed>
     */
    private function notPaid(PayLink $link, bool $browser): array
    {
        $kind = $browser ? Cache::pull(self::toldKey($link)) : null;
        if (is_string($kind) && $kind !== '') {
            return ['status' => 'declined', 'decline' => $kind, 'locked' => $link->status === PayLink::LOCKED];
        }

        return ['status' => 'not_paid'];
    }

    /** Why the bank refused, asking Stripe for the charge when the payment does not say. */
    private function declineKind(object $intent): string
    {
        if (empty($intent->last_payment_error)) {
            $intent = rescue(
                fn () => Cashier::stripe()->paymentIntents->retrieve((string) $intent->id, ['expand' => ['latest_charge']]),
                $intent,
                false,
            );
        }

        return CardDecline::ofIntent($intent);
    }

    // ---------------------------------------------------------------------------------------------
    // The account

    /**
     * finish() under the link's lock, steps 2-14. 'hook' => true asks finish() to run the
     * after-claim hook once the lock is let go.
     *
     * @return array<string, mixed>
     */
    private function finishLocked(PayLink $link, string $via, ?string $ip): array
    {
        $browser = $via === 'browser';

        if ($link->status === PayLink::CLAIMED) {
            return ['status' => 'claimed', 'user' => $link->user, 'created' => (bool) $link->created_account];
        }
        if ($link->status === PayLink::UNCLAIMED) {
            return ['status' => 'unclaimed'];
        }

        // What Stripe holds for this link, read from its own customer: never only the
        // stored subscription id, which a decline clears and a new attempt replaces.
        try {
            $held = $this->linkSubscriptions($link);
        } catch (Throwable $e) {
            Log::warning('Pay link could not read its payment.', ['pay_link' => $link->id, 'via' => $via, 'error' => class_basename($e)]);

            return ['status' => $link->status === PayLink::PAID || ! $browser ? 'pending' : 'error'];
        }

        if ($held['state'] === 'none') {
            if ($link->status === PayLink::PAID && $link->reason !== 'paid_not_found') {
                // Money was seen on this link and Stripe no longer shows it paid: for the team to
                // look at (Needs the team), never a final state from one read; seldom read again.
                $link->forceFill(['reason' => 'paid_not_found'])->save();
                Log::error('Pay link was paid but Stripe no longer shows a paid subscription.', ['pay_link' => $link->id]);
            }

            return $this->notPaid($link, $browser);
        }

        if ($held['state'] === 'paid_cancelled') {
            // Nothing is live, so the refund is owed, even when the account was made. The row names
            // the subscription that was paid, for the team's refund (unclaim() saves it).
            $account = $this->accountOf($link);
            $link->stripe_subscription_id = (string) $held['sub']->id;

            return $this->unclaim($link, 'paid_after_cancel', $account !== null ? ['user_id' => $account->id] : []);
        }

        if ($held['state'] === 'incomplete') {
            $intent = $held['pi'];
            $status = (string) ($intent->status ?? '');
            if (in_array($status, ['succeeded', 'processing'], true)) {
                // Taken or on its way: the subscription turns active by itself.
                return ['status' => 'pending'];
            }
            if ($status === 'requires_action') {
                // The bank's check is still open: never "went through".
                return $browser ? ['status' => 'requires_action', 'client_secret' => (string) $intent->client_secret] : ['status' => 'pending'];
            }
            if (in_array($status, ['requires_payment_method', 'canceled'], true)
                && $browser && (string) $held['sub']->id === (string) $link->stripe_subscription_id) {
                // This page is told now: nothing is left for it to be told later.
                Cache::forget(self::toldKey($link));
                $declined = $this->declineSteps($link, $this->declineKind($intent), (string) $held['sub']->id, $ip, $intent);

                return in_array($declined['status'], ['paid', 'pending'], true) ? ['status' => 'pending'] : $declined;
            }

            // An older attempt, a backstop's look, or nothing charged yet: the sweep lets it go.
            return $this->notPaid($link, $browser);
        }

        // Live: money was taken on this link.
        $subscription = $held['sub'];
        if ($link->reason === 'paid_not_found') {
            // Stripe shows it paid again: nothing more for the team.
            $link->reason = null;
        }
        $price = $subscription->items->data[0]->price ?? null;
        $match = app(StripePricePlans::class)->planFor($price);
        if ($match === null || (string) $match['plan']->slug !== (string) $link->plan_slug || $match['cycle'] !== (string) $link->billing_cycle) {
            $account = $this->accountOf($link);
            if ($account === null) {
                $link->stripe_subscription_id = (string) $subscription->id;

                return $this->unclaim($link, 'mismatch');
            }
            // Its account holds a live subscription: never on the refund list. Logged once.
            if (! in_array($link->reason, ['mismatch', 'two_subscriptions'], true)) {
                $link->reason = 'mismatch';
                Log::error('Pay link subscription is for another plan.', ['pay_link' => $link->id, 'user_id' => $account->id]);
            }
        }
        if ($held['count'] > 1 && ! in_array($link->reason, ['mismatch', 'two_subscriptions'], true)) {
            $link->reason = 'two_subscriptions';
            // Which ones: the team refunds every one but the one the row names.
            Log::error('Pay link has two paid subscriptions.', [
                'pay_link' => $link->id,
                'subscriptions' => array_map(fn (object $live): string => (string) $live->id, $held['live']),
            ]);
        }
        $named = (string) $link->stripe_subscription_id;
        if ($named !== (string) $subscription->id) {
            $link->stripe_subscription_id = (string) $subscription->id;
        }

        $link->status = PayLink::PAID;
        $link->paid_at ??= now();
        $link->save();

        // The browser has priority: it signs the payer in on the spot.
        if (! $browser && $link->touched_at !== null && $link->touched_at->gt(now()->subMinutes(self::GRACE_MINUTES))) {
            return ['status' => 'pending'];
        }

        $user = $this->accountOf($link);
        if ($user !== null) {
            if (! $link->user_id) {
                // Only the row's write was lost: the account is this link's own (its Stripe customer).
                $link->forceFill(['user_id' => $user->id, 'created_account' => true])->save();
            }
        } else {
            $made = $this->makeAccount($link, $via);
            if (! $made instanceof User) {
                return $made;
            }
            $user = $made;
        }

        $customerId = (string) $link->stripe_customer_id;
        $active = null;
        try {
            // 7. The account's Stripe customer is the link's.
            if ((string) $user->stripe_id !== $customerId) {
                $user->forceFill(['stripe_id' => $customerId])->save();
            }

            // 8. The ads click and the ChatGPT context, as the checkout keeps them.
            rescue(fn () => $this->rememberAds($user, $link), fn (Throwable $e) => $this->stepFailed($link, $user, 8, $e), false);

            // 9. The plan on, and checked: the checkout's own rule. Not claimed while the plan is still
            // off (the payer would be told their plan is active while still on Free), until the plan's
            // wait is over.
            $this->billingSync->syncIfStale($user, true);
            $active = $this->planAccess->resolveActivePlanForUserId((int) $user->id);
            if ((string) ($active?->slug ?? '') !== (string) $link->plan_slug) {
                if ($link->paid_at->gt(now()->subMinutes(self::PLAN_WAIT_MINUTES))) {
                    Log::warning('Pay link paid but the plan is not on yet.', ['pay_link' => $link->id, 'user_id' => $user->id]);

                    return ['status' => 'pending'];
                }
                Log::error('Pay link paid but the plan is not on; claimed for the billing sync.', ['pay_link' => $link->id, 'user_id' => $user->id]);
            }
        } catch (Throwable $e) {
            // The account exists: no failure puts it on the refund list. Tried again until the
            // plan's wait is over, then claimed for the billing sync to finish.
            $this->stepFailed($link, $user, 'claim', $e);
            if ($link->paid_at->gt(now()->subMinutes(self::PLAN_WAIT_MINUTES))) {
                return ['status' => 'pending'];
            }
            Log::error('Pay link claimed although its finish did not complete.', ['pay_link' => $link->id, 'user_id' => $user->id]);
            // Step 8 may not have been reached; it is safe to repeat.
            rescue(fn () => $this->rememberAds($user, $link), fn (Throwable $e) => $this->stepFailed($link, $user, 8, $e), false);
        }

        // Steps 10-13 run on every way to the claim, each on its own: a claimed row is never
        // finished again, so what is not done here is never done.

        // 10. What the webhooks dropped while no account held the customer (each kept once).
        $invoice = is_object($subscription->latest_invoice ?? null) ? $subscription->latest_invoice : null;
        rescue(fn () => $this->ledger->syncStripeCustomer($customerId), fn (Throwable $e) => $this->stepFailed($link, $user, 10, $e), false);
        if ($invoice !== null) {
            rescue(fn () => $this->adsPurchases->recordPaidInvoice($invoice), fn (Throwable $e) => $this->stepFailed($link, $user, 10, $e), false);
            rescue(fn () => $this->chatGptAds->recordPaidInvoice($invoice), fn (Throwable $e) => $this->stepFailed($link, $user, 10, $e), false);
        }

        // 11. The rest of the checkout's tail: the saved card, the free voices into the history (only once the plan is on).
        rescue(fn () => $this->savedCards->rememberQuietly($user, (string) $link->stripe_payment_method_id, 'subscription'),
            fn (Throwable $e) => $this->stepFailed($link, $user, 11, $e), false);
        if ($active !== null && (string) $active->slug === (string) $link->plan_slug) {
            rescue(fn () => $this->demoHistory->syncStorageForPlan((int) $user->id, $active, 200),
                fn (Throwable $e) => $this->stepFailed($link, $user, 11, $e), false);
        }

        // 12. Only the cards that pay stay with the customer, so no one else's card is left on it; none
        // goes while one of them is not known.
        $keep = rescue(fn () => $this->paidCards($link, $held, $named), null, false);
        if ($keep !== null) {
            rescue(fn () => $this->detachCards($link, $keep),
                fn (Throwable $e) => $this->stepFailed($link, $user, 12, $e), false);
        }

        // 13. The link that confirms the address.
        if (! rescue(fn () => EmailVerificationMailer::linkSentRecently($user), true, false)) {
            rescue(fn () => $this->signUp->sendConfirmation($user, (string) $link->locale, now: $via === 'sweep'),
                fn (Throwable $e) => $this->stepFailed($link, $user, 13, $e), false);
        }

        try {
            $link->forceFill(['status' => PayLink::CLAIMED, 'claimed_via' => $via, 'claimed_at' => now()])->save();
        } catch (Throwable $e) {
            $this->stepFailed($link, $user, 14, $e);

            return ['status' => 'pending'];
        }

        return ['status' => 'claimed', 'user' => $user, 'created' => (bool) $link->created_account, 'hook' => true];
    }

    /**
     * The account for a paid link whose account does not exist yet, under the email's lock. An
     * email that has an account meanwhile is never charged to it: the row goes to the team.
     *
     * @return User|array<string, mixed>
     */
    private function makeAccount(PayLink $link, string $via): User|array
    {
        $browser = $via === 'browser';
        $lock = Cache::lock(self::emailLockKey((string) $link->email), 120);
        try {
            $got = $browser ? $lock->block(8) : $lock->get();
        } catch (LockTimeoutException) {
            $got = false;
        }
        if (! $got) {
            // Never a failed create: someone else is paying with this email right now.
            return ['status' => 'pending'];
        }

        try {
            if ($this->accountFor((string) $link->email) !== null) {
                return $this->unclaim($link, 'email_taken');
            }

            return $this->signUp->create([
                'name' => $this->nameFor($link),
                'email' => (string) $link->email,
                'password' => Hash::make(Str::password(32)),
            ], SignUpContext::fromCapture((array) ($link->capture ?? []), (string) $link->locale, fromVisitor: $browser),
                stripeId: (string) $link->stripe_customer_id,
                then: fn (User $user) => $link->forceFill([
                    'user_id' => $user->id,
                    'created_account' => true,
                    'password_check' => hash('sha256', (string) $user->password),
                ])->save());
        } catch (Throwable $e) {
            return $this->createFailed($link, $via, $e);
        } finally {
            $lock->release();
        }
    }

    /**
     * A create that threw. Judged by one question, asked now: does the link's account exist? Then
     * only a step after the INSERT failed, and the next call carries on from the account. Before
     * it, only the backstop counts the failure, at most once in CREATE_FAILURE_MINUTES; after
     * MAX_CREATE_FAILURES, and once the plan's wait is over, the row goes to the team.
     *
     * @return array<string, mixed>
     */
    private function createFailed(PayLink $link, string $via, Throwable $e): array
    {
        $link->refresh();
        $account = $this->accountOf($link);
        if ($account !== null) {
            $this->stepFailed($link, $account, 6, $e);

            return ['status' => 'pending'];
        }

        if ($e instanceof UniqueConstraintViolationException) {
            return $this->unclaim($link, 'email_taken');
        }

        Log::warning('Pay link account could not be made yet.', ['pay_link' => $link->id, 'via' => $via, 'error' => class_basename($e)]);
        if ($via === 'browser') {
            return ['status' => 'pending'];
        }

        $capture = (array) ($link->capture ?? []);
        $lastAt = isset($capture['create_failed_at']) ? rescue(fn () => Carbon::parse((string) $capture['create_failed_at']), null, false) : null;
        if ($lastAt === null || $lastAt->lte(now()->subMinutes(self::CREATE_FAILURE_MINUTES))) {
            $capture['create_failures'] = (int) ($capture['create_failures'] ?? 0) + 1;
            $capture['create_failed_at'] = now()->toIso8601String();
            // The whole array again: the column is encrypted, a part of it cannot be written.
            $link->capture = $capture;
            $link->save();
        }

        if ((int) ($capture['create_failures'] ?? 0) >= self::MAX_CREATE_FAILURES
            && $link->paid_at !== null && $link->paid_at->lte(now()->subMinutes(self::PLAN_WAIT_MINUTES))) {
            return $this->unclaim($link, 'create_failed');
        }

        return ['status' => 'pending'];
    }

    /**
     * Paid, and no account will hold it: the row waits for the team's refund (Admin → Billing →
     * Pay links). The payment is never attached to an existing account.
     *
     * @param  array<string, mixed>  $context
     * @return array{status: string}
     */
    private function unclaim(PayLink $link, string $reason, array $context = []): array
    {
        $link->status = PayLink::UNCLAIMED;
        $link->reason = $reason;
        $link->paid_at ??= now();
        $link->save();
        Log::error('Pay link paid but no account could be made.', ['pay_link' => $link->id, 'reason' => $reason] + $context);

        return ['status' => 'unclaimed'];
    }

    /** The link's own account: by its row, or by its Stripe customer (one per link, made by us). */
    private function accountOf(PayLink $link): ?User
    {
        if ($link->user_id) {
            $user = User::query()->find($link->user_id);
            if ($user !== null) {
                return $user;
            }
        }

        $customerId = trim((string) $link->stripe_customer_id);

        return $customerId !== '' ? User::query()->where('stripe_id', $customerId)->first() : null;
    }

    /**
     * The wallet's name when it gave one, else the part of the email before the @: never a chat's
     * profile name, which may belong to whoever forwarded the link.
     */
    private function nameFor(PayLink $link): string
    {
        $name = trim((string) $link->name);

        return $name !== '' ? $name : Str::limit(Str::before((string) $link->email, '@'), 120, '');
    }

    /** The ads click and the ChatGPT context captured on the Pay POST, as the checkout keeps them. */
    private function rememberAds(User $user, PayLink $link): void
    {
        $capture = (array) ($link->capture ?? []);
        $fill = [];

        $gclid = trim((string) ($capture['gclid'] ?? ''));
        $clickAt = isset($capture['gclid_at']) ? rescue(fn () => Carbon::parse((string) $capture['gclid_at']), null, false) : null;
        if ($gclid !== '' && $clickAt !== null && $clickAt->gte(now()->subDays(AdsPurchases::CLICK_DAYS))) {
            $fill['ads_click_id'] = $gclid;
            $fill['ads_click_at'] = $clickAt;
        }
        if (! empty($capture['chatgpt']) && is_array($capture['chatgpt'])) {
            $fill['chatgpt_ads_context'] = $capture['chatgpt'];
        }

        if ($fill !== []) {
            $user->forceFill($fill)->save();
        }
    }

    /** A step after the account that failed: logged by ids, never with its message (it can hold the email). */
    private function stepFailed(PayLink $link, ?User $user, int|string $step, Throwable $e): void
    {
        Log::warning('Pay link finish step failed.', [
            'pay_link' => $link->id,
            'user_id' => $user?->id,
            'step' => $step,
            'error' => class_basename($e),
        ]);
    }

    /** After the claim: on a request, once the answer has gone (Meta's call never delays it); inline in the sweep. */
    private function afterClaim(PayLink $link, string $via): void
    {
        $linkId = (int) $link->id;
        $run = static function () use ($linkId): void {
            $link = PayLink::query()->find($linkId);
            if ($link !== null) {
                rescue(fn () => app(PayLinks::class)->afterClaim($link));
            }
        };

        if ($via === 'sweep') {
            $run();

            return;
        }

        dispatch($run)->afterResponse();
    }

    // ---------------------------------------------------------------------------------------------
    // What Stripe holds

    /**
     * What Stripe holds for this link, read from its own customer: only subscriptions of
     * that customer that carry this link's id. live (any Stripe charges: the oldest, and how many),
     * paid_cancelled (ended after it was paid), incomplete (the newest, with its payment), or none.
     *
     * @return array{state: string, sub: ?object, pi: ?object, count: int, live: list<object>, incomplete: list<object>}
     */
    private function linkSubscriptions(PayLink $link, bool $withIntent = true): array
    {
        $none = ['state' => 'none', 'sub' => null, 'pi' => null, 'count' => 0, 'live' => [], 'incomplete' => []];
        $customerId = trim((string) $link->stripe_customer_id);
        if ($customerId === '') {
            return $none;
        }

        $list = Cashier::stripe()->subscriptions->all([
            'customer' => $customerId,
            'status' => 'all',
            'limit' => 20,
            'expand' => ['data.latest_invoice.payments'],
        ]);

        $mine = array_values(array_filter((array) ($list->data ?? []), fn (object $sub): bool => self::idOf($sub->customer ?? null) === $customerId
            && (string) ($sub->metadata->listen_pay_link_id ?? '') === (string) $link->id));

        $byCreated = static function (array $subs): array {
            usort($subs, fn (object $a, object $b): int => (int) ($a->created ?? 0) <=> (int) ($b->created ?? 0));

            return $subs;
        };

        $live = $byCreated(array_values(array_filter($mine, fn (object $sub): bool => in_array((string) ($sub->status ?? ''), self::LIVE, true))));
        if ($live !== []) {
            return ['state' => 'live', 'sub' => $live[0], 'pi' => null, 'count' => count($live), 'live' => $live, 'incomplete' => []];
        }

        foreach ($mine as $sub) {
            $invoice = is_object($sub->latest_invoice ?? null) ? $sub->latest_invoice : null;
            if (in_array((string) ($sub->status ?? ''), ['canceled', 'incomplete_expired'], true) && (string) ($invoice->status ?? '') === 'paid') {
                return ['state' => 'paid_cancelled', 'sub' => $sub, 'pi' => null, 'count' => 0, 'live' => [], 'incomplete' => []];
            }
        }

        $incomplete = $byCreated(array_values(array_filter($mine, fn (object $sub): bool => (string) ($sub->status ?? '') === 'incomplete')));
        if ($incomplete !== []) {
            $newest = $incomplete[count($incomplete) - 1];

            return ['state' => 'incomplete', 'sub' => $newest, 'pi' => $withIntent ? $this->intentOf($newest) : null, 'count' => 0, 'live' => [], 'incomplete' => $incomplete];
        }

        return $none;
    }

    /** The payment of a subscription's latest invoice (Cashier's latestPayment), read when only its id is there. */
    private function intentOf(object $subscription): ?object
    {
        $invoice = is_object($subscription->latest_invoice ?? null) ? $subscription->latest_invoice : null;
        $payments = $invoice !== null && is_object($invoice->payments ?? null) ? (array) ($invoice->payments->data ?? []) : [];
        if ($payments === []) {
            return null;
        }

        $last = end($payments);
        $intent = is_object($last) && is_object($last->payment ?? null) ? ($last->payment->payment_intent ?? null) : null;
        if (is_string($intent) && $intent !== '') {
            return Cashier::stripe()->paymentIntents->retrieve($intent, []);
        }

        return is_object($intent) ? $intent : null;
    }

    /**
     * Lets an unpaid attempt go, never a paid one: retired, gone (it had ended), paid (money
     * was taken: nothing is cancelled), pending (its payment is processing) or failed (it could not
     * be let go now; nothing was paid). Its open invoice is voided first, so a bank check that
     * completes meanwhile makes Stripe refuse the void rather than the site cancel a paid plan.
     */
    private function retire(string $subscriptionId): string
    {
        $stripe = Cashier::stripe();

        try {
            $subscription = $stripe->subscriptions->retrieve($subscriptionId, ['expand' => ['latest_invoice.payments']]);
            $status = (string) ($subscription->status ?? '');
            $invoice = is_object($subscription->latest_invoice ?? null) ? $subscription->latest_invoice : null;
            if (in_array($status, ['canceled', 'incomplete_expired'], true)) {
                return (string) ($invoice->status ?? '') === 'paid' ? 'paid' : 'gone';
            }
            // A live subscription is never cancelled here.
            if ($status !== 'incomplete') {
                return 'paid';
            }
            $intent = $this->intentOf($subscription);
        } catch (Throwable $e) {
            Log::warning('Pay link attempt could not be read to let it go.', ['subscription' => $subscriptionId, 'error' => class_basename($e)]);

            return 'failed';
        }

        $intentStatus = (string) ($intent->status ?? '');
        if ($intentStatus === 'succeeded') {
            return 'paid';
        }
        if ($intentStatus === 'processing') {
            return 'pending';
        }

        // Void first: Stripe refuses to void a paid invoice.
        try {
            $open = $stripe->invoices->all(['subscription' => $subscriptionId, 'status' => 'open', 'limit' => 20]);
        } catch (Throwable $e) {
            Log::warning('Pay link attempt could not be let go now.', ['subscription' => $subscriptionId, 'error' => class_basename($e)]);

            return 'failed';
        }
        $voided = 0;
        foreach ((array) ($open->data ?? []) as $openInvoice) {
            $invoiceId = (string) $openInvoice->id;
            try {
                $stripe->invoices->voidInvoice($invoiceId, []);
                $voided++;
            } catch (Throwable $e) {
                $now = rescue(fn () => $stripe->invoices->retrieve($invoiceId, []), null, false);
                if ((string) ($now->status ?? '') === 'paid') {
                    // Money was taken a moment ago.
                    return 'paid';
                }
                Log::warning('Pay link attempt could not be let go now.', ['subscription' => $subscriptionId, 'invoice' => $invoiceId, 'error' => class_basename($e)]);

                return 'failed';
            }
        }

        // Read again before anything ends: a bank check that completed after the first read leaves
        // no open invoice to void, and the subscription live. Voiding an incomplete subscription's
        // first invoice usually ends it by itself (incomplete_expired).
        $after = rescue(fn () => $stripe->subscriptions->retrieve($subscriptionId, ['expand' => ['latest_invoice']]), null, false);
        $afterStatus = (string) ($after->status ?? '');
        if (in_array($afterStatus, self::LIVE, true)) {
            return 'paid';
        }
        if ($voided === 0) {
            // Nothing was voided, so nothing stops a payment that completes now: never cancelled blind.
            if (in_array($afterStatus, ['canceled', 'incomplete_expired'], true)) {
                return (string) ($after->latest_invoice->status ?? '') === 'paid' ? 'paid' : 'gone';
            }
            Log::warning('Pay link attempt had no open invoice to void; left for the next run.', ['subscription' => $subscriptionId]);

            return 'failed';
        }

        // Ended by the site, not cancelled by a member (Billing → Cancellations, the "canceled" email).
        // Only now: its invoice is void, so nothing can be paid on it any more.
        CancellationLog::siteEnds($subscriptionId);

        if ($afterStatus === 'incomplete') {
            try {
                $stripe->subscriptions->cancel($subscriptionId, []);
            } catch (Throwable $e) {
                // Its invoice is void, so nothing can be paid on it: an end refused is fine.
                Log::info('Pay link attempt was not cancelled after its void.', ['subscription' => $subscriptionId, 'error' => class_basename($e)]);
            }
        }

        $card = self::idOf($intent->payment_method ?? null);
        if ($card !== '') {
            rescue(fn () => $stripe->paymentMethods->detach($card, []), null, false);
        }

        return 'retired';
    }

    /**
     * The sweep's look at a PAYING row's unpaid attempt: 'paid' (finish it), 'retired' or 'none'
     * (nothing unpaid is left), or 'wait' (processing, or it could not be let go now).
     */
    private function letGo(PayLink $link): string
    {
        $held = $this->linkSubscriptions($link, false);
        if (in_array($held['state'], ['live', 'paid_cancelled'], true)) {
            return 'paid';
        }

        $outcome = 'none';
        foreach ($held['incomplete'] as $old) {
            $retired = $this->retire((string) $old->id);
            if ($retired === 'paid') {
                return 'paid';
            }
            if (in_array($retired, ['pending', 'failed'], true)) {
                return 'wait';
            }
            $outcome = 'retired';
        }

        // Nothing unpaid is left on the link: its stored id no longer names an attempt.
        if (filled($link->stripe_subscription_id)) {
            $link->forceFill(['stripe_subscription_id' => null])->save();
        }

        return $outcome;
    }

    /**
     * An attempt the bank can still complete without us: its payment waits on the bank's check, is
     * on its way or was taken, or cannot be read now. One refused, or never confirmed, cannot.
     */
    private function mayStillComplete(object $subscription): bool
    {
        $intent = rescue(fn () => $this->intentOf($subscription), null, false);

        return $intent === null || in_array((string) ($intent->status ?? ''), ['requires_action', 'processing', 'succeeded'], true);
    }

    /**
     * The cards that pay the link's live subscriptions: the row's own, and, when more than one is
     * live or the live one is not the attempt the row named ($named), the card of each live one
     * (so no renewal is left without its card). Null while any of them cannot be known: then no
     * card goes.
     *
     * @param  array<string, mixed>  $held
     * @return list<string>|null
     */
    private function paidCards(PayLink $link, array $held, string $named): ?array
    {
        $keep = array_values(array_filter([trim((string) $link->stripe_payment_method_id)]));
        if ($keep === []) {
            return null;
        }
        if ((int) $held['count'] <= 1 && (string) ($held['sub']->id ?? '') === $named) {
            return $keep;
        }

        foreach ($held['live'] as $live) {
            $intent = rescue(fn () => $this->intentOf($live), null, false);
            $card = self::idOf($intent->payment_method ?? null);
            if ($card === '') {
                return null;
            }
            $keep[] = $card;
        }

        return array_values(array_unique($keep));
    }

    /**
     * The cards on the link's customer go, all of them or all but those named: a card never stays
     * with a customer that is not its owner's.
     *
     * @param  list<string>  $keep
     */
    private function detachCards(PayLink $link, array $keep = []): void
    {
        $customerId = trim((string) $link->stripe_customer_id);
        if ($customerId === '') {
            return;
        }

        $stripe = Cashier::stripe();
        $cards = $stripe->paymentMethods->all(['customer' => $customerId, 'type' => 'card', 'limit' => 100]);
        foreach ((array) ($cards->data ?? []) as $card) {
            $cardId = (string) $card->id;
            if (in_array($cardId, $keep, true)) {
                continue;
            }
            $stripe->paymentMethods->detach($cardId, []);
        }
    }

    /** The stored attempt, cleared once it was let go (compare and clear). */
    private function clearSubscription(PayLink $link, string $subscriptionId, string $retired): void
    {
        if (in_array($retired, ['retired', 'gone'], true) && (string) $link->stripe_subscription_id === $subscriptionId) {
            $link->forceFill(['stripe_subscription_id' => null])->save();
        }
    }

    /** A second live subscription of this link on a claimed row (not the member's own later checkout). */
    private function flagSecondSubscription(PayLink $link, string $type, object $object): void
    {
        $subscriptionId = str_starts_with($type, 'invoice.') ? StripeInvoice::subscriptionId($object) : (string) ($object->id ?? '');
        if ($subscriptionId === '' || $subscriptionId === (string) $link->stripe_subscription_id) {
            return;
        }

        $subscription = str_starts_with($type, 'customer.subscription.')
            ? $object
            : Cashier::stripe()->subscriptions->retrieve($subscriptionId, []);
        if ((string) ($subscription->metadata->listen_pay_link_id ?? '') !== (string) $link->id
            || ! in_array((string) ($subscription->status ?? ''), self::LIVE, true)) {
            return;
        }

        if ($link->reason !== 'two_subscriptions') {
            $link->forceFill(['reason' => 'two_subscriptions'])->save();
            Log::error('Pay link has two paid subscriptions.', ['pay_link' => $link->id]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Small rules

    /** Why Pay or the email step cannot go on for this link now, or null. */
    private function linkState(PayLink $link): ?string
    {
        return match (true) {
            ! $this->links->enabled() => 'unavailable',
            in_array($link->status, PayLink::MONEY_TAKEN, true) => 'used',
            $link->status === PayLink::LOCKED => 'locked',
            ! $link->payable() => 'expired',
            default => null,
        };
    }

    /**
     * One more answer about whether an address has an account (the email step, Pay or the
     * hand-over to sign-in), or false once the link has given MAX_EMAIL_CHECKS of them.
     */
    private function countEmailCheck(PayLink $link): bool
    {
        if ((int) $link->email_checks >= self::MAX_EMAIL_CHECKS) {
            return false;
        }
        $link->increment('email_checks');

        return true;
    }

    /** What is wrong with an email for a new account, as a message, or null. */
    private function emailProblem(string $email): ?string
    {
        $email = trim($email);
        if ($email === '' || mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return (string) __('pay_link.errors.email');
        }
        if (NotDisposableEmail::isDisposable($email)) {
            return (string) __('ui.backend.auth_disposable_email');
        }
        if (! EmailVerificationMailer::canReceive($email)) {
            return (string) __('pay_link.errors.email');
        }

        return null;
    }

    /** Another link is paying with this email now, or was paid with it and waits for its account. */
    private function emailBusyElsewhere(PayLink $link, string $email): bool
    {
        return PayLink::query()
            ->where('id', '!=', $link->id)
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
            ->where(fn ($query) => $query->where('status', PayLink::PAID)
                ->orWhere(fn ($paying) => $paying->where('status', PayLink::PAYING)->where('touched_at', '>', now()->subMinutes(self::BINDING_MINUTES))))
            ->exists();
    }

    private function sweepFinish(PayLink $link): bool
    {
        try {
            return ($this->finish($link, 'sweep')['status'] ?? null) === 'claimed';
        } catch (Throwable $e) {
            $this->sweepFailed($link, 'finish', $e);

            return false;
        }
    }

    private function sweepFailed(PayLink $link, string $step, Throwable $e): void
    {
        Log::warning('Pay link sweep step failed.', ['pay_link' => $link->id, 'step' => $step, 'error' => class_basename($e)]);
    }

    /**
     * "listen-{host}-pay-link-{id}-{what}": the host's short hash keeps ids copied from live to
     * another server from ever sending live's keys.
     */
    private function idempotencyKey(PayLink $link, string $what): string
    {
        $host = substr(sha1((string) parse_url((string) config('app.url'), PHP_URL_HOST)), 0, 8);

        return 'listen-'.$host.'-pay-link-'.$link->id.'-'.$what;
    }

    private static function emailLockKey(string $email): string
    {
        return 'pay-link-email:'.sha1(mb_strtolower(trim($email)));
    }

    /** A decline the webhook counted that the paying page has not been told of yet. */
    private static function toldKey(PayLink $link): string
    {
        return 'pay-link-declined-told:'.$link->id;
    }

    private static function ipDeclinesKey(string $ip): string
    {
        return 'pay-link-declines-ip:'.hash('sha256', $ip);
    }

    /** A Stripe id, whether the field holds the id or the expanded object. */
    private static function idOf(mixed $value): string
    {
        return is_object($value) ? (string) ($value->id ?? '') : trim((string) $value);
    }
}
