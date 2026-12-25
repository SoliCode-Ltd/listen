<?php

namespace App\Support\Mail;

use App\Models\EmailNotice;
use App\Models\NeverEmailEntry;
use App\Models\NewsletterDelivery;
use App\Models\SiteSetting;
use App\Services\Newsletter\AmazonShare;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Amazon's notices about email the site sent through it: an email came back, or its reader
 * reported it as spam. Amazon's sending service (SES) hands each notice to a topic of its
 * notification service (SNS), and the topic posts it to the site (/api/email/notices,
 * App\Http\Controllers\EmailNoticesController). Here the notice is checked and acted on:
 *
 * - An email that came back for good (a "Permanent" bounce): every address in it is held from
 *   then on (App\Support\Mail\AutomaticNeverEmail).
 * - A spam report (a complaint): the same, except a report that says "not spam".
 * - An email that came back for now (a full inbox, a busy mailbox, an automatic reply): counted,
 *   and nobody is held.
 *
 * Anyone can post to the address, so nothing is taken on trust: with no topic saved everything is
 * refused; the notice must name the owner's own topic (typed on Emails → Mailbox and kept with
 * the settings, because it carries the Amazon account's number); and Amazon's signature on it
 * must be good (App\Support\Mail\SnsMessage). The same notice delivered twice is taken once.
 *
 * Nothing of a notice's text and no address ever goes to the log.
 */
final class AmazonNotices
{
    public const GROUP = AmazonSes::GROUP;

    /** The topic's address (its ARN), as the owner typed it. */
    public const TOPIC = 'sending_amazon_notices_topic';

    /** When Amazon's subscription to the endpoint was confirmed, by Amazon's clock, and for which topic. */
    public const CONFIRMED_AT = 'sending_amazon_notices_confirmed_at';

    public const CONFIRMED_TOPIC = 'sending_amazon_notices_confirmed_topic';

    /** When Amazon said the subscription was removed. */
    public const UNSUBSCRIBED_AT = 'sending_amazon_notices_unsubscribed_at';

    /** Where Amazon posts, after the site's own address. */
    public const PATH = 'api/email/notices';

    /** Amazon's notifications are 256 KB at most, plus their envelope. */
    public const MOST_BYTES = 400000;

    /** How long the line kept for each notice stays (the counts on the page look back seven days). */
    public const KEEP_DAYS = 90;

    /** How far back a returned email is matched to the newsletter email it answers. */
    public const MATCH_DAYS = 7;

    private const CERTIFICATE = 'amazon-notices:certificate:';

    private const REFUSAL_LOGGED = 'amazon-notices:refusal-logged:';

    // ── What is saved ───────────────────────────────────────────────

    public static function topic(): string
    {
        return trim((string) rescue(fn () => SiteSetting::get(self::TOPIC, ''), '', false));
    }

    /** A topic's address as Amazon writes it: arn:aws:sns:<region>:<12 digits>:<name>. */
    public static function validTopic(string $topic): bool
    {
        return preg_match('/^arn:aws:sns:[a-z]{2}(-[a-z]+)+-\d:\d{12}:[A-Za-z0-9_-]{1,256}$/', $topic) === 1;
    }

    public static function regionOf(string $topic): string
    {
        return self::validTopic($topic) ? explode(':', $topic)[3] : '';
    }

    /** Saves the topic the owner typed, or forgets it when the field was emptied. A new topic has to be confirmed again. */
    public static function saveTopic(string $topic): void
    {
        $topic = trim($topic);
        if ($topic !== '' && ! self::validTopic($topic)) {
            return;
        }
        if ($topic !== self::topic()) {
            SiteSetting::set(self::TOPIC, $topic, self::GROUP);
        }
    }

    /**
     * Whether the site is reading Amazon's notices: a topic is saved, Amazon's subscription to the
     * endpoint was confirmed for that very topic, and Amazon has not said since that it was removed.
     *
     * Asked whenever an email is about to be sent (SendingService::offers), so it reads the saved
     * settings only and never fails: when they cannot be read, the answer is no.
     */
    public static function listening(): bool
    {
        try {
            $topic = trim((string) SiteSetting::get(self::TOPIC, ''));
            if ($topic === '' || trim((string) SiteSetting::get(self::CONFIRMED_TOPIC, '')) !== $topic) {
                return false;
            }
            $confirmed = self::time(self::CONFIRMED_AT);
            if ($confirmed === null) {
                return false;
            }
            $removed = self::time(self::UNSUBSCRIBED_AT);

            return $removed === null || $removed->lt($confirmed);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function confirmedAt(): ?Carbon
    {
        return rescue(fn () => self::listening() ? self::time(self::CONFIRMED_AT) : null, null, false);
    }

    /** Whether Amazon said the subscription was removed, after it had been confirmed for the saved topic. */
    public static function removedAt(): ?Carbon
    {
        return rescue(function (): ?Carbon {
            $removed = self::time(self::UNSUBSCRIBED_AT);
            $confirmed = self::time(self::CONFIRMED_AT);

            return $removed !== null && $confirmed !== null && $removed->gte($confirmed)
                && trim((string) SiteSetting::get(self::CONFIRMED_TOPIC, '')) === self::topic() ? $removed : null;
        }, null, false);
    }

    /**
     * The address to give Amazon. Always https on the site's own address: Amazon delivers to
     * https only, and behind the host's proxy a request can look like plain http.
     */
    public static function endpoint(): string
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return 'https://'.($host !== '' ? $host : 'listenai.studio').'/'.self::PATH;
    }

    /**
     * How many notices came in these last days, by what they were about.
     *
     * @return array{permanent: int, complaints: int, temporary: int, other: int}
     */
    public static function counts(int $days = 7): array
    {
        $counts = ['permanent' => 0, 'complaints' => 0, 'temporary' => 0, 'other' => 0];
        if (! AutomaticNeverEmail::ready()) {
            return $counts;
        }

        $rows = rescue(fn () => EmailNotice::query()
            ->where('received_at', '>=', now()->subDays(max(1, $days)))
            ->selectRaw('kind, count(*) as notices')
            ->groupBy('kind')
            ->pluck('notices', 'kind')
            ->all(), [], false);

        foreach ($rows as $kind => $notices) {
            $name = match ($kind) {
                EmailNotice::BOUNCE_PERMANENT => 'permanent',
                EmailNotice::COMPLAINT => 'complaints',
                EmailNotice::BOUNCE_TEMPORARY => 'temporary',
                EmailNotice::OTHER => 'other',
                default => null,
            };
            if ($name !== null) {
                $counts[$name] += (int) $notices;
            }
        }

        return $counts;
    }

    /** When the last notice of any kind was taken. */
    public static function lastNoticeAt(): ?Carbon
    {
        if (! AutomaticNeverEmail::ready()) {
            return null;
        }
        $last = rescue(fn () => EmailNotice::query()->max('received_at'), null, false);

        return $last ? rescue(fn () => Carbon::parse($last), null, false) : null;
    }

    /** Removes the lines of notices older than KEEP_DAYS. Held addresses are never removed here. */
    public static function prune(): int
    {
        if (! AutomaticNeverEmail::ready()) {
            return 0;
        }

        return EmailNotice::query()->where('received_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    // ── A notice arrives ────────────────────────────────────────────

    /**
     * Takes what was posted to the endpoint and returns the answer's status. Amazon delivers
     * again after a 5xx answer and gives up after a 4xx, so a refusal is 4xx and "try again" is 5xx.
     */
    public static function receive(string $body): int
    {
        $topic = self::topic();
        if ($topic === '' || ! self::validTopic($topic)) {
            return self::refuse('no topic is saved', 403);
        }
        if (! AutomaticNeverEmail::ready()) {
            // A topic cannot be saved before the tables are there; kept for a database that lost them.
            return self::refuse('the tables are not there', 503);
        }
        if ($body === '' || strlen($body) > self::MOST_BYTES) {
            return self::refuse('not a notice', 400);
        }
        $message = SnsMessage::parse($body);
        if ($message === null || strlen($message->id()) > 100) {
            return self::refuse('not a notice', 400);
        }
        if (! hash_equals($topic, $message->topic())) {
            return self::refuse('another topic', 403);
        }
        $region = self::regionOf($topic);
        if (! SnsMessage::trusted($message->certificateUrl(), $region, true)) {
            return self::refuse('the certificate address', 403);
        }
        $certificate = self::certificate($message->certificateUrl());
        if ($certificate === null) {
            return self::refuse('the certificate could not be fetched', 503);
        }
        if (! $message->signedBy($certificate)) {
            return self::refuse('the signature', 403);
        }

        return match ($message->type()) {
            SnsMessage::SUBSCRIBE => self::confirm($message, $topic, $region),
            SnsMessage::UNSUBSCRIBE => self::removed($message),
            default => self::notice($message),
        };
    }

    /** One line for the log about something that went wrong, with the kind of error only: its own words can hold an address. */
    public static function logError(string $what, \Throwable $e): void
    {
        rescue(fn () => Log::error($what, [
            'error' => class_basename($e),
            'code' => $e instanceof QueryException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : (string) $e->getCode(),
            'at' => basename($e->getFile()).':'.$e->getLine(),
        ]), null, false);
    }

    /** Amazon asks whether the endpoint wants the topic's notices: yes, by fetching the address it sent. */
    private static function confirm(SnsMessage $message, string $topic, string $region): int
    {
        $when = $message->timestamp() ?? now();
        $removed = self::time(self::UNSUBSCRIBED_AT);
        if ($removed !== null && $when->lt($removed)) {
            // An old request, delivered after the subscription it asked for was removed.
            return 200;
        }
        if (! SnsMessage::trusted($message->subscribeUrl(), $region, false)) {
            return self::refuse('the confirmation address', 403);
        }

        try {
            $taken = Http::timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false])
                ->get($message->subscribeUrl())->successful();
        } catch (\Throwable $e) {
            // Never the error's own words: they carry the address, and the address carries the topic and its token.
            self::logError('Amazon\'s subscription to the email notices could not be confirmed.', $e);
            $taken = false;
        }
        if (! $taken) {
            return self::refuse('the confirmation was not taken', 502);
        }

        SiteSetting::set(self::CONFIRMED_TOPIC, $topic, self::GROUP);
        SiteSetting::set(self::CONFIRMED_AT, $when->toIso8601String(), self::GROUP);
        self::keep($message->id(), EmailNotice::SUBSCRIBED);

        return 200;
    }

    /**
     * Amazon says the subscription was removed. Recorded, so the site stops counting itself as
     * listening. The address in this message would subscribe again, so it is never fetched.
     */
    private static function removed(SnsMessage $message): int
    {
        $when = $message->timestamp() ?? now();
        $known = self::time(self::UNSUBSCRIBED_AT);
        if ($known === null || $when->gt($known)) {
            SiteSetting::set(self::UNSUBSCRIBED_AT, $when->toIso8601String(), self::GROUP);
        }
        self::keep($message->id(), EmailNotice::UNSUBSCRIBED);

        return 200;
    }

    private static function notice(SnsMessage $message): int
    {
        [$kind, $addresses, $why, $detail] = self::read(json_decode($message->message(), true));
        $when = $message->timestamp();

        $added = DB::transaction(function () use ($message, $kind, $addresses, $why, $detail, $when): int {
            // The line and the addresses are written together: a notice is taken whole or not at all.
            if (! self::keep($message->id(), $kind)) {
                return 0;
            }

            $added = 0;
            foreach ($addresses as $address) {
                if ($why !== null && AutomaticNeverEmail::hold($address, $why, $detail, $when)) {
                    $added++;
                    self::markNewsletterEmail($address, $why);
                }
            }
            if ($added > 0) {
                EmailNotice::query()->where('message_id', $message->id())->update(['recipients' => $added]);
            }

            return $added;
        });

        if ($added > 0) {
            // The stop rule for newsletters through Amazon is judged as the news arrives.
            rescue(fn () => app(AmazonShare::class)->judge(), null, false);
        }

        return 200;
    }

    /**
     * What a notice is about, and whom it names.
     *
     * @return array{0: string, 1: list<string>, 2: string|null, 3: string|null} the kind to count, the addresses, why they are held (null: nobody is), a short detail
     */
    private static function read(mixed $data): array
    {
        if (! is_array($data)) {
            return [EmailNotice::OTHER, [], null, null];
        }

        // "notificationType" in the notices an identity sends; "eventType" if event publishing is used instead.
        $type = $data['notificationType'] ?? $data['eventType'] ?? null;

        if ($type === 'Bounce' && is_array($data['bounce'] ?? null)) {
            $bounce = $data['bounce'];
            $recipients = is_array($bounce['bouncedRecipients'] ?? null) ? $bounce['bouncedRecipients'] : [];
            if (($bounce['bounceType'] ?? null) !== 'Permanent') {
                // Transient, or Undetermined: the address may be fine tomorrow.
                return [EmailNotice::BOUNCE_TEMPORARY, [], null, null];
            }
            $status = '';
            foreach ($recipients as $recipient) {
                if (is_array($recipient) && is_string($recipient['status'] ?? null)) {
                    $status = $recipient['status'];
                    break;
                }
            }

            return [EmailNotice::BOUNCE_PERMANENT, self::addresses($recipients), NeverEmailEntry::BOUNCE, self::word($bounce['bounceSubType'] ?? '').' '.self::word($status)];
        }

        if ($type === 'Complaint' && is_array($data['complaint'] ?? null)) {
            $complaint = $data['complaint'];
            $feedback = self::word($complaint['complaintFeedbackType'] ?? '');
            if ($feedback === 'not-spam') {
                // A reader moving an email out of spam: good news, and nobody is held for it.
                return [EmailNotice::OTHER, [], null, null];
            }
            $recipients = is_array($complaint['complainedRecipients'] ?? null) ? $complaint['complainedRecipients'] : [];

            return [EmailNotice::COMPLAINT, self::addresses($recipients), NeverEmailEntry::COMPLAINT, $feedback !== '' ? $feedback : 'abuse'];
        }

        return [EmailNotice::OTHER, [], null, null];
    }

    /**
     * @param  array<int, mixed>  $recipients
     * @return list<string>
     */
    private static function addresses(array $recipients): array
    {
        $found = [];
        foreach (array_slice($recipients, 0, 100) as $recipient) {
            $address = is_array($recipient) && is_string($recipient['emailAddress'] ?? null) ? trim($recipient['emailAddress']) : '';
            // Sometimes written with a name: "Someone <someone@example.com>".
            if (preg_match('/<([^<>\s]+)>\s*$/', $address, $inside) === 1) {
                $address = $inside[1];
            }
            $address = strtolower($address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $found[$address] = $address;
            }
        }

        return array_values($found);
    }

    /** A short code from a notice (a bounce's sub type, its status): letters, digits, dots and dashes only, so it can never be an address. */
    private static function word(mixed $value): string
    {
        return is_string($value) ? substr((string) preg_replace('/[^A-Za-z0-9.\-]/', '', $value), 0, 40) : '';
    }

    /**
     * Marks the newsletter email this notice answers, when there is one: the newest newsletter
     * email sent through Amazon to that address in the last days. The stop rule counts these
     * (App\Services\Newsletter\AmazonShare).
     */
    private static function markNewsletterEmail(string $address, string $why): void
    {
        $row = NewsletterDelivery::query()
            ->where('email', $address)
            ->where('via', AmazonShare::AMAZON)
            // Never an example: the stop rule counts real newsletter emails only.
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->where('sent_at', '>=', now()->subDays(self::MATCH_DAYS))
            ->orderByDesc('id')
            ->first(['id', 'returned']);

        // A spam report is the stronger of the two: it is not written over by a returned email.
        if ($row !== null && $row->returned !== NeverEmailEntry::COMPLAINT) {
            NewsletterDelivery::query()->whereKey($row->getKey())->update(['returned' => $why, 'returned_at' => now()]);
        }
    }

    /** Keeps the line for a notice. False when this notice was already taken. */
    private static function keep(string $id, string $kind): bool
    {
        return DB::table('email_notices')->insertOrIgnore([
            'message_id' => $id,
            'kind' => $kind,
            'recipients' => 0,
            'received_at' => now(),
        ]) > 0;
    }

    /** The certificate Amazon signed with, fetched once for each address and kept for a day. */
    private static function certificate(string $url): ?string
    {
        $key = self::CERTIFICATE.sha1($url);
        $kept = Cache::get($key);
        if (is_string($kept)) {
            return $kept !== '' ? $kept : null;
        }

        try {
            $response = Http::timeout(5)->connectTimeout(5)->withOptions(['allow_redirects' => false])->get($url);
            $certificate = $response->successful() ? trim((string) $response->body()) : '';
        } catch (\Throwable $e) {
            self::logError('Amazon\'s signing certificate for an email notice could not be fetched.', $e);
            $certificate = '';
        }
        if (! str_starts_with($certificate, '-----BEGIN CERTIFICATE-----') || strlen($certificate) > 20000) {
            $certificate = '';
        }

        // An address that gave nothing is not asked again for a few minutes.
        Cache::put($key, $certificate, $certificate !== '' ? now()->addDay() : now()->addMinutes(5));

        return $certificate !== '' ? $certificate : null;
    }

    /** A refusal: its status, and at most one line in the log for each reason every five minutes. Never the body, never an address. */
    private static function refuse(string $why, int $status): int
    {
        rescue(function () use ($why, $status): void {
            if (Cache::add(self::REFUSAL_LOGGED.sha1($why), 1, now()->addMinutes(5))) {
                Log::warning('A post to the email notices address was refused.', ['why' => $why, 'status' => $status]);
            }
        }, null, false);

        return $status;
    }

    private static function time(string $key): ?Carbon
    {
        $saved = trim((string) SiteSetting::get($key, ''));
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
