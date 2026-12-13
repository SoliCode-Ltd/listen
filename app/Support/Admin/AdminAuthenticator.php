<?php

namespace App\Support\Admin;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
 *
 * Setting an app up takes a one-time set-up code made on the server (admin:mfa-enrol, or
 * admin:mfa-reset), so holding the admin's session is not enough to put one's own app on.
 * After 10 wrong codes from the app in a row, codes from the app stop working until a
 * recovery code is used (or the reset is run); every wrong code is logged and counted, and
 * the admin is shown them. If the secret can no longer be read (the app key changed), the
 * admin cannot pass and is told to run the reset: never treated as "no app yet".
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

    /** Wrong codes from the app in a row after which codes from the app stop working (until a recovery code is used). */
    public const LOCK_AFTER_FAILURES = 10;

    /** How long a set-up code made on the server works. */
    public const ENROL_MINUTES = 30;

    /** Where the session keeps that the set-up code was given: which admin, and which code (a fingerprint of its hash). */
    public const ENROL_SESSION = 'admin_authenticator.enrol';

    /** Every column of this step: the step waits until the migration has added them all. */
    public const COLUMNS = [
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'app_authentication_failures',
        'app_authentication_failures_total',
        'app_authentication_failed_at',
        'app_authentication_enrol_code',
        'app_authentication_enrol_expires_at',
    ];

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
     * The server's own check scripts (scripts/support/staging_page_check.php and
     * admin_lists_check.php, run with php on the server's command line) open admin pages as
     * the admin, with no browser to give a code in. They turn this on for their own run.
     * Honoured on the command line only: never in a request a browser sends.
     */
    private static bool $openForServerChecks = false;

    public static function openForServerChecks(bool $open = true): void
    {
        self::$openForServerChecks = $open;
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
        $attributes = $user->getAttributes();
        if (array_key_exists('app_authentication_secret', $attributes) && array_key_exists('app_authentication_enrol_code', $attributes)) {
            return true;
        }
        if (! self::columnsExist()) {
            return false;
        }

        // An account object made in code rather than read from the database (the columns exist
        // but are not on it): read the two columns, so an app already set up is never missed.
        if (! $user->isDirty() && $user->exists) {
            $row = DB::table('users')->where('id', $user->getKey())->first(self::COLUMNS);
            if ($row !== null) {
                $user->setRawAttributes(array_merge($user->getAttributes(), (array) $row), true);
            }
        }

        return true;
    }

    /** Whether the two columns exist (asked once per request), for code without a signed-in user too. */
    public static function columnsExist(): bool
    {
        return once(fn (): bool => rescue(fn (): bool => Schema::hasColumns('users', self::COLUMNS), false, false));
    }

    /**
     * Whether an app is set up: the stored secret, as stored (still encrypted), so this never
     * fails, even when the secret can no longer be read. An unreadable secret still counts as
     * set up, so it never opens set-up to whoever holds the session.
     */
    public static function hasSecret(User $user): bool
    {
        if (! self::ready($user)) {
            return false;
        }
        $raw = $user->getAttributes()['app_authentication_secret'] ?? null;

        return is_string($raw) && $raw !== '';
    }

    /** The secret in plain text, or null when none is set up or it can no longer be read. */
    public static function secret(User $user): ?string
    {
        if (! self::hasSecret($user)) {
            return null;
        }
        try {
            return $user->getAppAuthenticationSecret();
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Whether an app is set up but its secret can no longer be read: the app key changed since
     * (rotated without keeping the old one, or this database copied to a server with another
     * key). Then no code can pass, and the reset (admin:mfa-reset) is the way back.
     */
    public static function unreadable(User $user): bool
    {
        return self::hasSecret($user) && self::secret($user) === null;
    }

    /** The recovery codes still unused (as hashes); none when they cannot be read. */
    public static function recoveryCodes(User $user): array
    {
        try {
            return $user->getAppAuthenticationRecoveryCodes() ?? [];
        } catch (DecryptException) {
            return [];
        }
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
        if (self::$openForServerChecks && app()->runningInConsole()) {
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
        $secret = self::secret($user);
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
        $secret = self::secret($user);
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
     *
     * The try is counted first and the count that comes back is compared, so tries sent at the
     * same moment cannot all slip under the limit together. A try turned away by the minute
     * limit is not counted in the hour's. (A cache that loses counts, such as the file store,
     * can still let a few more through: the lasting limit of 10 wrong codes in a row, kept in
     * the database, holds whatever the cache does.)
     */
    public static function tooManyTries(User $user): ?int
    {
        $minute = self::limiterKey($user, 'minute');
        if (RateLimiter::increment($minute, 60) > self::TRIES_PER_MINUTE) {
            return max(1, RateLimiter::availableIn($minute));
        }
        $hour = self::limiterKey($user, 'hour');
        if (RateLimiter::increment($hour, 3600) > self::TRIES_PER_HOUR) {
            return max(1, RateLimiter::availableIn($hour));
        }

        return null;
    }

    /**
     * Takes one try of a code from the app out of the lasting limit, before the code is looked
     * at: false once 10 wrong codes in a row were given (codes from the app are then off until
     * a recovery code is used). One statement that counts only while under the limit, so tries
     * sent at the same moment cannot pass it together, whatever the cache. A right code gives
     * its try back (codeRight).
     */
    public static function takeCodeTry(User $user): bool
    {
        return DB::table('users')->where('id', $user->getKey())
            ->where(fn ($query) => $query->whereNull('app_authentication_failures')
                ->orWhere('app_authentication_failures', '<', self::LOCK_AFTER_FAILURES))
            ->update(['app_authentication_failures' => DB::raw('COALESCE(app_authentication_failures, 0) + 1')]) === 1;
    }

    /** Whether codes from the app are off: 10 wrong codes in a row. */
    public static function codesLocked(User $user): bool
    {
        return self::failuresInARow($user) >= self::LOCK_AFTER_FAILURES;
    }

    /** Wrong codes from the app given in a row (since the last right code or recovery code). */
    public static function failuresInARow(User $user): int
    {
        return (int) DB::table('users')->where('id', $user->getKey())->value('app_authentication_failures');
    }

    /**
     * A wrong code (from the app, a recovery code, or the set-up code): counted in all, with
     * its time, and logged (who, where it was typed, from which address; never the code).
     * A wrong code from the app also keeps the try it took (takeCodeTry), so it counts in a row.
     */
    public static function codeWrong(User $user, string $where, bool $fromTheApp, ?Request $request = null): void
    {
        $request ??= request();
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_failures_total' => DB::raw('COALESCE(app_authentication_failures_total, 0) + 1'),
            'app_authentication_failed_at' => now(),
        ]);
        $inARow = self::failuresInARow($user);
        self::log('wrong code', $user, [
            'where' => $where,
            'in_a_row' => $inARow,
            'ip' => $request->ip(),
        ]);
        if ($fromTheApp && $inARow >= self::LOCK_AFTER_FAILURES) {
            self::log('codes from the app turned off after '.self::LOCK_AFTER_FAILURES.' wrong codes in a row', $user, ['ip' => $request->ip()]);
        }
    }

    /**
     * A right code from the app ($tookATry) or a right recovery code: the count in a row starts
     * again (codes from the app work again). Returns how many wrong codes from the app had been
     * given in a row before it, to tell the admin.
     */
    public static function codeRight(User $user, bool $tookATry): int
    {
        $before = max(0, self::failuresInARow($user) - ($tookATry ? 1 : 0));
        DB::table('users')->where('id', $user->getKey())->update(['app_authentication_failures' => 0]);

        return $before;
    }

    /** The wrong codes given in all, and the last one's time, for the admin to see. */
    public static function failureSummary(User $user): array
    {
        // Before the migration: none (MySQL refuses a column that is not there yet).
        if (! self::columnsExist()) {
            return ['in_a_row' => 0, 'total' => 0, 'last' => null];
        }
        $row = DB::table('users')->where('id', $user->getKey())
            ->first(['app_authentication_failures', 'app_authentication_failures_total', 'app_authentication_failed_at']);

        return [
            'in_a_row' => (int) ($row->app_authentication_failures ?? 0),
            'total' => (int) ($row->app_authentication_failures_total ?? 0),
            'last' => isset($row->app_authentication_failed_at) ? Carbon::parse($row->app_authentication_failed_at) : null,
        ];
    }

    /**
     * A new one-time set-up code for this admin (from the server: admin:mfa-enrol or
     * admin:mfa-reset), working for 30 minutes; an earlier one stops working. Only its hash is
     * kept. Returns the code in plain text, to print once.
     */
    public static function issueEnrolCode(int $userId): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 16; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        DB::table('users')->where('id', $userId)->update([
            'app_authentication_enrol_code' => Hash::make($code),
            'app_authentication_enrol_expires_at' => now()->addMinutes(self::ENROL_MINUTES),
        ]);

        return implode('-', str_split($code, 4));
    }

    /**
     * Whether $code is this admin's set-up code, still within its 30 minutes. Returns the
     * fingerprint of the code it matched (kept in the session until the app is confirmed), or
     * null; 'none' when no set-up code is waiting at all.
     */
    public static function checkEnrolCode(User $user, #[SensitiveParameter] string $code): ?string
    {
        $row = DB::table('users')->where('id', $user->getKey())
            ->first(['app_authentication_enrol_code', 'app_authentication_enrol_expires_at']);
        $hash = $row->app_authentication_enrol_code ?? null;
        $until = $row->app_authentication_enrol_expires_at ?? null;
        if (! is_string($hash) || $hash === '' || $until === null || Carbon::parse($until)->isPast()) {
            return 'none';
        }
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
        if ($code === '' || strlen($code) > 64 || ! Hash::check($code, $hash)) {
            return null;
        }

        return self::enrolFingerprint($hash);
    }

    /** Whether the set-up code noted in this session is still the admin's waiting one, within its 30 minutes. */
    public static function enrolStillValid(User $user, ?string $fingerprint): bool
    {
        if (! is_string($fingerprint) || $fingerprint === '') {
            return false;
        }
        $row = DB::table('users')->where('id', $user->getKey())
            ->first(['app_authentication_enrol_code', 'app_authentication_enrol_expires_at']);
        $hash = $row->app_authentication_enrol_code ?? null;
        $until = $row->app_authentication_enrol_expires_at ?? null;

        return is_string($hash) && $hash !== '' && $until !== null
            && ! Carbon::parse($until)->isPast()
            && hash_equals(self::enrolFingerprint($hash), $fingerprint);
    }

    /** The set-up code noted in this session for this admin (its fingerprint), if any. */
    public static function enrolNoted(Request $request, User $user): ?string
    {
        $note = $request->hasSession() ? $request->session()->get(self::ENROL_SESSION) : null;

        return is_array($note) && (int) ($note['user'] ?? 0) === (int) $user->getKey() && is_string($note['code'] ?? null)
            ? $note['code']
            : null;
    }

    /** Where a log line says a browser session is, without the session's id itself (which would let one take it over). */
    public static function sessionTrace(Request $request): array
    {
        return [
            'ip' => $request->ip(),
            'session' => $request->hasSession() ? substr(hash('sha256', $request->session()->getId()), 0, 16) : null,
            'browser' => mb_substr((string) $request->userAgent(), 0, 160),
        ];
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
        $secret ??= self::secret($user);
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
        if ($code === '' || strlen($code) > 64 || self::recoveryCodes($user) === []) {
            return false;
        }

        try {
            return self::provider()->verifyRecoveryCode($code, $user);
        } catch (DecryptException) {
            return false;
        }
    }

    /** How many recovery codes this admin has left. */
    public static function recoveryCodesLeft(User $user): int
    {
        $fresh = $user->fresh();

        return $fresh instanceof User ? count(self::recoveryCodes($fresh)) : 0;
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

    private static function enrolFingerprint(string $hash): string
    {
        return substr(hash_hmac('sha256', $hash, (string) config('app.key')), 0, 32);
    }

    private static function limiterKey(User $user, string $window): string
    {
        return 'admin-authenticator:'.$window.':'.$user->getKey();
    }
}
