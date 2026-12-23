<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Keeps scripts that make accounts on the sign-up form from sending the site's email.
 *
 * Every new email-and-password account is sent a link that confirms its address
 * (App\Services\Auth\EmailVerificationMailer). A script that makes accounts with addresses
 * nobody has turns each of those links into a bounce, and the mailbox the site sends from is
 * closed for a day after ten of them (it was, on 22 and 23 December 2026: a script made about
 * two hundred accounts from a handful of network addresses).
 *
 * So the link goes out by itself only to a sign-up that looks like a person's, and from a
 * network that is not already waiting on one:
 * - the form was filled in a browser: the page's script copies a value the form was drawn
 *   with, turned round, into a hidden field on the first key, touch or click and on sending.
 *   A script that only posts the form's fields sends none;
 * - not sent faster than a person can type a name, an address and a password;
 * - the network block the request came from (the 256 neighbouring addresses) made no other
 *   email account in the last day that has not confirmed its address yet. Replayed on the
 *   sign-ups of 20 November to 23 December 2026 this stops 195 of the script's 201 links and
 *   22 of 402 of everyone else's.
 *
 * Nobody is refused. Otherwise the account is made and signed in exactly as before; only the
 * link waits, and the page the member lands on says so and has the button that sends it
 * (ui.verify_email.notice_body_unsent, "Send me a confirmation link"). A person presses it;
 * a script that never opens a page does not.
 *
 * Each link held back is written to the log with its reason and the member's id, never the
 * address (scripts/support/email_check.php counts them).
 *
 * LISTEN_SIGNUP_GUARD=false turns all of it off: every sign-up is sent its link, as before.
 */
final class SignUpGuard
{
    /** The hidden field of the sign-up form that its script fills. */
    public const FIELD = 'form_ready';

    /** Nobody types a name, an address and a password faster than this. */
    public const MIN_SECONDS = 2;

    /** How far back the network's other accounts are looked at. */
    public const NETWORK_HOURS = 24;

    /** This many accounts of the network still waiting to confirm, and the next link waits too. */
    public const NETWORK_WAITING = 1;

    /** The log line of a link held back, with its reason and the member's id. */
    public const LOG_LINE = 'The confirmation link waits for the member to ask for it.';

    public const NO_FORM = 'no_form';

    public const NO_SCRIPT = 'no_script';

    public const TOO_FAST = 'too_fast';

    public const NETWORK = 'network';

    private const SESSION_VALUE = 'signup_guard.value';

    private const SESSION_DRAWN = 'signup_guard.drawn_at';

    /**
     * Tests only (Tests\TestCase): the sign-up tests written before this guard post the form
     * without opening its page. They are sent their link as before; the guard's own tests turn
     * this off. Never effective outside a test run.
     */
    private static bool $assumePassedInTests = false;

    public static function assumePassedInTests(bool $assume = true): void
    {
        self::$assumePassedInTests = $assume;
    }

    public static function enabled(): bool
    {
        return (bool) config('listen.signup.guard', true);
    }

    /**
     * Called where the sign-up form is drawn: remembers when, and gives the value the form
     * carries for its script (the same for every form of one visit, so a second tab of the
     * page never spoils the first).
     */
    public static function draw(Request $request): string
    {
        if (! $request->hasSession()) {
            return '';
        }
        $session = $request->session();
        $value = (string) $session->get(self::SESSION_VALUE, '');
        if ($value === '') {
            $value = Str::random(32);
            $session->put(self::SESSION_VALUE, $value);
        }
        $session->put(self::SESSION_DRAWN, now()->getTimestamp());

        return $value;
    }

    /** What the form's script puts in the hidden field: the value turned round. */
    public static function expected(string $value): string
    {
        return strrev($value);
    }

    /**
     * Why this sign-up's link waits for the member to ask for it, or null when it goes out by
     * itself. Asked before the account is made, so the network's count is of the others.
     */
    public static function holds(Request $request): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        if (self::$assumePassedInTests && app()->runningUnitTests()) {
            return null;
        }

        // A fault in the check never stands in the way of a sign-up: the link then goes out as before.
        return rescue(
            fn () => self::formProblem($request) ?? (self::networkIsWaiting((string) $request->ip()) ? self::NETWORK : null),
            null,
        );
    }

    /** What is wrong with how the form came in, or null. */
    private static function formProblem(Request $request): ?string
    {
        $session = $request->hasSession() ? $request->session() : null;
        $value = (string) ($session?->get(self::SESSION_VALUE, '') ?? '');
        $drawn = (int) ($session?->get(self::SESSION_DRAWN, 0) ?? 0);
        // The form's page was never opened in this visit.
        if ($value === '' || $drawn <= 0) {
            return self::NO_FORM;
        }

        $sent = $request->input(self::FIELD);
        if (! is_string($sent) || $sent === '' || ! hash_equals(self::expected($value), $sent)) {
            return self::NO_SCRIPT;
        }

        return now()->getTimestamp() - $drawn < self::MIN_SECONDS ? self::TOO_FAST : null;
    }

    /**
     * Whether the network block of this address already made an email account in the last day
     * that has not confirmed its address. Accounts made with Google, Apple or a phone number
     * are confirmed when they are made, so they never count.
     */
    public static function networkIsWaiting(string $ip): bool
    {
        $block = self::block($ip);
        if ($block === null) {
            return false;
        }

        $waiting = User::query()
            ->where('created_at', '>=', now()->subHours(self::NETWORK_HOURS))
            ->whereNull('email_verified_at')
            ->whereNull('phone_verified_at')
            ->when(
                $block['exact'],
                fn ($query) => $query->where('registration_ip', $block['match']),
                fn ($query) => $query->where('registration_ip', 'like', $block['match'].'%'),
            )
            ->count();

        return $waiting >= self::NETWORK_WAITING;
    }

    /**
     * The network block of an address: "a.b.c." for the 256 neighbours of a.b.c.d. Another
     * kind of address (the site's visitors all come with this kind) is matched as it is.
     *
     * @return array{match: string, exact: bool}|null null when there is no address to go by
     */
    public static function block(string $ip): ?array
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ['match' => substr($ip, 0, (int) strrpos($ip, '.') + 1), 'exact' => false];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return ['match' => $ip, 'exact' => true];
        }

        return null;
    }
}
