<?php

namespace App\Support\Mail;

use App\Models\SiteSetting;

/**
 * The addresses the site never writes to, whatever the email: someone who reported one of our
 * emails as spam to their mail service, or who asked never to be written to again. The owner
 * keeps the list in Admin → Emails → Never email.
 *
 * It is not the unsubscribe list (App\Models\NewsletterSuppression): a member who unsubscribed
 * from newsletters still gets the emails they ask for, such as a password reset. An address
 * here gets nothing at all: no confirmation link, no reset link, no newsletter and no account
 * email (App\Listeners\StopMailToNeverEmail stops whatever is about to be sent), and it cannot
 * be used to sign up (App\Rules\CanBeEmailed).
 *
 * A line can also name a whole domain, written "@example.com": every address there is held.
 * That is for a domain where one person receives whatever is sent to any address (a script
 * that signs up with made-up addresses reaches the same person each time).
 *
 * Kept with the site's settings, so there is no table to add, and read through their
 * one-minute cache.
 *
 * Beside the owner's list there is the one the site keeps by itself, from Amazon's notices
 * (App\Support\Mail\AutomaticNeverEmail): holds() asks both.
 */
final class NeverEmail
{
    public const KEY = 'never_email_addresses';

    public const GROUP = 'email';

    /** How many addresses the list holds at most. */
    public const MOST = 500;

    /** The settings table keeps the list in one text value of 65,535 bytes: the list stays under this. */
    public const MOST_BYTES = 60000;

    /** The log line of an email that was stopped. It carries the subject, never the address. */
    public const LOG_LINE = 'An email to an address on the never-email list was not sent.';

    public static function holds(?string $email): bool
    {
        $email = self::clean((string) $email);
        if ($email === '') {
            return false;
        }

        $held = self::all();
        $at = strrpos($email, '@');

        return in_array($email, $held, true)
            // A whole domain: "@example.com".
            || ($at !== false && $at > 0 && in_array(substr($email, $at), $held, true))
            // Held by the site itself: an email to it came back for good, or was reported as spam.
            || AutomaticNeverEmail::holds($email);
    }

    /**
     * The single addresses on the list, without the whole domains.
     *
     * @return list<string>
     */
    public static function addresses(): array
    {
        return array_values(array_filter(self::all(), fn (string $line): bool => ! str_starts_with($line, '@')));
    }

    /**
     * The whole domains on the list, each written "@example.com".
     *
     * @return list<string>
     */
    public static function domains(): array
    {
        return array_values(array_filter(self::all(), fn (string $line): bool => str_starts_with($line, '@')));
    }

    /**
     * Every line of the list: single addresses, and whole domains written "@example.com".
     *
     * @return list<string> lower case, sorted
     */
    public static function all(): array
    {
        // Asked for every email the site sends: a fault here (no database yet) stops none of them.
        $stored = rescue(fn () => SiteSetting::get(self::KEY, '[]'), '[]', false);
        $list = is_array($stored) ? $stored : json_decode((string) $stored, true);

        return self::tidy(is_array($list) ? $list : []);
    }

    /**
     * Saves the list as the owner typed it: one address on each line (commas and spaces work
     * too). What is not an address is left out. Returns how many are kept.
     */
    public static function save(string $text): int
    {
        $addresses = self::parse($text);
        if (! self::fits($addresses)) {
            throw new \LengthException('The never-email list holds '.self::MOST.' addresses at most.');
        }
        SiteSetting::set(self::KEY, json_encode($addresses), self::GROUP);

        return count($addresses);
    }

    /**
     * Whether the list can be kept whole. One that could not would be cut short where it is
     * stored, and then read as empty.
     *
     * @param  list<string>  $addresses
     */
    public static function fits(array $addresses): bool
    {
        return count($addresses) <= self::MOST && strlen((string) json_encode($addresses)) <= self::MOST_BYTES;
    }

    /**
     * The addresses in what the owner typed.
     *
     * @return list<string>
     */
    public static function parse(string $text): array
    {
        return self::tidy(preg_split('/[\s,;]+/', $text) ?: []);
    }

    /**
     * @param  array<int, mixed>  $addresses
     * @return list<string>
     */
    private static function tidy(array $addresses): array
    {
        $kept = [];
        foreach ($addresses as $address) {
            $email = is_string($address) ? self::clean($address) : '';
            // An address, or a whole domain written "@example.com".
            $whole = str_starts_with($email, '@') && filter_var('someone'.$email, FILTER_VALIDATE_EMAIL) !== false && str_contains(substr($email, 1), '.');
            if ($email !== '' && ($whole || filter_var($email, FILTER_VALIDATE_EMAIL) !== false)) {
                $kept[$email] = $email;
            }
        }
        sort($kept);

        return array_values($kept);
    }

    private static function clean(string $email): string
    {
        return strtolower(trim($email));
    }
}
