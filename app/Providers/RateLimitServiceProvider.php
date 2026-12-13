<?php

namespace App\Providers;

use App\Models\ApiKey;
use App\Models\User;
use App\Support\Api\ApiPlanAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Named rate limiters for the public entry points that had none: sign-in and
 * sign-up (password guessing, bot signups), the contact form and a new
 * email-confirmation link (inbox flooding), the browser-extension API (key
 * guessing, runaway clients) and the pay link page (card testing).
 *
 * Limits are generous for real people; a blocked request gets the same kind of
 * response the page already handles (form error or JSON message), not a bare 429 page.
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => [
            // Guessing one account's password from many places.
            Limit::perMinute(10)->by('login-email:'.strtolower(trim((string) $request->input('email'))))
                ->response($this->formResponse()),
            // One place trying many accounts.
            Limit::perMinute(30)->by('login-ip:'.$request->ip())->response($this->formResponse()),
        ]);

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by('register-ip:'.$request->ip())->response($this->formResponse()),
            Limit::perHour(30)->by('register-ip-hour:'.$request->ip())->response($this->formResponse()),
        ]);

        // Phone and Firebase/Google sign-in endpoints (JSON).
        RateLimiter::for('auth-bridge', fn (Request $request) => [
            Limit::perMinute(15)->by('auth-bridge:'.$request->ip())->response($this->formResponse()),
        ]);

        // A new email-confirmation link: a few an hour for each member and for
        // each network address, so the button cannot flood anyone's inbox.
        RateLimiter::for('verify-email', fn (Request $request) => [
            Limit::perHour(3)->by('verify-email-user:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response($this->verifyEmailResponse()),
            Limit::perHour(10)->by('verify-email-ip:'.$request->ip())->response($this->verifyEmailResponse()),
        ]);

        // A password reset link: a few an hour for each address and for each network
        // address, so the page cannot flood anyone's inbox or be used to try many addresses.
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perHour(5)->by('password-reset-email:'.strtolower(trim((string) $request->input('email'))))
                ->response($this->passwordResetResponse()),
            Limit::perHour(20)->by('password-reset-ip:'.$request->ip())->response($this->passwordResetResponse()),
        ]);

        // Pay links (PayLinkController): no account is needed, so each step is limited by network address,
        // and the steps that try an email or a card also by link (card testing, address guessing). Always
        // the request's own address, never a forwarding header a script can change with each request.
        RateLimiter::for('pay-link-email', fn (Request $request) => [
            Limit::perMinute(5)->by('pay-link-email-ip:'.$request->ip())->response($this->formResponse()),
            Limit::perHour(30)->by('pay-link-email-ip-hour:'.$request->ip())->response($this->formResponse()),
            Limit::perHour(20)->by('pay-link-email-link:'.sha1((string) $request->route('token')))->response($this->formResponse()),
        ]);
        RateLimiter::for('pay-link-pay', fn (Request $request) => [
            Limit::perMinute(5)->by('pay-link-pay-ip:'.$request->ip())->response($this->formResponse()),
            Limit::perHour(20)->by('pay-link-pay-ip-hour:'.$request->ip())->response($this->formResponse()),
            Limit::perHour(10)->by('pay-link-pay-link:'.sha1((string) $request->route('token')))->response($this->formResponse()),
        ]);
        RateLimiter::for('pay-link-finish', fn (Request $request) => [
            Limit::perMinute(40)->by('pay-link-finish-ip:'.$request->ip())->response($this->formResponse()),
        ]);

        // A member's own card payments and card checks (checkout, free trial, new card, packs, extra
        // credits): a few a minute and an hour for each member, so nobody can test stolen cards through
        // the site. The step after the bank's check (trial confirm, saving the new card) is counted on
        // its own, so a card the bank has just approved is never stopped on its way in.
        RateLimiter::for('billing-card', function (Request $request) {
            $step = $request->routeIs('billing.trial.confirm', 'billing.payment-method') ? 'finish' : 'start';
            $by = 'billing-card-'.$step.':'.($request->user()?->getAuthIdentifier() ?? $request->ip());

            return [
                Limit::perMinute(6)->by($by)->response($this->formResponse()),
                Limit::perHour(20)->by($by.':hour')->response($this->formResponse()),
            ];
        });

        RateLimiter::for('contact', fn (Request $request) => [
            Limit::perMinutes(10, 5)->by('contact:'.$request->ip())->response($this->formResponse()),
            Limit::perDay(30)->by('contact-day:'.$request->ip())->response($this->formResponse()),
        ]);

        // Browser extension API: keyed by the API key's hash when present, else the IP.
        // Generous enough for polling job status from several tabs.
        RateLimiter::for('extension-api', function (Request $request) {
            $key = $request->header('X-Listen-Key') ?? $request->header('X-API-Key') ?? $request->input('api_key');
            $by = is_string($key) && trim($key) !== ''
                ? 'ext-key:'.User::hashApiKey(trim($key))
                : 'ext-ip:'.$request->ip();

            return [
                Limit::perMinute(240)->by($by),
                Limit::perMinute(600)->by('ext-ip-all:'.$request->ip()),
            ];
        });

        // The studio's Generate (dashboard.queue and dashboard.generate together): far
        // more than a person clicks in a minute, so it only stops scripts and runaway
        // retries from piling up generations. The page counts down from the seconds
        // in the message, as for any refusal it shows.
        RateLimiter::for('studio-generate', fn (Request $request) => [
            Limit::perMinute(20)->by('studio-generate:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response(function (Request $request, array $headers) {
                    $message = __('ui.backend.generate_too_many_requests', ['seconds' => (int) ($headers['Retry-After'] ?? 60)]);

                    return $request->expectsJson()
                        ? response()->json(['ok' => false, 'message' => $message], 429, $headers)
                        : redirect()->route('dashboard')->with('error', $message);
                }),
        ]);

        // Developer API (/v1): for the member's whole account (all their keys
        // together, so more keys never mean more requests), at their plan's rate.
        // Generations and everything else (status checks, voices, history) have
        // separate allowances, so polling never uses up the generations. Runs
        // after the key is checked, so api_key and api_plan are on the request.
        RateLimiter::for('public-api', function (Request $request) {
            $apiKey = $request->attributes->get('api_key');
            if (! $apiKey instanceof ApiKey) {
                return Limit::perMinute(60)->by('v1-ip:'.$request->ip());
            }

            $plan = $request->attributes->get('api_plan');

            return in_array($request->route()?->getName(), ['v1.tts', 'v1.tts.async', 'v1.transcriptions.create'], true)
                ? Limit::perMinute(ApiPlanAccess::requestsPerMinute($plan))->by('v1-generate:'.$apiKey->user_id)
                : Limit::perMinute(ApiPlanAccess::readsPerMinute($plan))->by('v1-read:'.$apiKey->user_id);
        });

        // "Sign in with Listen" (routes/ai.php): apps registering themselves and
        // reading the OAuth documents, per address. An app does each a few times
        // per connection; a burst is a script.
        RateLimiter::for('mcp-oauth', fn (Request $request) => $request->isMethod('POST')
            ? Limit::perMinute(5)->by('mcp-oauth-register:'.$request->ip())
            : Limit::perMinute(30)->by('mcp-oauth:'.$request->ip()));
    }

    /**
     * In minutes: an hourly limit can mean a wait of up to an hour. The page
     * shows the message where it shows the result of a new link.
     */
    private function verifyEmailResponse(): \Closure
    {
        return function (Request $request, array $headers) {
            $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));
            $message = trans_choice('ui.verify_email.resend_too_many', $minutes, ['count' => $minutes]);

            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $message], 429, $headers);
            }

            return redirect()->back(fallback: route('demo.page'))
                ->with('verify_email_notice', ['type' => 'error', 'message' => $message]);
        };
    }

    /** In minutes, as for a new confirmation link, on the page that asks for the reset link. */
    private function passwordResetResponse(): \Closure
    {
        return function (Request $request, array $headers) {
            $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

            return redirect()->route('password.request')
                ->withInput($request->only('email'))
                ->withErrors(['email' => trans_choice('ui.reset_password.too_many', $minutes, ['count' => $minutes])]);
        };
    }

    private function formResponse(): \Closure
    {
        return function (Request $request, array $headers) {
            $seconds = (int) ($headers['Retry-After'] ?? 60);
            $message = __('ui.backend.auth_too_many_attempts', ['seconds' => $seconds]);

            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $message], 429, $headers);
            }

            // A pay link's "Sign in to continue" form: back on its own page, by name (its address
            // is never kept as the previous page, and the page sends only its origin as referrer).
            if ($request->routeIs('billing.pay-link.sign-in')) {
                return redirect()->route('billing.pay-link.show', ['token' => (string) $request->route('token')])
                    ->withErrors(['email' => $message, 'auth' => $message]);
            }

            return back()
                ->withInput($request->except(['password', 'password_confirmation', '_token']))
                ->withErrors(['email' => $message, 'auth' => $message]);
        };
    }
}
