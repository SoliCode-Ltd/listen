<?php

namespace App\Support\Mail;

use App\Models\SiteSetting;
use App\Support\TitanMailbox;
use Closure;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Which service sends each kind of the site's automatic email: the help@ mailbox, as always, or
 * Amazon's sending service (App\Support\Mail\AmazonSes) for the kinds the owner ticked in the admin
 * (Emails → Mailbox). Nothing is ticked until the owner ticks it, and then every email
 * leaves exactly as it did before this class existed.
 *
 * Why: the mailbox's provider closes sending for the day after ten emails come back. Email sent
 * through Amazon comes back to Amazon, so the mailbox stays open for reading and answering.
 *
 * A kind that is ticked while Amazon's details are missing, or can no longer be read, goes through
 * the mailbox and says so in the log: the site never stops emailing because of this setting.
 *
 * Newsletters are the one kind that is split: with the tick on, only the addresses a person has
 * proved or pays with leave through Amazon, each batch decided as it is queued, with limits and a
 * stop rule of their own (App\Services\Newsletter\AmazonShare). Everyone else's newsletter still
 * leaves through the mailbox, inside the mailbox's limits.
 */
class SendingService
{
    /** The link that confirms an address, and the link to choose a new password. */
    public const SIGN_IN = 'sign_in';

    /** About a member's own plan: welcome, plan change, cancellation, reminders, credits ended, follow-ups, billing notices. */
    public const ACCOUNT = 'account';

    public const NEWSLETTER = 'newsletter';

    public const KINDS = [self::SIGN_IN, self::ACCOUNT, self::NEWSLETTER];

    public const SETTING = 'sending_amazon_kinds';

    private const NOT_READY_LOGGED = 'sending-service:not-ready-logged';

    private const LAST_FALLBACK = 'sending-service:last-fallback';

    /**
     * The kinds the owner ticked, whether or not Amazon is ready for them.
     *
     * @return list<string>
     */
    public static function kinds(): array
    {
        try {
            $saved = json_decode((string) SiteSetting::get(self::SETTING, '[]'), true);

            return array_values(array_intersect(self::offered(), is_array($saved) ? $saved : []));
        } catch (\Throwable) {
            // The settings cannot be read (a table not there yet, the database away): as if nothing were ticked.
            return [];
        }
    }

    /**
     * Whether this kind can be sent through Amazon at all. Newsletters can only while the site is
     * reading Amazon's returned-email notices (App\Support\Mail\AmazonNotices::listening(): a
     * topic is saved and Amazon's subscription to it is confirmed). A newsletter reaches far more
     * addresses than any other email, and those notices are how a dead address or a spam report
     * stops being written to, and what the stop rule counts (App\Services\Newsletter\AmazonShare).
     * config mail.amazon_newsletters is a plain off switch on top of that, on unless set to false.
     *
     * A saved tick for a kind that is not on offer counts for nothing: if the site stops
     * listening, newsletters go back to the mailbox by themselves.
     */
    public static function offers(string $kind): bool
    {
        if (! in_array($kind, self::KINDS, true)) {
            return false;
        }

        return $kind !== self::NEWSLETTER
            || ((bool) config('mail.amazon_newsletters', true) && AmazonNotices::listening());
    }

    /** @return list<string> */
    public static function offered(): array
    {
        return array_values(array_filter(self::KINDS, fn (string $kind): bool => self::offers($kind)));
    }

    /** @param  array<int, mixed>  $kinds */
    public static function saveKinds(array $kinds): void
    {
        SiteSetting::set(self::SETTING, json_encode(array_values(array_intersect(self::offered(), $kinds))), AmazonSes::GROUP);
    }

    /** Whether this kind of email leaves through Amazon now: it is ticked, and Amazon's details are saved and readable. */
    public static function usesAmazon(string $kind): bool
    {
        if (! in_array($kind, self::kinds(), true)) {
            return false;
        }
        if (AmazonSes::ready()) {
            return true;
        }

        // Ticked, but there is nothing to sign in to Amazon with: the mailbox sends, and the log says why.
        rescue(function (): void {
            if (Cache::add(self::NOT_READY_LOGGED, 1, now()->addMinutes(10))) {
                Log::error('Email is set to go through Amazon, but its sending details are missing or can no longer be read. It goes through the mailbox instead. Open Emails → Mailbox.');
            }
        }, null, false);

        return false;
    }

    /**
     * For the senders that prepare the mailbox themselves (account emails and newsletters). Where
     * the mailbox sends, this does what each of them did before: sets the mailbox up and refuses
     * to go on without its password. Where nothing real is sent (tests), the default mailer.
     */
    public static function for(string $kind): Outgoing
    {
        return self::usesAmazon($kind) ? self::throughAmazon($kind) : self::mailbox($kind);
    }

    /**
     * The mailbox, whatever is ticked. For an email its reader did not ask for (the reminder to
     * someone who opened the checkout and left): the owner confirmed to Amazon that its email
     * goes only to people who asked for it, so such an email never leaves through Amazon.
     *
     * @param  string  $kind  what is being sent, for the count (EmailsSent)
     */
    public static function mailbox(string $kind): Outgoing
    {
        if (self::inMemory()) {
            return new Outgoing(fn () => Mail::mailer(), $kind, TitanMailbox::ADDRESS, TitanMailbox::fromName(), false, false);
        }

        TitanMailbox::apply();
        TitanMailbox::requirePassword();

        return new Outgoing(fn () => Mail::mailer('titan'), $kind, TitanMailbox::username(), TitanMailbox::fromName(), false, true);
    }

    /**
     * A billing notice written as HTML, for the sender that has always used the site's default
     * mailer: Amazon when account emails are ticked, otherwise the very call it made before.
     */
    public static function html(string $kind, string $html, Closure $callback): void
    {
        if (! self::usesAmazon($kind)) {
            EmailsSent::sending($kind, fn () => Mail::html($html, $callback));

            return;
        }

        self::inPlainWords(fn () => EmailsSent::sending($kind, fn () => AmazonSes::mailer()->html($html, $callback)));
    }

    /** The same for a plain-text email. */
    public static function raw(string $kind, string $text, Closure $callback): void
    {
        if (! self::usesAmazon($kind)) {
            EmailsSent::sending($kind, fn () => Mail::raw($text, $callback));

            return;
        }

        self::inPlainWords(fn () => EmailsSent::sending($kind, fn () => AmazonSes::mailer()->raw($text, $callback)));
    }

    /**
     * A sign-in email (the confirmation link, the reset link). Through Amazon when that is ticked.
     * If Amazon does not take it, this one email goes through the mailbox instead, as before, so a
     * member can always get in. Except when Amazon's refusal is about the address itself: the
     * mailbox would only send the very email Amazon held back, and have it come back.
     *
     * @param  Closure(): Mailable  $mail  builds the email; it is built again for the mailbox
     */
    public static function sendSignIn(string $to, ?string $name, Closure $mail): void
    {
        if (self::usesAmazon(self::SIGN_IN)) {
            try {
                EmailsSent::sending(self::SIGN_IN, fn () => self::withAmazonSender(fn () => AmazonSes::mailer()->to($to, $name)->send($mail())));

                return;
            } catch (\Throwable $e) {
                $category = AmazonSes::category($e->getMessage());
                if ($category === AmazonSes::RECIPIENT) {
                    throw new RuntimeException(AmazonSes::explain($e->getMessage()), 0, $e);
                }
                self::noteFallback($category);
            }
        }

        EmailsSent::sending(self::SIGN_IN, fn () => Mail::to($to, $name)->send($mail()));
    }

    /**
     * The sender's address. Through Amazon it is always the mailbox's own (Amazon sends for the
     * confirmed domain only); otherwise the mailbox's where real email is sent, and the fixed
     * address where it is not.
     */
    public static function fromAddress(bool $amazon = false): string
    {
        return $amazon || ! self::inMemory() ? TitanMailbox::username() : TitanMailbox::ADDRESS;
    }

    /**
     * Whether nothing real is sent here: the test suite, unless a test asks to see the mailers a
     * live server would build (it then looks at them and sends nothing).
     */
    public static function inMemory(): bool
    {
        return app()->environment('testing') && ! config('mail.send_as_live_in_tests', false);
    }

    /** How many sign-in emails went through the mailbox today because Amazon did not take them. */
    public static function fallbacksToday(): int
    {
        return (int) rescue(fn () => Cache::get(self::fallbackCountKey(), 0), 0, false);
    }

    /**
     * The last time that happened, and what it was about (an AmazonSes kind of failure).
     *
     * @return array{at: string, reason: string}|null
     */
    public static function lastFallback(): ?array
    {
        $last = rescue(fn () => Cache::get(self::LAST_FALLBACK), null, false);

        return is_array($last) && isset($last['at'], $last['reason']) ? ['at' => (string) $last['at'], 'reason' => (string) $last['reason']] : null;
    }

    /**
     * These senders log a failure as it comes. The mail library's own text names the sending
     * username, so Amazon's answer reaches them already in plain words.
     */
    private static function inPlainWords(Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            throw new RuntimeException(AmazonSes::explain($e->getMessage()), 0, $e);
        }
    }

    private static function throughAmazon(string $kind): Outgoing
    {
        return new Outgoing(fn () => AmazonSes::mailer(), $kind, self::fromAddress(true), TitanMailbox::fromName(), true, true);
    }

    /**
     * Sign-in emails take their sender from the site's settings when they are built. For Amazon
     * that must be the mailbox's own address, so it is set for the time the email is built and
     * sent, and put back for whatever the request does next.
     */
    private static function withAmazonSender(Closure $send): void
    {
        $before = ['mail.from.address' => config('mail.from.address'), 'mail.from.name' => config('mail.from.name')];
        config(['mail.from.address' => self::fromAddress(true), 'mail.from.name' => TitanMailbox::fromName()]);

        try {
            $send();
        } finally {
            config($before);
        }
    }

    /** Kept for the admin page: a fallback nobody sees could hide Amazon failing for everyone. */
    private static function noteFallback(string $category): void
    {
        Log::error('Amazon did not take a sign-in email, so it went through the mailbox.', ['reason' => $category]);

        rescue(function () use ($category): void {
            Cache::add(self::fallbackCountKey(), 0, now()->addDays(2));
            Cache::increment(self::fallbackCountKey());
            Cache::put(self::LAST_FALLBACK, ['at' => now()->toIso8601String(), 'reason' => $category], now()->addDays(30));
        }, null, false);
    }

    private static function fallbackCountKey(): string
    {
        return 'sending-service:fallbacks:'.now()->toDateString();
    }
}
