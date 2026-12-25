<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CaptureReferralVisit;
use App\Http\Requests\Auth\PhoneAuthBridgeRequest;
use App\Models\Plan;
use App\Models\User;
use App\Rules\CanBeEmailed;
use App\Rules\NotDisposableEmail;
use App\Services\Auth\AppleSignIn;
use App\Services\Auth\AuthSettingsService;
use App\Services\Auth\FirstJoin;
use App\Services\Auth\MemberSignIn;
use App\Services\Auth\MemberSignUp;
use App\Services\Auth\PhoneAuthBridgeService;
use App\Services\BlockedUserService;
use App\Services\MultiAccountEnforcementService;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralQualificationService;
use App\Services\Referral\ReferralService;
use App\Support\Auth\DeviceCookie;
use App\Support\Auth\SignUpContext;
use App\Support\Auth\SignUpGuard;
use App\Support\InApp\InApp;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class AuthController extends Controller
{
    /** "Sign in with Apple" on the website: the one-time value, kept in the visitor's session. */
    private const APPLE_WEB_NONCE = 'apple_web.nonce';

    /** ...and what waits in the cache between Apple's page and this site: the question, then the answer. */
    private const APPLE_WEB_STATE = 'listen:apple_web_state:';

    private const APPLE_WEB_TICKET = 'listen:apple_web_ticket:';

    public function __construct(
        private readonly PlanAccessService $planAccessService,
        private readonly BlockedUserService $blockedUserService,
        private readonly AuthSettingsService $authSettings,
        private readonly PhoneAuthBridgeService $phoneAuthBridge,
        private readonly MultiAccountEnforcementService $multiAccountEnforcement,
        private readonly ReferralService $referralService,
        private readonly MemberSignUp $memberSignUp,
        private readonly MemberSignIn $memberSignIn,
    ) {}

    private function bindReferralFromRequest(Request $request, User $user): void
    {
        try {
            $code = trim((string) $request->cookie(CaptureReferralVisit::COOKIE_NAME, ''));
            if ($code === '') {
                $this->referralService->ensureProfile($user);

                return;
            }

            $this->referralService->attachReferrerOnRegister($user, $code, $request);
            // A campaign that rewards the sign-up itself decides it now (the abuse guard
            // can hold it for review); other steps are decided when they happen.
            app(ReferralQualificationService::class)->evaluate($user, 'signup');
            Cookie::queue(
                Cookie::forget(CaptureReferralVisit::COOKIE_NAME)
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to bind referral on registration.', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Where a member lands after signing in or up: the page they were heading
     * to, else the dashboard, whatever their plan.
     */
    private function landingAfterSignIn(Request $request, User $user): string
    {
        $dashboard = route('dashboard');
        $intended = (string) $request->session()->pull('url.intended', $dashboard);
        if (str_contains($intended, '/admin') && ! $user->is_admin) {
            $intended = $dashboard;
        }

        // The free demo page's work is done in the dashboard now. A visit that began before that may
        // still be heading to its address: the dashboard in the same language, in one step.
        if (preg_match('#^(?:/(ar|en))?/demo/?$#', (string) parse_url($intended, PHP_URL_PATH), $old) === 1) {
            return isset($old[1]) ? AppShellController::localized('dashboard', $old[1]) : $dashboard;
        }

        return $intended;
    }

    public function showLogin()
    {
        $request = request();
        $response = response()->view('auth.login', [
            'authSettings' => $this->authSettings->authUiPayload(),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return DeviceCookie::attach($request, $response);
    }

    public function login(Request $request)
    {
        if (! $this->authSettings->emailEnabled()) {
            return back()->withErrors([
                'auth' => __('ui.backend.auth_email_disabled'),
            ]);
        }

        // The length first, and stop there: checking a very long "address" ties up the server.
        $credentials = $request->validate([
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $remember = (bool) ($credentials['remember'] ?? false);
        unset($credentials['remember']);

        if (! Auth::attempt($credentials, $remember)) {
            return back()->withErrors([
                'email' => __('ui.backend.auth_invalid_credentials'),
            ])->onlyInput('email');
        }

        $user = Auth::user();
        if ($this->blockedUserService->isBlocked($user)) {
            Auth::logout();

            return back()
                ->with('blocked_notice', $this->blockedUserService->noticePayload($user))
                ->onlyInput('email');
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            Auth::logout();

            return back()
                ->with('blocked_notice', $this->blockedUserService->noticePayload($user))
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        $intended = $this->landingAfterSignIn($request, Auth::user());

        return DeviceCookie::attach($request, redirect()->to($intended));
    }

    public function showRegister()
    {
        $request = request();
        $this->rememberChosenPlan($request);
        $response = response()->view('auth.register', [
            'authSettings' => $this->authSettings->authUiPayload(),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return DeviceCookie::attach($request, $response);
    }

    /**
     * A visitor who picked a paid plan on the pricing page signs up first: its checkout
     * is where they land after, whether they sign up, sign in or use Google.
     */
    private function rememberChosenPlan(Request $request): void
    {
        // From the Agents pages: straight to creating an agent after signing up.
        if ($request->query('next') === 'agents') {
            $request->session()->put('url.intended', route('voice-agents.create'));

            return;
        }
        $slug = $request->query('plan');
        $slug = is_string($slug) ? trim($slug) : '';
        if ($slug === '') {
            // From the main button of the home, pricing and samples pages, or a friend's invitation: the
            // studio, where the free characters are, and not a checkout they opened before and left.
            if ($request->query('next') === 'studio' || filled($request->query('ref'))) {
                $request->session()->put('url.intended', route('dashboard'));
            }

            return;
        }
        $plan = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->where('slug', $slug)->first();
        if ($plan === null) {
            return;
        }

        $cycle = $request->query('billing_cycle') === 'yearly' ? 'yearly' : 'monthly';
        $parameters = ['plan' => $plan->slug, 'billing_cycle' => $cycle];
        // A way to pay by hand chosen before signing up (the pay link page's Egypt line): the
        // checkout opens with it chosen. Only these two; anything else is left out.
        $method = $request->query('payment_method');
        if (is_string($method) && in_array($method, ['instapay', 'vodafone_cash'], true)) {
            $parameters['payment_method'] = $method;
        }
        $request->session()->put('url.intended', route('billing.page', $parameters));
    }

    public function register(Request $request)
    {
        if (! $this->authSettings->emailEnabled()) {
            return back()->withErrors([
                'auth' => __('ui.backend.auth_email_disabled'),
            ]);
        }

        // The length first, and stop there: checking a very long "address" ties up the server.
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['bail', 'required', 'string', 'max:255', 'email', 'unique:users,email', new NotDisposableEmail, new CanBeEmailed],
            // The sign-up page asks for the password once, with a way to see it. A page that still
            // sends a second copy (one opened before this, or kept by a browser) has it checked.
            'password' => array_merge(['required', 'string', 'min:8'], $request->has('password_confirmation') ? ['confirmed'] : []),
        ]);

        // Asked before the account is made: whether its confirmation link goes out by itself, or
        // waits for the member to ask for it (a script's sign-up, or a network already waiting).
        $linkWaits = SignUpGuard::holds($request);

        $user = $this->memberSignUp->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ], SignUpContext::fromRequest($request, app()->getLocale()));

        // Signed in on the spot, unless the check for accounts made on one browser blocks it.
        if (! $this->memberSignIn->complete($request, $user)) {
            return DeviceCookie::attach(
                $request,
                redirect()->route('login')
                    ->with('blocked_notice', $this->blockedUserService->noticePayload($user))
            );
        }

        // The link that confirms the address, before the first free demo, in the page's
        // language. It goes out after the reply, so sign-up never waits for the mail
        // server; if it fails, that is logged and the member can send a new one.
        // Held back by the sign-up guard, the page the member lands on has the button that sends it.
        if ($linkWaits === null) {
            $this->memberSignUp->sendConfirmation($user, app()->getLocale());
        } else {
            Log::info(SignUpGuard::LOG_LINE, ['user_id' => $user->id, 'reason' => $linkWaits]);
        }

        $intended = $this->landingAfterSignIn($request, $user);

        return DeviceCookie::attach($request, redirect()->to($intended));
    }

    public function redirectToGoogle()
    {
        if (! $this->authSettings->googleEnabled()) {
            return redirect()->route('login')->withErrors([
                'auth' => __('ui.backend.auth_google_disabled'),
            ]);
        }

        if (! config('services.google.client_id') || ! config('services.google.client_secret')) {
            return redirect()->route('login')->withErrors([
                'email' => __('ui.backend.auth_social_not_configured'),
            ]);
        }

        return $this->googleProvider()
            ->scopes(['openid', 'profile', 'email'])
            ->redirect();
    }

    public function handleGoogleCallback(Request $request)
    {
        if (! $this->authSettings->googleEnabled()) {
            return redirect()->route('login')->withErrors([
                'auth' => __('ui.backend.auth_google_disabled'),
            ]);
        }

        $deviceId = DeviceCookie::idFrom($request);

        try {
            $googleUser = $this->googleProvider()->user();
        } catch (InvalidStateException) {
            return redirect()->route('login')->withErrors([
                'email' => __('ui.backend.auth_social_session_expired'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Social OAuth callback failed.', [
                'message' => $exception->getMessage(),
                'exception' => get_class($exception),
            ]);

            return redirect()->route('login')->withErrors([
                'email' => __('ui.backend.auth_social_failed'),
            ]);
        }

        $email = trim((string) $googleUser->getEmail());
        // Google reports whether it verified the address; never match an account by an unverified one.
        $emailVerified = $googleUser->user['email_verified'] ?? $googleUser->user['verified_email'] ?? null;
        if ($email === '' || $emailVerified === false || $emailVerified === 'false') {
            return redirect()->route('login')->withErrors([
                'email' => __('ui.backend.auth_social_no_email'),
            ]);
        }

        $googleId = (string) $googleUser->getId();
        $avatar = $googleUser->getAvatar();

        $user = User::query()->where('google_id', $googleId)->first();

        // Joining this Google identity to an account that already has the
        // address needs Google to say outright that it verified the address.
        // Without that claim it may only sign in its own account or make a new one.
        if (! $user) {
            $user = User::query()->where('email', $email)->first();

            if ($user && filter_var($emailVerified, FILTER_VALIDATE_BOOLEAN) !== true) {
                return redirect()->route('login')->withErrors([
                    'email' => __('ui.backend.auth_social_unverified_email'),
                ]);
            }
        }

        if (! $user) {
            $name = trim((string) ($googleUser->getName() ?: $googleUser->getNickname() ?: __('ui.backend.auth_social_default_name')));
            $payload = [
                'name' => $name,
                'email' => $email,
                'password' => Hash::make(Str::password(32)),
                'google_id' => $googleId,
                'google_avatar' => is_string($avatar) ? $avatar : null,
                'email_verified_at' => now(),
                'registration_ip' => $request->ip(),
                'registration_device_id' => $deviceId,
                'last_seen_device_id' => $deviceId,
            ];

            $user = User::create($payload);
            $justCreated = true;
        } else {
            // Joined to Google for the first time: an account a pay link made, or one whose email was
            // never confirmed, is taken back from whoever else may hold it first (FirstJoin).
            FirstJoin::before($user);
            $user->update([
                'google_id' => $user->google_id ?: $googleId,
                // A new picture the column cannot hold keeps the one the member has.
                'google_avatar' => User::avatarThatFits($avatar) ?? $user->google_avatar,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ]);
            $justCreated = false;
        }

        $this->attachFreePlanIfMissing($user);

        if ($justCreated) {
            $this->bindReferralFromRequest($request, $user);
        }

        if ($this->blockedUserService->isBlocked($user)) {
            return DeviceCookie::attach(
                $request,
                redirect()
                    ->route('login')
                    ->with('blocked_notice', $this->blockedUserService->noticePayload($user))
            );
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            return DeviceCookie::attach(
                $request,
                redirect()
                    ->route('login')
                    ->with('blocked_notice', $this->blockedUserService->noticePayload($user))
            );
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $intended = $this->landingAfterSignIn($request, $user);

        return DeviceCookie::attach($request, redirect()->to($intended));
    }

    public function firebaseGoogleAuthenticate(PhoneAuthBridgeRequest $request)
    {
        if (! $this->authSettings->firebaseGoogleEnabled()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.auth_firebase_google_disabled'),
            ], 403);
        }

        try {
            $user = $this->phoneAuthBridge->resolveUserFromGoogleIdToken((string) $request->string('id_token'), $request->ip());
        } catch (\Throwable $exception) {
            Log::warning('Firebase Google auth bridge failed.', [
                'message' => $exception->getMessage(),
                'exception' => get_class($exception),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.auth_firebase_google_failed'),
            ], 422);
        }

        if ($this->blockedUserService->isBlocked($user)) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $intended = $this->landingAfterSignIn($request, $user);

        return DeviceCookie::attach($request, response()->json([
            'ok' => true,
            'redirect' => $intended,
        ]));
    }

    /**
     * "Sign in with Apple" in the iPhone app: the phone signed the member in and
     * the page passes on Apple's signed token (App\Services\Auth\AppleSignIn).
     * The same steps as the other sign-ins from there on.
     */
    public function appleAuthenticate(Request $request, AppleSignIn $apple)
    {
        // Offered inside the iPhone app only, and only where it is switched on.
        if (! InApp::onIphone($request) || ! InApp::offersSocialSignIn($request)) {
            return response()->json(['ok' => false, 'message' => __('app.signin.apple_failed')], 403);
        }

        $data = $request->validate([
            'identity_token' => ['required', 'string', 'max:8192'],
            'authorization_code' => ['nullable', 'string', 'max:2048'],
            'given_name' => ['nullable', 'string', 'max:80'],
            'family_name' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            // The nonce is good for one sign-in.
            $claims = $apple->verify($data['identity_token'], (string) $request->session()->pull(AppleSignIn::NONCE_SESSION, ''));
        } catch (\Throwable $exception) {
            Log::warning('Sign in with Apple failed.', ['message' => $exception->getMessage(), 'ip' => $request->ip()]);

            return response()->json(['ok' => false, 'message' => __('app.signin.apple_failed')], 422);
        }

        $deviceId = DeviceCookie::idFrom($request);
        $user = User::query()->where('apple_id', $claims['sub'])->first();

        // Joining this Apple identity to an account that already has the address needs Apple
        // to say it verified the address (it does, for its own and its relay addresses).
        if (! $user && $claims['email'] !== null && $claims['email_verified']) {
            $user = User::query()->where('email', $claims['email'])->first();
        }

        if (! $user) {
            if ($claims['email'] === null || ! $claims['email_verified'] || User::query()->where('email', $claims['email'])->exists()) {
                return response()->json(['ok' => false, 'message' => __('ui.backend.auth_social_no_email')], 422);
            }
            // Apple gives the name once, on the first sign-in, and only through the phone.
            $name = trim(($data['given_name'] ?? '').' '.($data['family_name'] ?? '')) ?: __('ui.backend.auth_social_default_name');
            $user = User::create([
                'name' => $name,
                'email' => $claims['email'],
                'password' => Hash::make(Str::password(32)),
                'email_verified_at' => now(),
                'registration_ip' => $request->ip(),
                'registration_device_id' => $deviceId,
                'last_seen_device_id' => $deviceId,
            ]);
            $justCreated = true;
        } else {
            // Joined to Apple for the first time: an account a pay link made, or one whose email was
            // never confirmed, is taken back from whoever else may hold it first (FirstJoin).
            FirstJoin::before($user);
            $justCreated = false;
        }

        $user->forceFill([
            'apple_id' => $user->apple_id ?: $claims['sub'],
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->attachFreePlanIfMissing($user);
        if ($justCreated) {
            $this->bindReferralFromRequest($request, $user);
        }

        if ($this->blockedUserService->isBlocked($user)) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        // Kept so that deleting the account can tell Apple to forget the link (MemberAccountDeletion).
        $refreshToken = $apple->refreshTokenFor((string) ($data['authorization_code'] ?? ''));
        if ($refreshToken !== null) {
            $user->forceFill(['apple_refresh_token' => $refreshToken])->save();
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        return DeviceCookie::attach($request, response()->json([
            'ok' => true,
            'redirect' => $this->landingAfterSignIn($request, $user),
        ]));
    }

    /**
     * "Sign in with Apple" on the website, in browsers (the iPhone app has its own, above): off to
     * Apple's page with a one-time value kept in this browser's session. Apple answers with a
     * form post from its own site (appleWebCallback), which brings no session cookie; the answer
     * waits there under a ticket, and appleWebFinish, back in this browser's session, signs the
     * member in. The same person is the same Apple id here and in the app: the same account.
     */
    public function appleWebRedirect(Request $request)
    {
        if (! AppleSignIn::offersOnWeb($request)) {
            return redirect()->route('login');
        }

        $nonce = Str::random(40);
        $state = Str::random(40);
        $request->session()->put(self::APPLE_WEB_NONCE, $nonce);
        Cache::put(self::APPLE_WEB_STATE.hash('sha256', $state), [
            'nonce' => $nonce,
            'locale' => app()->getLocale() === 'ar' ? 'ar' : 'en',
        ], now()->addMinutes(15));

        return redirect()->away(AppleSignIn::ISSUER.'/auth/authorize?'.http_build_query([
            'client_id' => AppleSignIn::webClientId(),
            'redirect_uri' => AppleSignIn::webReturnUrl($request),
            'response_type' => 'code id_token',
            'response_mode' => 'form_post',
            'scope' => 'name email',
            'state' => $state,
            'nonce' => $nonce,
        ], '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Apple's answer, posted from Apple's page (no session, no form token: see the route). The
     * token is checked here; the account is found or made in appleWebFinish.
     */
    public function appleWebCallback(Request $request, AppleSignIn $apple)
    {
        $state = (string) $request->input('state', '');
        $asked = $state !== '' ? Cache::pull(self::APPLE_WEB_STATE.hash('sha256', $state)) : null;
        if (! is_array($asked) || ! is_string($asked['nonce'] ?? null)) {
            return $this->appleWebTicket('en', ['outcome' => 'expired', 'nonce' => '']);
        }
        $locale = ($asked['locale'] ?? 'en') === 'ar' ? 'ar' : 'en';

        // Closing Apple's page is not a failure: back to the sign-in page, saying nothing.
        if ($request->filled('error')) {
            return $this->appleWebTicket($locale, ['outcome' => 'cancelled', 'nonce' => $asked['nonce']]);
        }

        try {
            $claims = $apple->verify((string) $request->input('id_token', ''), $asked['nonce'], AppleSignIn::webClientId());
        } catch (\Throwable $exception) {
            Log::warning('Sign in with Apple on the website failed.', ['message' => $exception->getMessage(), 'ip' => $request->ip()]);

            return $this->appleWebTicket($locale, ['outcome' => 'failed', 'nonce' => $asked['nonce']]);
        }

        // Apple gives the name once, on the first sign-in.
        $person = json_decode((string) $request->input('user', ''), true);
        $name = is_array($person)
            ? Str::limit(trim(trim((string) ($person['name']['firstName'] ?? '')).' '.trim((string) ($person['name']['lastName'] ?? ''))), 160, '')
            : '';

        return $this->appleWebTicket($locale, [
            'outcome' => 'signed',
            'nonce' => $asked['nonce'],
            'claims' => $claims,
            'name' => $name,
            // Kept so that deleting the account can tell Apple to forget the link (MemberAccountDeletion).
            'refresh' => $apple->refreshTokenFor((string) $request->input('code', ''), AppleSignIn::webClientId()),
        ]);
    }

    /** The answer waits two minutes under a one-time ticket; the browser carries the ticket to appleWebFinish. */
    private function appleWebTicket(string $locale, array $answer)
    {
        $ticket = Str::random(48);
        Cache::put(self::APPLE_WEB_TICKET.hash('sha256', $ticket), $answer, now()->addMinutes(2));

        return redirect()->to(url('/'.$locale.'/auth/apple/finish').'?ticket='.$ticket, 303);
    }

    /** Back in the browser's session: the account Apple's answer names, found or made, signed in. */
    public function appleWebFinish(Request $request)
    {
        $ticket = (string) $request->query('ticket', '');
        $answer = $ticket !== '' ? Cache::pull(self::APPLE_WEB_TICKET.hash('sha256', $ticket)) : null;
        $nonce = (string) $request->session()->pull(self::APPLE_WEB_NONCE, '');

        // Only the browser that went to Apple finishes its sign-in.
        if (! is_array($answer) || $nonce === '' || ! hash_equals($nonce, (string) ($answer['nonce'] ?? ''))) {
            return redirect()->route('login')->withErrors(['email' => __('ui.backend.auth_social_session_expired')]);
        }
        if (($answer['outcome'] ?? '') === 'cancelled') {
            return redirect()->route('login');
        }
        if (($answer['outcome'] ?? '') !== 'signed' || ! is_array($answer['claims'] ?? null)) {
            return redirect()->route('login')->withErrors(['email' => __('app.signin.apple_failed')]);
        }

        /** @var array{sub:string,email:?string,email_verified:bool} $claims */
        $claims = $answer['claims'];
        $deviceId = DeviceCookie::idFrom($request);
        $user = User::query()->where('apple_id', $claims['sub'])->first();

        // Joining this Apple identity to an account that already has the address needs Apple
        // to say it verified the address (it does, for its own and its relay addresses).
        if (! $user && $claims['email'] !== null && $claims['email_verified']) {
            $user = User::query()->where('email', $claims['email'])->first();
        }

        if (! $user) {
            if ($claims['email'] === null || ! $claims['email_verified'] || User::query()->where('email', $claims['email'])->exists()) {
                return redirect()->route('login')->withErrors(['email' => __('ui.backend.auth_social_no_email')]);
            }
            $user = User::create([
                'name' => ($answer['name'] ?? '') !== '' ? $answer['name'] : __('ui.backend.auth_social_default_name'),
                'email' => $claims['email'],
                'password' => Hash::make(Str::password(32)),
                'email_verified_at' => now(),
                'registration_ip' => $request->ip(),
                'registration_device_id' => $deviceId,
                'last_seen_device_id' => $deviceId,
            ]);
            $justCreated = true;
        } else {
            // Joined to Apple for the first time: an account a pay link made, or one whose email was
            // never confirmed, is taken back from whoever else may hold it first (FirstJoin).
            FirstJoin::before($user);
            $justCreated = false;
        }

        $user->forceFill([
            'apple_id' => $user->apple_id ?: $claims['sub'],
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->attachFreePlanIfMissing($user);
        if ($justCreated) {
            $this->bindReferralFromRequest($request, $user);
        }

        if ($this->blockedUserService->isBlocked($user)) {
            return DeviceCookie::attach($request, redirect()->route('login')->with('blocked_notice', $this->blockedUserService->noticePayload($user)));
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            return DeviceCookie::attach($request, redirect()->route('login')->with('blocked_notice', $this->blockedUserService->noticePayload($user)));
        }

        if (is_string($answer['refresh'] ?? null) && $answer['refresh'] !== '') {
            $user->forceFill(['apple_refresh_token' => AppleSignIn::WEB_TOKEN_PREFIX.$answer['refresh']])->save();
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        return DeviceCookie::attach($request, redirect()->to($this->landingAfterSignIn($request, $user)));
    }

    public function phoneAuthenticate(PhoneAuthBridgeRequest $request)
    {
        if (! $this->authSettings->phoneEnabled()) {
            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.auth_phone_disabled'),
            ], 403);
        }

        try {
            $user = $this->phoneAuthBridge->resolveUserFromIdToken((string) $request->string('id_token'), $request->ip());
        } catch (\Throwable $exception) {
            Log::warning('Firebase phone auth bridge failed.', [
                'message' => $exception->getMessage(),
                'exception' => get_class($exception),
                'ip' => $request->ip(),
                'intent' => (string) $request->string('intent'),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.auth_phone_verification_failed'),
            ], 422);
        }

        if ($this->blockedUserService->isBlocked($user)) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        $this->memberSignIn->stampLoginIp($user, $request);

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            return response()->json([
                'ok' => false,
                'message' => $this->blockedUserService->messageFor($user),
                'blocked_notice' => $this->blockedUserService->noticePayload($user),
            ], 403);
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $intended = $this->landingAfterSignIn($request, $user);

        return DeviceCookie::attach($request, response()->json([
            'ok' => true,
            'redirect' => $intended,
        ]));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function attachFreePlanIfMissing(User $user): void
    {
        $this->planAccessService->ensureFreePlanForUser($user);
    }

    private function googleProvider()
    {
        $provider = Socialite::driver('google');
        $verifySsl = (bool) config('services.google.verify_ssl', true);

        if (! $verifySsl) {
            $provider->setHttpClient(new GuzzleClient(['verify' => false]));
        }

        return $provider;
    }
}
