<?php

namespace App\Support\Mail;

use App\Models\SiteSetting;
use App\Support\TitanMailbox;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Amazon's email sending service (SES), reached over SMTP with the transport the site already
 * has, so nothing new is installed on the servers. Which emails go through it is chosen in the
 * admin (Emails → Mailbox, App\Support\Mail\SendingService); this class only knows how to
 * reach Amazon and how to say, in plain words, what Amazon answered.
 *
 * The sender members see stays the mailbox's own (Listen, help@listenai.studio): Amazon signs for
 * the domain, and replies still arrive in the mailbox.
 *
 * The sending username and password are kept encrypted in the site's settings, as the mailbox
 * password is, and are never put in a log line or in a message that is shown.
 */
class AmazonSes
{
    public const MAILER = 'amazon';

    public const GROUP = 'mail';

    public const REGION = 'sending_amazon_region';

    public const USERNAME = 'sending_amazon_username';

    public const PASSWORD = 'sending_amazon_password';

    /** Frankfurt, where the site's server is. */
    public const DEFAULT_REGION = 'eu-central-1';

    /** The port the mailbox already uses from the server, with the connection encrypted from its first byte. */
    public const PORT = 465;

    /** Every text this class makes about a failure starts with this, so it is known as Amazon's later on. */
    public const MARK = 'Amazon SES: ';

    /** Amazon's regions that send email. */
    public const REGIONS = [
        'eu-central-1' => 'Europe (Frankfurt)',
        'eu-west-1' => 'Europe (Ireland)',
        'eu-west-2' => 'Europe (London)',
        'eu-west-3' => 'Europe (Paris)',
        'eu-north-1' => 'Europe (Stockholm)',
        'eu-south-1' => 'Europe (Milan)',
        'me-south-1' => 'Middle East (Bahrain)',
        'me-central-1' => 'Middle East (UAE)',
        'il-central-1' => 'Israel (Tel Aviv)',
        'af-south-1' => 'Africa (Cape Town)',
        'us-east-1' => 'US East (N. Virginia)',
        'us-east-2' => 'US East (Ohio)',
        'us-west-1' => 'US West (N. California)',
        'us-west-2' => 'US West (Oregon)',
        'ca-central-1' => 'Canada (Central)',
        'sa-east-1' => 'South America (São Paulo)',
        'ap-south-1' => 'Asia Pacific (Mumbai)',
        'ap-southeast-1' => 'Asia Pacific (Singapore)',
        'ap-southeast-2' => 'Asia Pacific (Sydney)',
        'ap-southeast-3' => 'Asia Pacific (Jakarta)',
        'ap-northeast-1' => 'Asia Pacific (Tokyo)',
        'ap-northeast-2' => 'Asia Pacific (Seoul)',
        'ap-northeast-3' => 'Asia Pacific (Osaka)',
    ];

    // What a failure is about. The first eight are about the service as a whole, not one address.
    public const AUTH = 'auth';

    public const NOT_ALLOWED = 'not_allowed';

    public const NOT_CONFIRMED = 'not_confirmed';

    public const TOO_FAST = 'too_fast';

    public const DAILY_LIMIT = 'daily_limit';

    public const PAUSED = 'paused';

    public const TRY_LATER = 'try_later';

    public const CONNECT = 'connect';

    public const RECIPIENT = 'recipient';

    public const OTHER = 'other';

    /** How each kind of failure is said. A text is known again by its first words, so keep those apart. */
    private const SAID = [
        self::AUTH => 'Amazon refused the sending username or password (535). Open Emails → Mailbox and enter them again. They are the SMTP username and password made in Amazon SES, not the ones used to sign in to Amazon.',
        self::NOT_ALLOWED => 'Amazon says this sending user is not allowed to send (554, access denied). Make a new SMTP username and password in Amazon SES and enter them in Emails → Mailbox.',
        self::NOT_CONFIRMED => 'Amazon did not send this (554, address not verified). Either the domain is not confirmed in Amazon yet, or the account is still in test mode, where Amazon only sends to addresses confirmed there.',
        self::TOO_FAST => 'Amazon says email is being sent too fast (454). Sending waits a while and then goes on by itself.',
        self::DAILY_LIMIT => "Amazon's daily sending limit for this account is used up (454). Sending goes on tomorrow.",
        self::PAUSED => 'Amazon has paused sending for this account. Open Amazon SES to see why.',
        self::TRY_LATER => 'Amazon could not check the sending username and password just now (454). This usually passes within minutes.',
        self::CONNECT => 'The site could not connect to Amazon. Check the region in Emails → Mailbox; if it is right, try again in a few minutes.',
        self::RECIPIENT => 'Amazon did not accept this address.',
        self::OTHER => 'Amazon answered: ',
    ];

    /** The first words of each text above. */
    private const LEADS = [
        self::AUTH => 'Amazon refused the sending username or password',
        self::NOT_ALLOWED => 'Amazon says this sending user is not allowed',
        self::NOT_CONFIRMED => 'Amazon did not send this',
        self::TOO_FAST => 'Amazon says email is being sent too fast',
        self::DAILY_LIMIT => "Amazon's daily sending limit",
        self::PAUSED => 'Amazon has paused sending',
        self::TRY_LATER => 'Amazon could not check',
        self::CONNECT => 'The site could not connect to Amazon',
        self::RECIPIENT => 'Amazon did not accept this address',
        self::OTHER => 'Amazon answered',
    ];

    /** A failure of one of these kinds would meet every next email too: a batch waits instead of failing row by row. */
    private const STOPS_A_BATCH = [
        self::AUTH, self::NOT_ALLOWED, self::NOT_CONFIRMED, self::TOO_FAST, self::DAILY_LIMIT, self::PAUSED, self::TRY_LATER, self::CONNECT,
    ];

    public static function region(): string
    {
        $region = strtolower(self::setting(self::REGION));

        return self::knowsRegion($region) ? $region : self::DEFAULT_REGION;
    }

    public static function knowsRegion(string $region): bool
    {
        return isset(self::REGIONS[$region]);
    }

    /** Amazon's SMTP address for a region. Built only from a region on the list, never from typed text. */
    public static function host(?string $region = null): string
    {
        $region = $region !== null && self::knowsRegion($region) ? $region : self::region();

        return 'email-smtp.'.$region.'.amazonaws.com';
    }

    /** The saved sending username, or '' when none is saved or it can no longer be read. */
    public static function username(): string
    {
        return self::secret(self::USERNAME);
    }

    public static function hasPassword(): bool
    {
        return self::secret(self::PASSWORD) !== '';
    }

    /** Whether the site can try Amazon at all: a username and a password are saved and can be read. */
    public static function ready(): bool
    {
        return self::username() !== '' && self::hasPassword();
    }

    /** Whether something is saved that can no longer be read (the app key changed since). */
    public static function unreadable(): bool
    {
        foreach ([self::USERNAME, self::PASSWORD] as $key) {
            if (self::setting($key) !== '' && self::secret($key) === '') {
                return true;
            }
        }

        return false;
    }

    /** A null username or password keeps the saved one. */
    public static function store(string $region, ?string $username = null, ?string $password = null): void
    {
        SiteSetting::set(self::REGION, self::knowsRegion($region) ? $region : self::DEFAULT_REGION, self::GROUP);
        if ($username !== null && trim($username) !== '') {
            SiteSetting::set(self::USERNAME, Crypt::encryptString(trim($username)), self::GROUP);
        }
        if ($password !== null && trim($password) !== '') {
            SiteSetting::set(self::PASSWORD, Crypt::encryptString(trim($password)), self::GROUP);
        }
    }

    /**
     * The mailer that sends through Amazon, with a new connection for each email, as the mailbox
     * has always had (TitanMailbox::apply()): a batch waits between its emails, and a mail server
     * closes a connection that is left idle. Where nothing real is sent it is kept, so a test can
     * read what it took.
     */
    public static function mailer(): Mailer
    {
        $wanted = self::config();
        if (! SendingService::inMemory() || config('mail.mailers.'.self::MAILER) !== $wanted) {
            config(['mail.mailers.'.self::MAILER => $wanted]);
            Mail::purge(self::MAILER);
        }

        return Mail::mailer(self::MAILER);
    }

    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        // Amazon only sends for the confirmed domain, so the sender is the mailbox's own whatever
        // the server's settings say: an email that names no sender gets this one.
        $from = ['address' => SendingService::fromAddress(true), 'name' => TitanMailbox::fromName()];

        if (SendingService::inMemory()) {
            // Tests never reach Amazon: its mailer keeps messages in memory, apart from the default
            // mailer's, unless a test sets another transport (one that fails, for instance).
            return array_merge((array) config('mail.mailers.'.self::MAILER.'_in_tests', ['transport' => 'array']), ['from' => $from]);
        }

        return [
            'transport' => 'smtp',
            'scheme' => 'smtps',
            'host' => self::host(),
            'port' => self::PORT,
            'username' => self::username(),
            'password' => self::secret(self::PASSWORD),
            'timeout' => 20,
            'local_domain' => 'listenai.studio',
            'from' => $from,
        ];
    }

    /** What a failure is about, read from what the mail library or Amazon said. */
    public static function category(string $message): string
    {
        if (self::said($message)) {
            return self::categoryOfSaid($message);
        }

        $text = strtolower($message);
        $has = static fn (string ...$needles): bool => Str::contains($text, $needles);

        return match (true) {
            $has('does not comply with addr-spec', 'invalid rcpt', 'invalid recipient', 'address blacklisted') => self::RECIPIENT,
            $has('throttling', 'sending rate', 'message quota') => $has('daily', 'quota') ? self::DAILY_LIMIT : self::TOO_FAST,
            $has('temporary authentication failure') => self::TRY_LATER,
            $has('not verified') => self::NOT_CONFIRMED,
            $has('access denied') => self::NOT_ALLOWED,
            $has('sending paused', 'sending suspended', 'sending is paused') => self::PAUSED,
            $has('authentication credentials invalid', 'failed to authenticate') || preg_match('/\b535\b/', $text) === 1 => self::AUTH,
            $has('connection could not be established', 'unable to connect', 'connection refused', 'timed out', 'getaddrinfo', 'unable to write bytes') => self::CONNECT,
            default => self::OTHER,
        };
    }

    /**
     * The failure in plain words, marked as Amazon's. The mail library's own text names the sending
     * username, so it is never passed on as it is.
     */
    public static function explain(string $message): string
    {
        if (self::said($message)) {
            return $message;
        }

        $category = self::category($message);
        $said = self::SAID[$category];
        if ($category === self::OTHER) {
            $username = self::username();
            $answer = $username !== '' ? str_replace($username, '(the sending username)', $message) : $message;
            $said .= Str::limit(trim(preg_replace('/\s+/', ' ', $answer) ?? ''), 300);
        }

        return self::MARK.$said;
    }

    public static function said(string $message): bool
    {
        return str_starts_with($message, self::MARK);
    }

    /** A kind of failure in plain words, without the mark (for a status line). */
    public static function say(string $category): string
    {
        return isset(self::SAID[$category]) && $category !== self::OTHER
            ? self::SAID[$category]
            : 'Amazon gave an answer the site did not recognise.';
    }

    /** Whether a failure Amazon reported would meet the next email too (see STOPS_A_BATCH). */
    public static function stopsABatch(string $message): bool
    {
        return in_array(self::category($message), self::STOPS_A_BATCH, true);
    }

    /** How long a batch waits after such a failure. */
    public static function holdUntil(string $message): Carbon
    {
        return match (self::category($message)) {
            // Someone has to do something in Amazon or in the admin first.
            self::AUTH, self::NOT_ALLOWED, self::NOT_CONFIRMED, self::PAUSED => now()->addHours(12),
            self::DAILY_LIMIT => now()->addDay()->startOfDay(),
            default => now()->addHour(),
        };
    }

    private static function categoryOfSaid(string $message): string
    {
        $rest = substr($message, strlen(self::MARK));
        foreach (self::LEADS as $category => $lead) {
            if (str_starts_with($rest, $lead)) {
                return $category;
            }
        }

        return self::OTHER;
    }

    private static function secret(string $key): string
    {
        $stored = self::setting($key);
        if ($stored === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($stored));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function setting(string $key): string
    {
        try {
            return trim((string) SiteSetting::get($key, ''));
        } catch (\Throwable) {
            return '';
        }
    }
}
