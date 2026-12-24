<?php

namespace App\Services\Newsletter;

use App\Models\NeverEmailEntry;
use App\Models\NewsletterDelivery;
use App\Models\SiteSetting;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\SendingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The part of a newsletter that leaves through Amazon, once the owner ticked Newsletters on
 * Emails → Mailbox: the addresses a person has proved or pays with (NewsletterAudience::proved).
 * Every other address is the mailbox's share and keeps the mailbox's limits (NewsletterPace).
 *
 * Which share an email belongs to is decided when its batch is queued and written on its row
 * (newsletter_deliveries.via). A row queued for Amazon is only ever sent through Amazon: while
 * Amazon is not ready, held, or out of room it waits, and it is never sent by the mailbox instead.
 * So each service's limits count only what that service really sent.
 *
 * Amazon's share has its own limits, typed by the owner (the sending user may only send, so the
 * site cannot read Amazon's quota): how many in any 24 hours, and how many a second. They are not
 * the safety, though. The safety is the stop rule: the site reads Amazon's notices, and when too
 * many of the share's emails come back for good or are reported as spam, the share is held until
 * the owner releases it. Sign-in and account emails are never held by it.
 */
class AmazonShare
{
    public const MAILBOX = 'mailbox';

    public const AMAZON = 'amazon';

    public const GROUP = 'mail';

    /** Newsletter emails through Amazon in any 24 hours. */
    public const DAILY = 'newsletter_amazon_daily_limit';

    /** Under the account's own 24-hour quota, which sign-in emails, account emails and staging share. */
    public const DEFAULT_DAILY = 40000;

    public const MOST_DAILY = 1000000;

    /** Newsletter emails through Amazon a second. */
    public const A_SECOND = 'newsletter_amazon_per_second';

    public const DEFAULT_A_SECOND = 10;

    /** Amazon allows this account 14 a second for everything it sends: newsletters stay under it. */
    public const MOST_A_SECOND = 13;

    /** A hold with an end: Amazon refused an email for a reason that would meet the next one too. */
    public const HOLD_UNTIL = 'newsletter_amazon_hold_until';

    public const HOLD_REASON = 'newsletter_amazon_hold_reason';

    /** A hold without an end: the stop rule. Only the owner releases it. */
    public const STOPPED_AT = 'newsletter_amazon_stopped_at';

    public const STOPPED_REASON = 'newsletter_amazon_stopped_reason';

    public const RELEASED_AT = 'newsletter_amazon_released_at';

    /*
     * The stop rule. Amazon reviews an account when 5% of its email comes back for good or 0.1% is
     * reported as spam, and may pause it at 10% and 0.5% (its own documentation, read 24 December
     * 2026). The site holds the share well before that:
     *
     * - Returned for good: at least 10, and at least 2% of the share's emails. Ten is also where
     *   the mailbox's own provider closes for a day; below ten, one dead address among the first
     *   few emails would stop everything.
     * - Reported as spam: at least 2, and at least 0.02% (1 in 5,000). Amazon counts its 0.1% only
     *   against email sent to the providers that report back, and the site cannot tell which those
     *   are: at 0.02% of everything sent, the hold comes at or before Amazon's line even if only a
     *   fifth of the readers are at such providers. One report alone never stops it.
     *
     * Both are judged over the share's emails of the last 24 hours and of the last 7 days (spam
     * reports can take days to arrive). After the owner releases a hold, what came back before
     * the release is not counted again; what comes back after it is, whichever email it answers,
     * and still against everything sent in those 24 hours or 7 days.
     */
    public const MIN_BOUNCES = 10;

    public const BOUNCE_RATE = 0.02;

    public const MIN_COMPLAINTS = 2;

    public const COMPLAINT_RATE = 0.0002;

    /** @var list<int> hours */
    public const WINDOWS = [24, 168];

    /** After this long a row still marked "going out" belonged to a sender that died. */
    public const STUCK_MINUTES = 15;

    /** Whether the newsletter rows say which service each belongs to (their migration has run). */
    public static function routesKnown(): bool
    {
        return AutomaticNeverEmail::ready();
    }

    /**
     * Whether newsletters have an Amazon share right now: Newsletters is ticked and on offer (the
     * site is listening to Amazon's notices), Amazon's details are saved, and the rows can say
     * which service they belong to.
     */
    public function open(): bool
    {
        return self::routesKnown() && SendingService::usesAmazon(SendingService::NEWSLETTER);
    }

    // ── Limits ──────────────────────────────────────────────────────

    public function dailyLimit(): int
    {
        $saved = (int) rescue(fn () => SiteSetting::get(self::DAILY, self::DEFAULT_DAILY), self::DEFAULT_DAILY, false);

        return max(1, min(self::MOST_DAILY, $saved > 0 ? $saved : self::DEFAULT_DAILY));
    }

    public function perSecond(): int
    {
        $saved = (int) rescue(fn () => SiteSetting::get(self::A_SECOND, self::DEFAULT_A_SECOND), self::DEFAULT_A_SECOND, false);

        return max(1, min(self::MOST_A_SECOND, $saved > 0 ? $saved : self::DEFAULT_A_SECOND));
    }

    public function saveLimits(int $daily, int $perSecond): void
    {
        SiteSetting::set(self::DAILY, (string) max(1, min(self::MOST_DAILY, $daily)), self::GROUP);
        SiteSetting::set(self::A_SECOND, (string) max(1, min(self::MOST_A_SECOND, $perSecond)), self::GROUP);
    }

    /** How many newsletter emails went through Amazon in the last 24 hours. A rolling day, as Amazon counts its own. */
    public function sentLastDay(): int
    {
        if (! self::routesKnown()) {
            return 0;
        }

        return $this->rows()
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->where('sent_at', '>=', now()->subDay())
            ->count();
    }

    /** How many wait for Amazon, of one newsletter or of all. */
    public function queued(?int $newsletterId = null): int
    {
        if (! self::routesKnown()) {
            return 0;
        }

        return $this->rows()
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->when($newsletterId !== null, fn (Builder $query) => $query->where('newsletter_id', $newsletterId))
            ->count();
    }

    /** How many more can be sent through Amazon before the 24-hour limit, whatever waits. */
    public function sendRoom(): int
    {
        return max(0, $this->dailyLimit() - $this->sentLastDay());
    }

    /**
     * How many more can be lined up for Amazon now: nothing while the share is closed or held,
     * otherwise what the 24-hour limit leaves after what was sent and what already waits.
     */
    public function roomToQueue(): int
    {
        if (! $this->open() || $this->holdReason() !== null) {
            return 0;
        }

        return max(0, $this->dailyLimit() - $this->sentLastDay() - $this->queued());
    }

    // ── Holds ───────────────────────────────────────────────────────

    /** Amazon refused an email for a reason that would meet the next one too: the share waits until then. */
    public function hold(string $reason, Carbon $until): void
    {
        SiteSetting::set(self::HOLD_UNTIL, $until->toIso8601String(), self::GROUP);
        SiteSetting::set(self::HOLD_REASON, $reason, self::GROUP);
    }

    /**
     * How long the share waits after Amazon refused an email, before it is tried again through
     * Amazon. A passing trouble (too fast, Amazon busy, the connection lost) is tried again within
     * minutes, so a blip does not stop a batch for long. Amazon's 24-hour quota rolls, so room
     * comes back by the hour: a "daily limit" answer is tried again in an hour, not tomorrow.
     * Where someone has to do something first (the sign-in refused, sending paused), half a day,
     * or until the owner releases it.
     */
    public function holdUntilFor(string $message): Carbon
    {
        return match (AmazonSes::category($message)) {
            AmazonSes::TOO_FAST => now()->addMinutes(5),
            AmazonSes::TRY_LATER, AmazonSes::CONNECT => now()->addMinutes(10),
            AmazonSes::DAILY_LIMIT => now()->addHour(),
            default => AmazonSes::holdUntil($message),
        };
    }

    /** The stop rule's hold: no end, until the owner releases it. */
    public function stop(string $reason): void
    {
        SiteSetting::set(self::STOPPED_REASON, $reason, self::GROUP);
        SiteSetting::set(self::STOPPED_AT, now()->toIso8601String(), self::GROUP);
    }

    public function stopped(): bool
    {
        return trim((string) rescue(fn () => SiteSetting::get(self::STOPPED_AT, ''), '', false)) !== '';
    }

    /** The owner lets the share go on. What came back before now is not counted against it again. */
    public function release(): void
    {
        SiteSetting::set(self::STOPPED_AT, '', self::GROUP);
        SiteSetting::set(self::STOPPED_REASON, '', self::GROUP);
        SiteSetting::set(self::HOLD_UNTIL, '', self::GROUP);
        SiteSetting::set(self::HOLD_REASON, '', self::GROUP);
        SiteSetting::set(self::RELEASED_AT, now()->toIso8601String(), self::GROUP);
    }

    /** Why nothing goes through Amazon for newsletters now, or null when nothing holds it. */
    public function holdReason(): ?string
    {
        if ($this->stopped()) {
            $reason = trim((string) rescue(fn () => SiteSetting::get(self::STOPPED_REASON, ''), '', false));

            return $reason !== '' ? $reason : 'Newsletters through Amazon were stopped by the site. Release the hold to go on.';
        }

        $until = $this->time(self::HOLD_UNTIL);
        if ($until === null || $until->isPast()) {
            return null;
        }
        $reason = trim((string) rescue(fn () => SiteSetting::get(self::HOLD_REASON, ''), '', false));

        return ($reason !== '' ? $reason : 'Amazon is not taking email at the moment.')
            .' The site tries again '.$until->diffForHumans().'.';
    }

    /**
     * Why emails queued for Amazon are not going out, in words for the admin, or null when they
     * are (or will at the sender's next run, within a minute).
     */
    public function waitingReason(): ?string
    {
        if (! self::routesKnown()) {
            return 'The database step for newsletters through Amazon has not been run on this server.';
        }
        if (! in_array(SendingService::NEWSLETTER, SendingService::kinds(), true)) {
            return SendingService::offers(SendingService::NEWSLETTER)
                ? 'Newsletters is not ticked for Amazon (Emails → Mailbox).'
                : 'The site is not reading Amazon\'s returned-email notices, so newsletters cannot go through Amazon (Emails → Mailbox).';
        }
        if (! AmazonSes::ready()) {
            return 'Amazon\'s sending username or password is missing or can no longer be read (Emails → Mailbox).';
        }
        $hold = $this->holdReason();
        if ($hold !== null) {
            return $hold;
        }
        if ($this->sendRoom() < 1) {
            return 'The limit of '.number_format($this->dailyLimit()).' newsletter emails through Amazon in 24 hours is used. They go on as that room comes back.';
        }

        return null;
    }

    // ── The stop rule ───────────────────────────────────────────────

    /**
     * Judges the stop rule and holds the share when it is passed. Returns the reason when the
     * share is held by it (now, or already), otherwise null.
     */
    public function judge(): ?string
    {
        if (! self::routesKnown()) {
            return null;
        }
        if ($this->stopped()) {
            return $this->holdReason();
        }

        // What the site learned of before the last release was seen by the owner then: counted from the release on.
        $released = $this->time(self::RELEASED_AT);
        $noticed = $released !== null ? ' and returned_at >= ?' : '';
        foreach (self::WINDOWS as $hours) {
            $counts = $this->rows()
                ->where('status', NewsletterDelivery::STATUS_SENT)
                ->where('sent_at', '>=', now()->subHours($hours))
                ->selectRaw('count(*) as sent')
                ->selectRaw('sum(case when returned = ?'.$noticed.' then 1 else 0 end) as bounces', array_filter([NeverEmailEntry::BOUNCE, $released]))
                ->selectRaw('sum(case when returned = ?'.$noticed.' then 1 else 0 end) as complaints', array_filter([NeverEmailEntry::COMPLAINT, $released]))
                ->toBase()
                ->first();
            $sent = (int) ($counts->sent ?? 0);
            $reason = self::passed($sent, (int) ($counts->bounces ?? 0), (int) ($counts->complaints ?? 0), $hours);
            if ($reason !== null) {
                $this->stop($reason);

                return $this->holdReason();
            }
        }

        return null;
    }

    /** Whether these counts pass the stop rule, and the reason in words for the admin. */
    public static function passed(int $sent, int $bounces, int $complaints, int $hours = 24): ?string
    {
        $window = $hours <= 24 ? 'the last 24 hours' : 'the last '.(int) round($hours / 24).' days';
        $of = 'of the '.number_format($sent).' newsletter '.($sent === 1 ? 'email' : 'emails').' sent through Amazon in '.$window;
        $tail = ' The site stopped sending newsletters through Amazon, well before the level at which Amazon reviews an account. Sign-in and account emails go on. Look at the newest addresses on Emails → Never email, then release the hold to go on.';

        if ($bounces >= self::MIN_BOUNCES && $bounces >= self::BOUNCE_RATE * $sent) {
            return $bounces.' '.$of.' came back for good ('.self::percent($bounces, $sent).').'.$tail;
        }
        if ($complaints >= self::MIN_COMPLAINTS && $complaints >= self::COMPLAINT_RATE * $sent) {
            return $complaints.' '.$of.' were reported as spam ('.self::percent($complaints, $sent).').'.$tail;
        }

        return null;
    }

    /**
     * Rows a dead sender left marked "going out": after a while they are marked failed, because
     * it is not known whether they went. Like any failed email, a later batch lines the address
     * up again, so in the rare case that the email did go, its reader gets it twice. Returns how many.
     */
    public function failStuck(): int
    {
        if (! self::routesKnown()) {
            return 0;
        }

        return $this->rows()
            ->where('status', NewsletterDelivery::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES))
            ->update([
                'status' => NewsletterDelivery::STATUS_FAILED,
                'error' => 'The sender stopped while this email was going out, so it is not known whether it went. Like any failed email, the next batch sends to this address again.',
            ]);
    }

    /** @return Builder<NewsletterDelivery> the share's real emails (never an example) */
    private function rows(): Builder
    {
        return NewsletterDelivery::query()->where('via', self::AMAZON)->where('is_test', false);
    }

    private static function percent(int $part, int $whole): string
    {
        if ($whole < 1) {
            return 'all of them';
        }
        $percent = $part / $whole * 100;

        return ($percent >= 1 ? number_format($percent, 1) : rtrim(rtrim(number_format($percent, 3), '0'), '.')).'%';
    }

    private function time(string $key): ?Carbon
    {
        $saved = trim((string) rescue(fn () => SiteSetting::get($key, ''), '', false));
        if ($saved === '') {
            return null;
        }
        try {
            return Carbon::parse($saved);
        } catch (\Throwable) {
            return null;
        }
    }
}
