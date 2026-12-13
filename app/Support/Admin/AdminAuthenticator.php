<?php

namespace App\Support\Admin;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use SensitiveParameter;

/**
 * The admin's second step: a 6-digit code from an authenticator app on their phone, asked
 * once per browser session before anything that only an admin can open (the /admin panel
 * and the admin-only addresses outside it), however they signed in (email, Google, Apple,
 * phone, or the admin's own sign-in page). Members never meet it.
 *
 * The secret and the recovery codes are kept on the user (App\Models\User, encrypted), and
 * the codes are checked by Filament's own app authentication (AppAuthentication), which also
 * refuses a code that was already used. A session that passed keeps a note of it
 * (self::SESSION) for 12 hours at most; signing out ends the session and the note with it.
 */
class AdminAuthenticator
{
    /** Where the session keeps that it passed: which admin, when, and for which secret. */
    public const SESSION = 'admin_authenticator.passed';

    /** The admin page (or admin file) asked for before the code: where to go back to after it. */
    public const INTENDED = 'admin_authenticator.intended';

    /** How long a passed session lasts, at most. */
    public const MAX_AGE_HOURS = 12;

    /** How many recovery codes are made at a time. */
    public const RECOVERY_CODES = 8;

    /** Tries allowed, per admin: 5 in a minute and 20 in an hour (setup, challenge and new recovery codes together). */
    public const TRIES_PER_MINUTE = 5;

    public const TRIES_PER_HOUR = 20;

    /** The pages that must stay open before the code: the code's own two pages and signing out. */
    public const OPEN_ROUTES = [
        'filament.admin.authenticator.set-up',
        'filament.admin.authenticator.challenge',
        'filament.admin.auth.logout',
    ];

    /** The code's own two pages, by route name. */
    public const SET_UP_ROUTE = 'filament.admin.authenticator.set-up';

    public const CHALLENGE_ROUTE = 'filament.admin.authenticator.challenge';

    /**
     * Tests only (Tests\TestCase): the hundreds of admin tests written before this step sign
     * an admin in directly. They are let through as if the code had been given; the tests of
     * this step itself turn it off. Never effective outside a test run.
     */
    private static bool $assumePassedInTests = false;

    public static function assumePassedInTests(bool $assume = true): void
    {
        self::$assumePassedInTests = $assume;
    }

    /**
     * Filament's app authentication, as this site uses it: one time step (30 seconds) of
     * clock difference either way, and 8 recovery codes.
     */
    public static function provider(): AppAuthentication
    {
        return AppAuthentication::make()
            ->recoverable()
            ->recoveryCodeCount(self::RECOVERY_CODES)
            ->codeWindow(1)
            ->brandName(config('app.name', 'Listen').' Admin');
    }

    /** Whether this account must give the code: admins only. */
    public static function appliesTo(mixed $user): bool
    {
        return $user instanceof User && $user->is_admin === true;
    }

    /**
     * Whether the database already has the two columns (their migration). The signed-in
     * user's row is read whole, so the column is among its attributes once it exists: no
     * extra query then. Until the migration has run, the step waits (the admin opens as
     * before), so a deploy never locks the owner out before the migration is run by hand.
     */
    public static function ready(User $user): bool
    {
        if (array_key_exists('app_authentication_secret', $user->getAttributes())) {
            return true;
        }
        if (! self::columnsExist()) {
            return false;
        }

        // An account object made in code rather than read from the database (the columns exist
        // but are not on it): read the two columns, so an app already set up is never missed.
        if (! $user->isDirty() && $user->exists) {
            $row = DB::table('users')->where('id', $user->getKey())
                ->first(['app_authentication_secret', 'app_authentication_recovery_codes']);
            if ($row !== null) {
                $user->setRawAttributes(array_merge($user->getAttributes(), (array) $row), true);
            }
        }

        return true;
    }

    /** Whether the two columns exist (asked once per request), for code without a signed-in user too. */
    public static function columnsExist(): bool
    {
        return once(fn (): bool => rescue(fn (): bool => Schema::hasColumn('users', 'app_authentication_secret')
            && Schema::hasColumn('users', 'app_authentication_recovery_codes'), false, false));
    }

    public static function hasSecret(User $user): bool
    {
        return self::ready($user) && $user->getAppAuthenticationSecret() !== null;
    }

    /**
     * Whether this request may go on to an admin page: not an admin (the page's own rules
     * apply), or an admin whose session gave the code in the last 12 hours.
     */
    public static function passes(Request $request, mixed $user): bool
    {
        if (! self::appliesTo($user)) {
            return true;
        }
        if (self::$assumePassedInTests && app()->runningUnitTests()) {
            return true;
        }
        if (! self::ready($user)) {
            return true;
        }
        if (! self::hasSecret($user)) {
            return false;
        }

        return self::sessionPassed($request, $user);
    }

    /** Whether this session gave the code for this admin and this secret, less than 12 hours ago. */
    public static function sessionPassed(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $note = $request->session()->get(self::SESSION);
        if (! is_array($note) || ! isset($note['user'], $note['at'], $note['key'])) {
            return false;
        }
        $secret = $user->getAppAuthenticationSecret();
        if ($secret === null || (int) $note['user'] !== (int) $user->getKey() || ! is_string($note['key'])
            || ! hash_equals(self::fingerprint($secret), $note['key'])) {
            return false;
        }
        $age = now()->getTimestamp() - (int) $note['at'];
        if ($age < 0 || $age >= self::MAX_AGE_HOURS * 3600) {
            $request->session()->forget(self::SESSION);

            return false;
        }

        return true;
    }

    /**
     * The code was right: the session keeps it, and gets a new id (so an id seen before the
     * code is worth nothing after it). The form's token stays, so the page still works.
     */
    public static function markPassed(Request $request, User $user): void
    {
        $secret = $user->getAppAuthenticationSecret();
        if ($secret === null || ! $request->hasSession()) {
            return;
        }
        $request->session()->put(self::SESSION, [
            'user' => (int) $user->getKey(),
            'at' => now()->getTimestamp(),
            'key' => self::fingerprint($secret),
        ]);
        $request->session()->migrate(true);
    }

    /** Remembers the admin page asked for (a plain page load only), to go back to after the code. */
    public static function rememberIntended(Request $request): void
    {
        if ($request->isMethod('GET') && ! $request->hasHeader('X-Livewire') && ! $request->expectsJson() && $request->hasSession()) {
            $request->session()->put(self::INTENDED, $request->getRequestUri());
        }
    }

    /** Where to go after the code: the page asked for (an address of this site only), else the admin's home. */
    public static function pullIntended(Request $request): string
    {
        $home = Filament::getPanel('admin')->getUrl() ?? url('/admin');
        $path = $request->hasSession() ? $request->session()->pull(self::INTENDED) : null;
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return $home;
        }

        return url($path);
    }

    /**
     * Counts one try. Returns the seconds to wait when this admin has already tried too often
     * (5 in a minute, 20 in an hour), in which case the code is not even looked at.
     */
    public static function tooManyTries(User $user): ?int
    {
        $minute = self::limiterKey($user, 'minute');
        $hour = self::limiterKey($user, 'hour');
        if (RateLimiter::tooManyAttempts($minute, self::TRIES_PER_MINUTE)) {
            return max(1, RateLimiter::availableIn($minute));
        }
        if (RateLimiter::tooManyAttempts($hour, self::TRIES_PER_HOUR)) {
            return max(1, RateLimiter::availableIn($hour));
        }
        RateLimiter::hit($minute, 60);
        RateLimiter::hit($hour, 3600);

        return null;
    }

    /** A plain sentence for the wait. */
    public static function waitMessage(int $seconds): string
    {
        $wait = $seconds >= 120 ? ceil($seconds / 60).' minutes' : $seconds.' seconds';

        return 'Too many tries. Wait '.$wait.', then try again.';
    }

    /** Whether $code is the app's current code for this admin; a code already used is refused. */
    public static function checkCode(User $user, #[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        $secret ??= $user->getAppAuthenticationSecret();
        if ($secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        return self::provider()->verifyCode($code, $secret, shouldPreventCodeReuse: true);
    }

    /** Whether $code is one of this admin's recovery codes; it is used up when it is. */
    public static function useRecoveryCode(User $user, #[SensitiveParameter] string $code): bool
    {
        $code = trim($code);
        // None left (all used, or none made): refused here, as older Filament versions would fail on it.
        if ($code === '' || strlen($code) > 64 || ($user->getAppAuthenticationRecoveryCodes() ?? []) === []) {
            return false;
        }

        return self::provider()->verifyRecoveryCode($code, $user);
    }

    /** How many recovery codes this admin has left. */
    public static function recoveryCodesLeft(User $user): int
    {
        return count($user->fresh()?->getAppAuthenticationRecoveryCodes() ?? []);
    }

    /**
     * New recovery codes for this admin: the old ones stop working. Returns the new codes in
     * plain text, to show once (only their hashes are kept).
     *
     * @return list<string>
     */
    public static function newRecoveryCodes(User $user): array
    {
        $provider = self::provider();
        $codes = array_values($provider->generateRecoveryCodes());
        $provider->saveRecoveryCodes($user, $codes);

        return $codes;
    }

    /** A line in the logs for each change to an admin's authenticator (never a code or the secret). */
    public static function log(string $what, User $user, array $context = []): void
    {
        Log::warning('Admin authenticator: '.$what, ['user_id' => (int) $user->getKey()] + $context);
    }

    private static function fingerprint(#[SensitiveParameter] string $secret): string
    {
        return substr(hash_hmac('sha256', $secret, (string) config('app.key')), 0, 32);
    }

    private static function limiterKey(User $user, string $window): string
    {
        return 'admin-authenticator:'.$window.':'.$user->getKey();
    }
}
