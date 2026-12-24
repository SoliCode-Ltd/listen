<?php

namespace App\Support\Mail;

use App\Models\NewsletterDelivery;
use App\Services\Newsletter\AmazonShare;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * How many emails of each kind left the site, and through which service: the figures at the top of
 * Emails → Mailbox.
 *
 * Counted when a service has really taken the email (Laravel's MessageSent), so an address on the
 * Never email list and an email that was refused count for nothing, and a sign-in email Amazon did
 * not take counts once, for the mailbox. The sender says what kind it is sending (sending()); the
 * email itself does not tell, because a sign-in email and a newsletter are the same mail class.
 *
 * Newsletters are counted from their own rows, which have always been kept. The rest have one line
 * each in their own table: the kind, the service and the time, never an address or a subject.
 */
final class EmailsSent
{
    public const TABLE = 'emails_sent';

    /** The reminder to someone who opened the checkout and left: always sent by the mailbox. */
    public const REMINDER = 'reminder';

    /** Left the site without its sender saying what it is. */
    public const OTHER = 'other';

    /** Kept a while longer than the seven days the page shows. */
    public const KEEP_DAYS = 90;

    /** The admin's own test messages. */
    private const NOT_COUNTED = 'not-counted';

    private const FAILURE_LOGGED = 'emails-sent:failure-logged';

    private static ?string $kind = null;

    /**
     * Runs $send, and counts what it sends as this kind of email.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public static function sending(string $kind, Closure $send): mixed
    {
        $before = self::$kind;
        self::$kind = $kind;

        try {
            return $send();
        } finally {
            self::$kind = $before;
        }
    }

    /**
     * The same for a test message, which is not counted at all.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public static function uncounted(Closure $send): mixed
    {
        return self::sending(self::NOT_COUNTED, $send);
    }

    /**
     * An email has just left. Nothing here may fail outwards: the sender would take it for an
     * email that was not sent, and send it to the same person again.
     */
    public static function note(MessageSent $event): void
    {
        try {
            $kind = self::$kind ?? self::OTHER;
            if ($kind === self::NOT_COUNTED || $kind === SendingService::NEWSLETTER) {
                return;
            }

            DB::table(self::TABLE)->insert([
                'kind' => $kind,
                'via' => ($event->data['mailer'] ?? null) === AmazonSes::MAILER ? AmazonShare::AMAZON : AmazonShare::MAILBOX,
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            rescue(function () use ($e): void {
                if (Cache::add(self::FAILURE_LOGGED, 1, now()->addMinutes(10))) {
                    Log::warning('An email was sent but could not be counted (Emails → Mailbox).', ['error' => $e::class]);
                }
            }, null, false);
        }
    }

    /**
     * What left in the last 24 hours and the last 7 days, and which service took those 7 days'.
     * A kind is null while its table is not there yet or cannot be read, and so is the total.
     *
     * @return array{kinds: array<string, array{day: int, week: int, amazon: int, mailbox: int}|null>, all: array{day: int, week: int, amazon: int, mailbox: int}|null, since: ?Carbon, counted: bool}
     */
    public static function figures(): array
    {
        $kinds = array_fill_keys([SendingService::SIGN_IN, SendingService::ACCOUNT, self::REMINDER], null);
        $since = null;

        $counted = rescue(function () use (&$kinds, &$since): bool {
            $rows = self::counts(DB::table(self::TABLE)->select('kind', 'via')->groupBy('kind', 'via'));
            $first = DB::table(self::TABLE)->min('sent_at');
            $since = $first ? Carbon::parse($first) : null;

            foreach ($kinds as $kind => $none) {
                $kinds[$kind] = self::add($rows->where('kind', $kind)->all());
            }
            $other = $rows->whereNotIn('kind', array_keys($kinds))->all();
            if ($other !== []) {
                $kinds[self::OTHER] = self::add($other);
            }

            return true;
        }, false, false);

        // Shown beside account emails, before the reminders.
        // The page these are on also holds the button that releases a hold: a fault here shows a dash, never an error.
        $newsletters = rescue(fn (): array => self::add(self::newsletters()), null, false);
        $kinds = array_slice($kinds, 0, 2, true) + [SendingService::NEWSLETTER => $newsletters] + $kinds;

        return [
            'kinds' => $kinds,
            'all' => $counted && $newsletters !== null ? self::add($kinds) : null,
            // Only while the seven days are not full yet.
            'since' => $since !== null && $since->greaterThan(now()->subDays(7)) ? $since : null,
            'counted' => $counted,
        ];
    }

    /** Removes the lines older than KEEP_DAYS. */
    public static function prune(): int
    {
        return (int) rescue(fn () => DB::table(self::TABLE)->where('sent_at', '<', now()->subDays(self::KEEP_DAYS))->delete(), 0, false);
    }

    /**
     * Real newsletter emails, never an example. Before the rows could say which service took them,
     * every one of them went through the mailbox.
     *
     * @return array<int, object>
     */
    private static function newsletters(): array
    {
        $query = NewsletterDelivery::query()
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->toBase();

        return self::counts(AmazonShare::routesKnown() ? $query->select('via')->groupBy('via') : $query)->all();
    }

    /** @return Collection<int, object> */
    private static function counts(Builder $query): Collection
    {
        return $query
            ->where('sent_at', '>=', now()->subDays(7))
            ->selectRaw('count(*) as in_seven_days')
            ->selectRaw('sum(case when sent_at >= ? then 1 else 0 end) as in_one_day', [now()->subDay()])
            ->get();
    }

    /**
     * Rows of one kind (one for each service), or the kinds themselves, made into one line.
     *
     * @param  array<int|string, object|array{day: int, week: int, amazon: int, mailbox: int}>  $rows
     * @return array{day: int, week: int, amazon: int, mailbox: int}
     */
    private static function add(array $rows): array
    {
        $sum = ['day' => 0, 'week' => 0, 'amazon' => 0, 'mailbox' => 0];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $week = (int) $row->in_seven_days;
                $amazon = ($row->via ?? null) === AmazonShare::AMAZON;
                $row = ['day' => (int) $row->in_one_day, 'week' => $week, 'amazon' => $amazon ? $week : 0, 'mailbox' => $amazon ? 0 : $week];
            }
            foreach ($sum as $name => $number) {
                $sum[$name] = $number + $row[$name];
            }
        }

        return $sum;
    }
}
