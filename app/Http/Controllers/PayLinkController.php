<?php

namespace App\Http\Controllers;

use App\Models\PayLink;
use App\Models\User;
use App\Services\Auth\MemberSignIn;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\PayLinks;
use App\Services\LocalizedPricingService;
use App\Support\Auth\DeviceCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The page a "Pay now" link from Listen's own agents opens (/{ar|en}/pay/{token}): the plan
 * at today's price, an email (or the phone's wallet), a card, and, once Stripe says the plan
 * is paid, the account made for that email and the payer signed in on the spot.
 *
 * It only shows and answers: the payment, the account and every guard live in
 * App\Services\Billing\PayLinkCheckout. Opening the page writes nothing and creates nothing
 * at Stripe, since chat apps fetch links for their previews and links get forwarded. The
 * browser that pressed Pay is known by a value kept in its session, whose hash is on the
 * link (session_hash): only that browser sees the account's email or may change it.
 *
 * Until the pay_links table exists (its migration is run by hand after the files go up),
 * every link is "missing"; while the feature is switched off (listen.pay_links.enabled),
 * a link that is not paid yet shows "unavailable". Inside the apps the routes are never
 * served (billing.* names, InApp::sellsRoute).
 */
class PayLinkController extends Controller
{
    /** The paying browser's one-time value, kept in its session: pay_links.{id} => nonce. Its sha256 is on the row (session_hash). */
    private const SESSION = 'pay_links.';

    public function __construct(
        private readonly PayLinks $links,
        private readonly PayLinkCheckout $checkout,
        private readonly MemberSignIn $signIn,
        private readonly LocalizedPricingService $pricing,
    ) {}

    /** The page, in the state the link and this browser are in. GET writes nothing (only the device cookie). */
    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return $this->page($request, 'missing', null, [], 404);
        }

        // The browser that paid: its own account, once, or what became of the payment.
        if ($this->isPayer($request, $link)) {
            if ($link->status === PayLink::CLAIMED) {
                $user = $link->user;
                if ($user instanceof User && Auth::check() && (int) Auth::id() === (int) $user->id) {
                    return $this->page($request, 'success', $link, [
                        'account' => ['email' => (string) $user->email],
                        'canChange' => $this->canChange($request, $link, $user),
                    ]);
                }
                // GET never signs anyone in: the page posts finish once, which does.
                if ($user instanceof User && ! Auth::check() && $this->checkout->payerMaySignIn($link, $user)) {
                    return $this->page($request, 'success', $link, [
                        'account' => ['email' => (string) $user->email],
                        'needsSignIn' => true,
                    ]);
                }

                return $this->page($request, 'used', $link);
            }
            if ($link->status === PayLink::UNCLAIMED) {
                return $this->page($request, 'unclaimed', $link);
            }
            if ($link->status === PayLink::PAID) {
                return $this->page($request, 'pending', $link);
            }
        }

        // A member who is signed in pays from their own account's checkout: never a second account.
        if (Auth::check()) {
            return redirect()->to($this->checkoutUrl($link))->withHeaders($this->privateHeaders());
        }

        if (in_array($link->status, PayLink::MONEY_TAKEN, true)) {
            return $this->page($request, 'used', $link);
        }
        if ($link->status === PayLink::LOCKED) {
            return $this->page($request, 'locked', $link);
        }
        if (! $link->payable()) {
            return $this->page($request, 'expired', $link);
        }
        if (! $this->links->enabled()) {
            return $this->page($request, 'unavailable', $link);
        }

        $context = $this->pricing->resolveCountryContext($request);
        $quote = $this->links->quote((string) $link->plan_slug, (string) $link->billing_cycle, $context, $this->locale());
        if ($quote === null) {
            return $this->page($request, 'unavailable', $link);
        }

        return $this->page($request, 'pay', $link, [
            'quote' => $quote,
            'stripeKey' => (string) config('services.stripe.key', ''),
            // The wallet shows the amount the card is charged in, so only for a dollar charge (as the checkout).
            'walletCents' => strtoupper((string) ($quote['charge_currency'] ?? '')) === 'USD' ? (int) $quote['base_usd_cents'] : 0,
            'egypt' => $this->egypt($link, $context),
            'prefill' => $this->isPayer($request, $link) ? (string) $link->email : '',
        ]);
    }

    /** The email step: a new account, or an email that already has one (then: sign in). */
    public function email(Request $request, string $token): JsonResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return $this->json(['ok' => false, 'state' => 'missing'], 404);
        }
        if (Auth::check()) {
            return $this->json(['ok' => false, 'state' => 'signed_in', 'redirect' => $this->checkoutUrl($link)], 409);
        }
        $email = $this->validEmail($request);
        if ($email === null) {
            return $this->emailError();
        }

        $result = $this->checkout->checkEmail($link, $email);
        $status = (string) ($result['status'] ?? 'error');

        return match ($status) {
            'new', 'existing' => $this->json(['ok' => true, 'state' => $status]),
            'invalid' => $this->emailError($result['message'] ?? null),
            'too_many' => $this->json(['ok' => false, 'message' => $this->tooMany()], 429),
            'expired', 'locked', 'used', 'unavailable' => $this->json(['ok' => false, 'state' => $status, 'message' => $this->stateMessage($status)], 410),
            default => $this->json(['ok' => false, 'message' => __('pay_link.errors.generic')], 422),
        };
    }

    /**
     * "Sign in to continue" (a form): the sign-in page with the email filled in, and the plan's
     * checkout waiting after it (url.intended, set by PayLinkCheckout::handOver).
     */
    public function signIn(Request $request, string $token): RedirectResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return redirect()->route('billing.pay-link.show', ['token' => $token]);
        }
        if (Auth::check()) {
            return redirect()->to($this->checkoutUrl($link));
        }
        $email = $this->validEmail($request);
        // The form is on the page only while the link can be paid: a link switched off, paid,
        // locked or expired is shown as it stands, and nothing is written to it.
        if ($email !== null && $this->acceptsPayment($link) && $this->checkout->handOver($link, $request, $email)) {
            return redirect()->route('login')->withInput(['email' => $email]);
        }

        return redirect()->route('billing.pay-link.show', ['token' => $token]);
    }

    /** Pay: the card (or the wallet's card) for the email given. */
    public function pay(Request $request, string $token): JsonResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return $this->json(['ok' => false, 'state' => 'missing'], 404);
        }
        if (Auth::check()) {
            return $this->json(['ok' => false, 'state' => 'signed_in', 'redirect' => $this->checkoutUrl($link)], 409);
        }

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'max:255'],
            'payment_method' => ['required', 'string', 'starts_with:pm_', 'max:255'],
            'quote' => ['required', 'string', 'size:40'],
            'amount' => ['required', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:120'],
            'wallet' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $validator->errors()->has('email')
                ? $this->emailError()
                : $this->json(['ok' => false, 'message' => __('pay_link.errors.generic')], 422);
        }
        $input = $validator->validated();
        $input['email'] = trim((string) $input['email']);
        $input['amount'] = (int) $input['amount'];
        $input['wallet'] = (bool) ($input['wallet'] ?? false);
        $input['name'] = isset($input['name']) ? (string) $input['name'] : null;

        $result = $this->checkout->pay($link, $request, $input, $this->sessionHash($request, $link));

        return $this->answer($request, $link, $result, false);
    }

    /** After the bank's check, or while the payment is going through: the server decides from Stripe. */
    public function finish(Request $request, string $token): JsonResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return $this->json(['ok' => false, 'state' => 'missing'], 404);
        }

        // Only the browser that paid is given anything of the payment; any other gets "used".
        $sessionHash = $this->isPayer($request, $link) ? $this->sessionHash($request, $link) : '';
        $result = $this->checkout->finishFromBrowser($link, $sessionHash, $request->ip());

        return $this->answer($request, $link, $result, true);
    }

    /** Change: the payer, signed in as the account this payment made, corrects a mistyped email. */
    public function changeEmail(Request $request, string $token): JsonResponse
    {
        $link = $this->link($token);
        if ($link === null) {
            return $this->json(['ok' => false, 'state' => 'missing'], 404);
        }
        $user = $request->user();
        if (! $user instanceof User || ! $this->isPayer($request, $link) || (int) $user->id !== (int) $link->user_id) {
            return $this->json(['ok' => false, 'state' => 'closed', 'message' => __('pay_link.change_closed')], 403);
        }
        $email = $this->validEmail($request);
        if ($email === null) {
            return $this->emailError();
        }

        $result = $this->checkout->changeEmail($link, $user, $email, $request);
        $status = (string) ($result['status'] ?? 'error');

        return match ($status) {
            'changed' => $this->json([
                'ok' => true,
                'account' => ['email' => (string) ($result['email'] ?? $email)],
                'message' => __('pay_link.change_done', ['email' => $this->isolate((string) ($result['email'] ?? $email))]),
            ]),
            'invalid' => $this->emailError($result['message'] ?? null),
            'taken' => $this->json(['ok' => false, 'field' => 'email', 'message' => __('pay_link.change_taken')], 422),
            'closed' => $this->json(['ok' => false, 'state' => 'closed', 'message' => __('pay_link.change_closed')], 403),
            default => $this->json(['ok' => false, 'message' => __('pay_link.errors.generic')], 422),
        };
    }

    /**
     * One answer for Pay and for finish, from what PayLinkCheckout decided. A paid link is
     * shown as paid only to the browser that paid it, and signs that browser in once, soon after,
     * and only into the account as it was made (PayLinkCheckout::payerMaySignIn).
     */
    private function answer(Request $request, PayLink $link, array $result, bool $fromFinish): JsonResponse
    {
        $status = (string) ($result['status'] ?? 'error');

        $response = match ($status) {
            'claimed' => $this->claimed($request, $link, $result),
            'requires_action' => $this->json(array_filter([
                'ok' => false,
                'requires_action' => true,
                'client_secret' => (string) ($result['client_secret'] ?? ''),
                // From finish: the bank's check was left open (the window was closed). Nothing was charged.
                'message' => $fromFinish ? __('pay_link.bank_not_done') : null,
            ], fn ($value) => $value !== null), 402),
            'pending' => $this->json(['ok' => false, 'state' => 'pending', 'message' => __('pay_link.pending')], 202),
            'declined' => $this->declined($link, $result),
            'price_changed' => $this->priceChanged($result),
            'price_unconfirmed' => $this->json(['ok' => false, 'state' => 'price_unconfirmed', 'message' => __('pay_link.price_unconfirmed')], 409),
            'existing' => $this->json(['ok' => false, 'state' => 'existing'], 409),
            'busy', 'busy_email' => $this->json(['ok' => false, 'state' => $status, 'message' => __('pay_link.'.$status)], 409),
            'invalid' => $this->emailError($result['message'] ?? null),
            'invalid_card' => $this->json(['ok' => false, 'message' => (string) ($result['message'] ?? __('ui.backend.billing_only_cards_supported'))], 422),
            'unclaimed' => $this->json(['ok' => false, 'state' => 'unclaimed', 'message' => __('pay_link.unclaimed_body')]),
            'used' => $this->json(['ok' => false, 'state' => 'used'], 403),
            'expired', 'locked', 'unavailable' => $this->json(['ok' => false, 'state' => $status, 'message' => $this->stateMessage($status)], 410),
            'too_many' => $this->json(['ok' => false, 'message' => $this->tooMany()], 429),
            'not_paid' => $this->json(['ok' => false, 'state' => 'not_paid'], 409),
            default => $this->json(['ok' => false, 'message' => __('pay_link.errors.generic')], 422),
        };

        return DeviceCookie::attach($request, $response);
    }

    /** The account is made and the plan is on: who may see it, and the payer's one sign-in. */
    private function claimed(Request $request, PayLink $link, array $result): JsonResponse
    {
        // As the service left it (the session it is bound to, its one sign-in).
        $link->refresh();
        $user = $result['user'] ?? null;
        if (! $user instanceof User) {
            $user = $link->user;
        }
        if (! $user instanceof User) {
            return $this->json(['ok' => false, 'state' => 'used'], 403);
        }

        if (Auth::check() && (int) Auth::id() === (int) $user->id) {
            return $this->success($request, $link, $user, true);
        }

        if (! Auth::check() && $this->isPayer($request, $link) && $this->checkout->payerMaySignIn($link, $user)) {
            // The session keeps the payer's value across the new session id (regenerate migrates it).
            if ($this->signIn->complete($request, $user)) {
                $this->checkout->markSignedIn($link);

                return $this->success($request, $link, $user, true);
            }

            // The rules for accounts made on one browser stopped it, as they would on sign-up.
            return $this->success($request, $link, $user, false);
        }

        // Another browser, an hour gone, the one sign-in used, or an account taken over since.
        return $this->json(['ok' => false, 'state' => 'used'], 403);
    }

    private function success(Request $request, PayLink $link, User $user, bool $signedIn): JsonResponse
    {
        return $this->json([
            'ok' => true,
            'state' => 'success',
            'account' => ['email' => (string) $user->email],
            'plan' => ['name' => $this->planName($link), 'cycle' => (string) $link->billing_cycle],
            'can_change' => $signedIn && $this->canChange($request, $link, $user),
            'signed_in' => $signedIn,
            'studio_url' => route('dashboard'),
            // Signing in starts a new session and its form token: the page sends this one next (Change).
            'csrf' => $request->session()->token(),
        ]);
    }

    private function declined(PayLink $link, array $result): JsonResponse
    {
        $kind = (string) ($result['decline'] ?? 'refused');
        $key = 'ui.billing.decline_'.$kind;

        return $this->json([
            'ok' => false,
            'state' => 'declined',
            'decline' => $kind,
            'message' => __(Lang::has($key) ? $key : 'ui.billing.decline_refused'),
            'locked' => (bool) ($result['locked'] ?? ($link->fresh()?->status === PayLink::LOCKED)),
        ], 422);
    }

    /** The offer or the price changed since the page opened: the new price, and nothing charged. */
    private function priceChanged(array $result): JsonResponse
    {
        $quote = is_array($result['quote'] ?? null) ? $result['quote'] : [];
        $amount = (string) ($quote['amount_formatted'] ?? '');

        return $this->json([
            'ok' => false,
            'state' => 'price_changed',
            'message' => __('pay_link.price_changed', ['amount' => $this->isolate($amount)]),
            'quote' => $this->quoteForPage($quote),
        ], 409);
    }

    /**
     * What the page's script is given of a quote. The fingerprint goes back with Pay unchanged,
     * so the price shown is the price charged.
     *
     * @return array<string, mixed>
     */
    public static function quoteForPage(array $quote): array
    {
        $cents = (int) ($quote['base_usd_cents'] ?? 0);

        return [
            'fingerprint' => (string) ($quote['fingerprint'] ?? ''),
            'base_usd_cents' => $cents,
            'amount_formatted' => (string) ($quote['amount_formatted'] ?? ''),
            'offer' => isset($quote['offer']) && $quote['offer'] !== '' ? (string) $quote['offer'] : null,
            'original_formatted' => isset($quote['original_formatted']) && $quote['original_formatted'] !== '' ? (string) $quote['original_formatted'] : null,
            'is_converted' => (bool) ($quote['is_converted'] ?? false),
            'wallet_cents' => strtoupper((string) ($quote['charge_currency'] ?? '')) === 'USD' ? $cents : 0,
        ];
    }

    /**
     * Renders the page in one state, with the headers every state carries: never kept by a
     * cache, never indexed, and the address (it holds the token) never sent on as a referrer.
     */
    private function page(Request $request, string $state, ?PayLink $link, array $data = [], int $status = 200): Response
    {
        $locale = $this->locale();
        $planName = $link !== null ? $this->planName($link) : '';

        $response = response()->view('pay-link.show', array_merge([
            'state' => $state,
            'locale' => $locale,
            'token' => $link !== null ? (string) $request->route('token') : '',
            'planName' => $planName,
            'cycle' => $link !== null && $link->billing_cycle === 'yearly' ? 'yearly' : 'monthly',
            'title' => $link !== null && $planName !== '' ? __('pay_link.title', ['plan' => $planName]) : __('pay_link.missing_title'),
            'quote' => null,
            'stripeKey' => '',
            'walletCents' => 0,
            'egypt' => null,
            'prefill' => '',
            'account' => null,
            'canChange' => false,
            'needsSignIn' => false,
        ], $data), $status);

        $response->headers->add($this->privateHeaders());

        return DeviceCookie::attach($request, $response);
    }

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            // Never the path (it holds the token), not even to the site itself; Stripe's frames still get the origin.
            'Referrer-Policy' => 'strict-origin',
        ];
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store, private']);
    }

    private function emailError(?string $message = null): JsonResponse
    {
        return $this->json(['ok' => false, 'field' => 'email', 'message' => $message ?: __('pay_link.errors.email')], 422);
    }

    /** The email sent, trimmed, or null when there is none to check. The service judges whether it is valid. */
    private function validEmail(Request $request): ?string
    {
        $email = $request->input('email');
        if (! is_string($email)) {
            return null;
        }
        $email = trim($email);

        return $email !== '' && mb_strlen($email) <= 255 ? $email : null;
    }

    /** A link's own guards (attempts, declines, email checks) have no countdown to give. */
    private function tooMany(): string
    {
        return __('ui.auth.phone_too_many_requests');
    }

    private function stateMessage(string $state): string
    {
        return __('pay_link.'.$state.'_body');
    }

    /** The link, while its table exists; a token of the wrong shape never reaches here (the route's pattern). */
    private function link(string $token): ?PayLink
    {
        return PayLink::ready() ? PayLink::findByToken($token) : null;
    }

    /** The link is in the page's pay state: switched on, and not paid, locked or expired (as the service's own steps check). */
    private function acceptsPayment(PayLink $link): bool
    {
        return $this->links->enabled()
            && ! in_array($link->status, PayLink::MONEY_TAKEN, true)
            && $link->status !== PayLink::LOCKED
            && $link->payable();
    }

    /** The checkout for the link's plan, where a signed-in member pays (or changes plan) as usual. */
    private function checkoutUrl(PayLink $link): string
    {
        return route('billing.page', ['plan' => (string) $link->plan_slug, 'billing_cycle' => (string) $link->billing_cycle]);
    }

    /**
     * For visitors in Egypt where InstaPay or Vodafone Cash are on: one line to sign up and pay
     * that way in the checkout, the method chosen already. It names only the ways that are
     * switched on, by the checkout's own names for them (the owner approved naming them here).
     *
     * @return array{url: string, text: string}|null
     */
    private function egypt(PayLink $link, array $context): ?array
    {
        if (strtoupper((string) ($context['country_code'] ?? '')) !== 'EG') {
            return null;
        }
        $methods = array_values($this->pricing->enabledManualMethods('EG'));
        if ($methods === []) {
            return null;
        }

        return [
            'url' => route('register', [
                'plan' => (string) $link->plan_slug,
                'billing_cycle' => (string) $link->billing_cycle,
                'payment_method' => (string) $methods[0],
            ]),
            'text' => __('pay_link.egypt', ['methods' => implode(' '.__('pay_link.or').' ', array_map(
                static fn (string $method): string => __('ui.billing.payment_method_'.$method), $methods))]),
        ];
    }

    /** Change is offered only while it would be allowed (PayLinkCheckout::changeEmail checks it again). */
    private function canChange(Request $request, PayLink $link, User $user): bool
    {
        return $this->isPayer($request, $link)
            && Auth::check() && (int) Auth::id() === (int) $user->id
            && $link->status === PayLink::CLAIMED
            && (bool) $link->created_account
            && (int) $link->user_id === (int) $user->id
            && $user->email_verified_at === null
            && blank($user->google_id) && blank($user->apple_id)
            && (int) $link->email_changes < PayLinkCheckout::MAX_EMAIL_CHANGES;
    }

    private function planName(PayLink $link): string
    {
        $plan = $link->plan;
        $name = $plan !== null ? (string) ($plan->getLocalizedName($this->locale()) ?: $plan->name) : '';

        return $name !== '' ? $name : Str::headline((string) $link->plan_slug);
    }

    private function locale(): string
    {
        return app()->getLocale() === 'ar' ? 'ar' : 'en';
    }

    /** An email or an amount inside a sentence keeps its own direction in Arabic. */
    private function isolate(string $text): string
    {
        return "\u{2066}".$text."\u{2069}";
    }

    /** Makes the browser's one-time value for this link (POSTs only: opening the page makes none). */
    private function nonce(Request $request, PayLink $link): string
    {
        $key = self::SESSION.$link->id;
        $nonce = $request->session()->get($key);
        if (! is_string($nonce) || $nonce === '') {
            $nonce = Str::random(40);
            $request->session()->put($key, $nonce);
        }

        return $nonce;
    }

    private function sessionHash(Request $request, PayLink $link): string
    {
        return hash('sha256', $this->nonce($request, $link));
    }

    /** This browser is the one that pressed Pay on this link. */
    private function isPayer(Request $request, PayLink $link): bool
    {
        if (! filled($link->session_hash) || ! $request->hasSession()) {
            return false;
        }
        $nonce = $request->session()->get(self::SESSION.$link->id);

        return is_string($nonce) && $nonce !== '' && hash_equals((string) $link->session_hash, hash('sha256', $nonce));
    }
}
