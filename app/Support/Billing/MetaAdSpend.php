<?php

namespace App\Support\Billing;

use App\Models\Expense;
use App\Models\SiteSetting;
use App\Services\Analytics\BusinessStatsService;
use App\Support\Acquisition\Channels;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Facebook and Instagram advertising cost that arrives by itself: the site asks
 * the ad account for its cost, a day and a campaign at a time, with a key that may
 * only read it (Billing → Spending → "Automatic Facebook ads spend" keeps the key
 * and the ad account's number). It asks every few hours (listen:meta-ad-spend) and
 * when the owner saves the key; it never asks while a page is being shown, and it
 * changes nothing in the ad account.
 *
 * Each campaign's day is kept as spending in the ad account's own currency. The
 * first asking reads the last 90 days; each one after reads the last 35 again, so
 * a cost corrected afterwards is corrected here too. A day asked again replaces
 * itself, and only what changed is written.
 *
 * The cost is what the ad account reports for running the ads. Any tax or fee
 * added on the invoice is not in it; that is kept by hand if there is one.
 *
 * Nothing is counted twice: from the first day it reads, a cost typed in by hand
 * for this network is not taken any more (covers()), and what was typed for those
 * days before is removed when the owner saves the key, never by the timed asking.
 *
 * The key is kept encrypted and is never shown again, sent only in a header, and
 * never written to a log or an error.
 */
final class MetaAdSpend
{
    public const KEY_SETTING = 'meta_ad_spend_key';

    public const ACCOUNT_SETTING = 'meta_ad_spend_account';

    public const STATE_SETTING = 'meta_ad_spend_state';

    private const GROUP = 'billing';

    /** The first day ever asked for: before the business advertised at all (as AdSpendFeed). */
    public const SINCE = '2026-01-01';

    /** How far back the first asking reads, and each one after it. */
    private const FIRST_DAYS = 90;

    private const AGAIN_DAYS = 35;

    /** Asked every three hours: after this long without an answer its cost has stopped arriving. */
    private const SILENT_AFTER_HOURS = 26;

    private const ROWS_A_PAGE = 500;

    private const MOST_PAGES = 40;

    /** The kinds of failure, as the code a failed asking carries. */
    private const KINDS = [1 => 'refused', 2 => 'busy', 3 => 'key', 4 => 'permission', 5 => 'account', 6 => 'empty'];

    // ── The key and the ad account ─────────────────────────────────────────────────

    public static function key(): ?string
    {
        $stored = SiteSetting::query()->where('key', self::KEY_SETTING)->value('value');
        $key = is_string($stored) && $stored !== '' ? rescue(fn () => Crypt::decryptString($stored), null, false) : null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** The ad account's number, digits only. */
    public static function account(): ?string
    {
        $account = (string) SiteSetting::query()->where('key', self::ACCOUNT_SETTING)->value('value');

        return preg_match('/^\d{5,20}$/', $account) === 1 ? $account : null;
    }

    public static function connected(): bool
    {
        return self::key() !== null && self::account() !== null;
    }

    /**
     * Keeps the key (encrypted) and the ad account's number.
     * An empty key leaves the one already kept as it is.
     *
     * @throws InvalidArgumentException said in plain words, to show beside the field
     */
    public static function keep(?string $key, string $account): void
    {
        $account = preg_replace('/^act_/i', '', preg_replace('/[\s-]+/', '', trim($account)));
        if (preg_match('/^\d{5,20}$/', (string) $account) !== 1) {
            throw new InvalidArgumentException('The ad account\'s number is digits only, as Ads Manager shows it.');
        }

        $key = trim((string) $key);
        if ($key === '' && self::key() === null) {
            throw new InvalidArgumentException('Paste the key Facebook gave for the system user that may view the ad account.');
        }
        if ($key !== '') {
            if (preg_match('/^[A-Za-z0-9_\-|.~]{40,1000}$/', $key) !== 1) {
                throw new InvalidArgumentException('This does not look like a key from Facebook: it is one long run of letters and digits, with no spaces.');
            }
            SiteSetting::set(self::KEY_SETTING, Crypt::encryptString($key), self::GROUP);
        }
        // Another ad account: what the last asking said was about the one before.
        if ($account !== self::account()) {
            $state = self::state();
            unset($state['account'], $state['failed']);
            self::remember($state);
        }
        SiteSetting::set(self::ACCOUNT_SETTING, $account, self::GROUP);
    }

    /** Throws the key away. What already arrived stays, and so does the ad account's number. */
    public static function forget(): void
    {
        SiteSetting::query()->where('key', self::KEY_SETTING)->delete();
        cache()->forget('site_setting.'.self::KEY_SETTING);
        $state = self::state();
        unset($state['failed'], $state['typed_pending']);
        self::remember($state);
    }

    // ── What is known without asking Facebook ──────────────────────────────────────

    /**
     * @return array{account?: array{id: string, name: string, currency: string, zone: string}, typed_pending?: bool,
     *     covered_from?: string, last?: array{at: string, from: string, to: string, rows: int, total_minor: int, currency: string},
     *     failed?: array{at: string, kind: string, message: string}}
     */
    public static function state(): array
    {
        $kept = json_decode((string) SiteSetting::query()->where('key', self::STATE_SETTING)->value('value'), true);

        return is_array($kept) ? $kept : [];
    }

    /** @return array{at: string, from: string, to: string, rows: int, total_minor: int, currency: string}|null */
    public static function lastReceived(): ?array
    {
        $last = self::state()['last'] ?? null;

        return is_array($last) && isset($last['at'], $last['to']) ? $last : null;
    }

    /** @return array{at: string, kind: string, message: string}|null */
    public static function failure(): ?array
    {
        $failed = self::state()['failed'] ?? null;

        return is_array($failed) && isset($failed['kind']) ? $failed : null;
    }

    /** The first day its cost was ever read for: from there on it is Facebook's own figure. */
    public static function coveredFrom(): ?string
    {
        $from = (string) (self::state()['covered_from'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 ? $from : null;
    }

    /** The currency the ad account is charged in, once Facebook has said. */
    public static function currency(): ?string
    {
        $currency = strtoupper((string) (self::state()['account']['currency'] ?? self::state()['last']['currency'] ?? ''));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
    }

    /** The time zone the ad account counts its days in, once Facebook has said. */
    public static function zone(): ?string
    {
        return self::knownZone((string) (self::state()['account']['zone'] ?? ''));
    }

    /**
     * Whether its cost is arriving: a key is kept, Facebook answered lately and has not
     * said no since. One busy answer does not stop it: only silence for a day does.
     */
    public static function arriving(?CarbonInterface $now = null): bool
    {
        $last = self::lastReceived();
        if (! self::connected() || $last === null) {
            return false;
        }
        $failed = self::failure();
        if ($failed !== null && in_array($failed['kind'], ['key', 'permission', 'account'], true)) {
            return false;
        }

        return Carbon::parse($last['at'])->gte(Carbon::instance($now ?? Carbon::now())->subHours(self::SILENT_AFTER_HOURS));
    }

    /**
     * Whether a period's days are all ones Facebook answers for now: then a day with
     * no line is a day it spent nothing, not a day nobody typed in.
     */
    public static function answersFor(string $first, ?CarbonInterface $now = null): bool
    {
        $from = self::coveredFrom();

        return $from !== null && $first >= $from && self::arriving($now);
    }

    /**
     * Whether a cost typed in by hand for these days would be counted twice: the days
     * from the first one read are Facebook's own, up to the last it sent, and from then
     * on too while a key is kept.
     */
    public static function covers(string $first, string $last): bool
    {
        $from = self::coveredFrom();
        if ($from === null) {
            return false;
        }
        $to = self::connected() ? '9999-12-31' : (string) (self::lastReceived()['to'] ?? '');

        return $to !== '' && $last >= $from && $first <= $to;
    }

    /** Where its cost stands, in a sentence: under the network's name and on the Spending page. */
    public static function standing(?CarbonInterface $now = null): ?string
    {
        $last = self::lastReceived();
        $failed = self::failure();
        if (! self::connected()) {
            return $last === null ? null : 'Its cost arrived by itself up to '.Carbon::parse($last['to'])->format('j F Y').'; no key is kept now.';
        }
        if (self::arriving($now)) {
            return 'Its cost arrives by itself, last '.Carbon::parse($last['at'])->diffForHumans($now).'.';
        }
        $why = match ($failed['kind'] ?? null) {
            'key' => 'Facebook no longer accepts the key',
            'permission' => 'the key may not read the ad account',
            'account' => 'Facebook does not know the ad account',
            null => null,
            default => 'Facebook could not be read',
        };
        $since = $last === null ? 'Its cost has not arrived yet' : 'Its cost stopped arriving '.Carbon::parse($last['at'])->diffForHumans($now);

        return $since.($why !== null ? ': '.$why : '').'. "Automatic Facebook ads spend" on the Spending page shows why.';
    }

    // ── Cost typed in by hand for the same days ────────────────────────────────────

    /**
     * The lines typed in by hand for this network whose days the asking takes over:
     * every one that begins on or after its first day. One that began earlier and
     * reaches into those days is 'left': it is named, never removed.
     *
     * @return array{replaced: Collection<int, Expense>, left: Collection<int, Expense>}
     */
    public static function typedOver(?string $from = null, ?CarbonInterface $now = null): array
    {
        $from ??= self::coveredFrom() ?? self::firstDay(self::today($now));
        $typed = Expense::query()
            ->where('category', Expense::ADS)
            ->where('source', Expense::SOURCE_MANUAL)
            ->where('meta->'.AdsAtAGlance::NETWORK, Channels::META_ADS)
            ->orderBy('spent_on')
            ->get();

        return [
            'replaced' => $typed->filter(fn (Expense $line): bool => $line->spent_on->format('Y-m-d') >= $from)->values(),
            'left' => $typed->filter(fn (Expense $line): bool => $line->spent_on->format('Y-m-d') < $from && AdsAtAGlance::lastDayOf($line) >= $from)->values(),
        ];
    }

    /** Lines as they are read: "1 line, $35.00 (26 Dec 2026 to 1 Jan 2027)". */
    public static function described(Collection $lines): string
    {
        $sums = [];
        foreach ($lines as $line) {
            $sums[strtoupper((string) $line->currency)] = ($sums[strtoupper((string) $line->currency)] ?? 0) + (int) $line->amount_minor / 100;
        }
        $amounts = implode(' and ', array_map(fn (string $currency, float $sum): string => AdsAtAGlance::amount($sum, $currency), array_keys($sums), $sums));
        $first = $lines->min(fn (Expense $line): string => $line->spent_on->format('Y-m-d'));
        $last = $lines->max(fn (Expense $line): string => AdsAtAGlance::lastDayOf($line));
        $days = $first === $last ? Carbon::parse($first)->format('j M Y') : Carbon::parse($first)->format('j M Y').' to '.Carbon::parse($last)->format('j M Y');

        return $lines->count().' '.($lines->count() === 1 ? 'line' : 'lines').', '.$amounts.' ('.$days.')';
    }

    // ── Asking Facebook ────────────────────────────────────────────────────────────

    /**
     * The timed asking. Nothing happens without a key. A failure is kept for the admin
     * page (Facebook's own words, never the key) and is not thrown.
     *
     * @return array<string, mixed>|null null when no key is kept
     */
    public function sync(?CarbonInterface $now = null): ?array
    {
        if (! self::connected()) {
            return null;
        }
        try {
            return $this->fetch(false, $now);
        } catch (RuntimeException $failed) {
            return ['failed' => $failed->getMessage()];
        }
    }

    /**
     * Asks the ad account for its cost and keeps it. $replaceTyped is the owner's own
     * "Save and look": what was typed in by hand for the same days is removed in the
     * same writing, so nothing is counted twice and nothing is lost if Facebook says no.
     * If Facebook says no that time, the owner's word stands: the first asking that is
     * answered removes them, so its figures never sit beside the typed ones.
     *
     * @return array{account: array{id: string, name: string, currency: string, zone: string}, from: string, to: string, kept: int,
     *     changed: int, removed: int, days: int, total_minor: int, currency: string, typed_removed: int, typed_removed_as: ?string}
     *
     * @throws RuntimeException when Facebook refuses or cannot be reached, with its own reason
     */
    public function fetch(bool $replaceTyped = false, ?CarbonInterface $now = null): array
    {
        $key = self::key();
        $account = self::account();
        if ($key === null || $account === null) {
            throw new RuntimeException('No key is kept for an ad account.');
        }

        $state = self::state();
        if ($replaceTyped && empty($state['typed_pending'])) {
            self::remember(['typed_pending' => true] + $state);
        }
        $replaceTyped = $replaceTyped || ! empty($state['typed_pending']);

        try {
            $about = $this->aboutAccount($key, $account);
            $today = self::today($now, $about['zone']);
            $state = self::state();
            $coveredFrom = self::coveredFrom();
            // This ad account for the first time: far back. After that: the last weeks again, and
            // from the last day it sent when that is longer ago, so a long silence leaves no gap.
            $again = min($today->subDays(self::AGAIN_DAYS - 1)->format('Y-m-d'), (string) ($state['last']['to'] ?? '9999-12-31'));
            $from = $coveredFrom === null || ($state['account']['id'] ?? null) !== $account ? self::firstDay($today) : max($coveredFrom, $again);
            $to = $today->format('Y-m-d');
            $coveredFrom = min($coveredFrom ?? $from, $from);
            $rows = $this->costRows($key, $account, $from, $to);
        } catch (RuntimeException $failed) {
            self::rememberFailure($failed, $key);

            throw new RuntimeException(self::withoutKey($failed->getMessage(), $key), $failed->getCode());
        }

        $result = $this->write($about, $rows, $from, $to, $replaceTyped, $coveredFrom);
        if (! empty($result['refused'])) {
            $refused = new RuntimeException('Facebook answered with no cost at all for '.Carbon::parse($from)->format('j M Y').' to '.Carbon::parse($to)->format('j M Y').', days the site holds a cost for. Nothing was changed.', array_search('empty', self::KINDS, true));
            self::rememberFailure($refused, $key);

            throw $refused;
        }

        $state = self::state();
        unset($state['failed'], $state['typed_pending']);
        $state['account'] = $about;
        $state['covered_from'] = $coveredFrom;
        $state['last'] = ['at' => Carbon::instance($now ?? Carbon::now())->toIso8601String(), 'from' => $from, 'to' => $to,
            'rows' => $result['kept'], 'total_minor' => $result['total_minor'], 'currency' => $result['currency']];
        self::remember($state);
        if ($result['changed'] > 0 || $result['removed'] > 0 || $result['typed_removed'] > 0) {
            rescue(fn () => BusinessStatsService::forgetSnapshots(), null, false);
        }

        return ['account' => $about, 'from' => $from, 'to' => $to] + $result;
    }

    /**
     * @param  array{id: string, name: string, currency: string, zone: string}  $about
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function write(array $about, array $rows, string $from, string $to, bool $replaceTyped, string $coveredFrom): array
    {
        $account = $about['id'];
        $prefix = Expense::SOURCE_META_ADS.':'.$account.':';

        // One row for a campaign's day, however Facebook split it.
        $days = [];
        $currency = $about['currency'];
        foreach ($rows as $row) {
            $day = (string) ($row['date_start'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || $day < $from || $day > $to) {
                continue;
            }
            $campaign = preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($row['campaign_id'] ?? '')) ?: 'all';
            $id = $day.':'.$campaign;
            $days[$id] ??= ['day' => $day, 'campaign_id' => $campaign, 'campaign' => '', 'minor' => 0, 'clicks' => 0, 'impressions' => 0];
            $days[$id]['campaign'] = mb_substr(trim((string) ($row['campaign_name'] ?? '')), 0, 110) ?: $days[$id]['campaign'];
            // The cost comes as a decimal of the ad account's currency: to its hundredths.
            $days[$id]['minor'] += max(0, (int) round(((float) ($row['spend'] ?? 0)) * 100));
            $days[$id]['clicks'] += max(0, (int) ($row['clicks'] ?? 0));
            $days[$id]['impressions'] += max(0, (int) ($row['impressions'] ?? 0));
            if (preg_match('/^[A-Za-z]{3}$/', (string) ($row['account_currency'] ?? '')) === 1) {
                $currency = strtoupper((string) $row['account_currency']);
            }
        }

        // One forgetting of the dashboard's kept figures for the whole of it, not one for each day.
        return Expense::withoutEvents(fn (): array => DB::transaction(function () use ($days, $prefix, $account, $currency, $from, $to, $replaceTyped, $coveredFrom): array {
            $kept = Expense::query()
                ->where('source', Expense::SOURCE_META_ADS)
                ->where('reference', 'like', $prefix.'%')
                ->whereDate('spent_on', '>=', $from)
                ->whereDate('spent_on', '<=', $to)
                ->get()
                ->keyBy('reference');

            // An ad account's whole cost is not taken back: an answer with none at all, for days
            // that hold some, is an asking that went wrong, and it must not empty the months.
            $costs = array_filter($days, fn (array $day): bool => $day['minor'] > 0);
            if ($costs === [] && $kept->isNotEmpty()) {
                return ['refused' => true];
            }

            $written = 0;
            $total = 0;
            $references = [];
            foreach ($costs as $id => $day) {
                $reference = $prefix.$id;
                $references[$reference] = true;
                $total += $day['minor'];
                $expense = $kept->get($reference) ?? new Expense(['reference' => $reference]);
                $expense->fill([
                    'category' => Expense::ADS,
                    'label' => Channels::label(Channels::META_ADS).($day['campaign'] !== '' ? ' · '.$day['campaign'] : ''),
                    'amount_minor' => $day['minor'],
                    'currency' => $currency,
                    'spent_on' => $day['day'],
                    'repeats_monthly' => false,
                    'source' => Expense::SOURCE_META_ADS,
                    'meta' => [AdsAtAGlance::NETWORK => Channels::META_ADS, 'account' => $account, 'campaign_id' => $day['campaign_id'],
                        'clicks' => $day['clicks'], 'impressions' => $day['impressions']],
                ]);
                if (! $expense->exists || $expense->isDirty()) {
                    $expense->save();
                    $written++;
                }
            }

            // A campaign's day no longer answered for: its cost was corrected to nothing.
            $gone = $kept->reject(fn (Expense $expense): bool => isset($references[$expense->reference]));
            $gone->each->delete();

            // The owner's own saving: what was typed in by hand for these days gives way to Facebook's figures.
            $typed = $replaceTyped ? self::typedOver($coveredFrom)['replaced'] : collect();
            $typedAs = $typed->isEmpty() ? null : self::described($typed);
            $typed->each->delete();

            return ['kept' => count($costs), 'changed' => $written, 'removed' => $gone->count(), 'days' => count(array_unique(array_column($costs, 'day'))),
                'total_minor' => $total, 'currency' => $currency, 'typed_removed' => $typed->count(), 'typed_removed_as' => $typedAs];
        }));
    }

    /**
     * The ad account as Facebook knows it.
     *
     * @return array{id: string, name: string, currency: string, zone: string}
     */
    private function aboutAccount(string $key, string $account): array
    {
        $found = $this->ask($key, 'act_'.$account, ['fields' => 'account_id,name,currency,timezone_name']);
        $currency = strtoupper((string) ($found['currency'] ?? ''));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new RuntimeException('Facebook answered without the ad account\'s currency. Nothing was changed.', 1);
        }

        return ['id' => $account, 'name' => mb_substr(trim((string) ($found['name'] ?? '')), 0, 120), 'currency' => $currency, 'zone' => trim((string) ($found['timezone_name'] ?? ''))];
    }

    /**
     * Every campaign's day with a cost, from $from to $to. A long answer comes in pages:
     * the next is asked for by its place, never by the address Facebook hands back, which
     * can carry the key.
     *
     * @return list<array<string, mixed>>
     */
    private function costRows(string $key, string $account, string $from, string $to): array
    {
        $query = [
            'level' => 'campaign',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $from, 'until' => $to]),
            'fields' => 'campaign_id,campaign_name,spend,impressions,clicks,account_currency',
            'limit' => self::ROWS_A_PAGE,
        ];
        $rows = [];
        for ($page = 1; ; $page++) {
            $found = $this->ask($key, 'act_'.$account.'/insights', $query);
            if (! is_array($found['data'] ?? null)) {
                throw new RuntimeException('Facebook answered in a form the site does not know. Nothing was changed.', 1);
            }
            foreach ($found['data'] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $after = (string) ($found['paging']['cursors']['after'] ?? '');
            if (empty($found['paging']['next']) || $after === '') {
                return $rows;
            }
            if ($page >= self::MOST_PAGES) {
                throw new RuntimeException('Facebook has more lines for these days than the site reads at once. Nothing was changed.', 1);
            }
            $query['after'] = $after;
        }
    }

    /**
     * One question to Facebook's Marketing API, the key in a header only.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException with Facebook's own reason; its code is the kind of refusal (kindOf())
     */
    private function ask(string $key, string $path, array $query): array
    {
        $base = rtrim((string) config('services.meta_ads.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.meta_ads.graph_version', 'v27.0'), '/');
        try {
            $reply = Http::withToken($key)->acceptJson()->connectTimeout(5)->timeout(30)->get($base.'/'.$version.'/'.$path, $query);
        } catch (ConnectionException) {
            throw new RuntimeException('Facebook could not be reached. It is asked again by itself.', array_search('busy', self::KINDS, true));
        }
        $body = $reply->json();
        if ($reply->successful() && is_array($body) && ! isset($body['error'])) {
            return $body;
        }
        $error = is_array($body) ? (array) ($body['error'] ?? []) : [];
        $kind = self::kindOf((int) ($error['code'] ?? 0), (int) ($error['error_subcode'] ?? 0), $reply->status());

        throw new RuntimeException(self::reason($kind, $error, $reply->status()), array_search($kind, self::KINDS, true));
    }

    /**
     * Facebook's refusal in plain words, with its own.
     *
     * @param  array<string, mixed>  $error
     */
    private static function reason(string $kind, array $error, int $status): string
    {
        $code = (int) ($error['code'] ?? 0);
        $said = trim((string) ($error['error_user_msg'] ?? $error['message'] ?? ''));
        $plain = match ($kind) {
            'key' => 'Facebook does not accept the key: it was removed, or it ended. Make a new one and save it here.',
            'permission' => 'The key may not read this ad account: its system user needs "View performance" on the ad account, and the key the permission ads_read.',
            'account' => 'Facebook does not know this ad account number, or the key may not see it.',
            'busy' => 'Facebook is busy or asked the site to slow down. It is asked again by itself.',
            default => 'Facebook refused the question.',
        };

        return $plain.($said !== '' ? ' Facebook said: "'.mb_substr($said, 0, 300).'"'.($code > 0 ? ' (code '.$code.')' : '') : ' (HTTP '.$status.')');
    }

    /**
     * What kind of refusal a code of Facebook's is. By its code, never its words: 190 is a key
     * that ended or was removed; 10 and the 200s a missing permission; 100 with subcode 33 an
     * ad account it does not show this key; the rest of this list its own limits and faults.
     */
    public static function kindOf(int $code, int $subcode = 0, int $status = 0): string
    {
        return match (true) {
            $code === 190 => 'key',
            $code === 10 || $code === 3 || ($code >= 200 && $code <= 299) => 'permission',
            ($code === 100 && $subcode === 33) || $code === 803 => 'account',
            in_array($code, [1, 2, 4, 17, 32, 341, 613, 80000, 80004], true) || $status === 429 || $status >= 500 => 'busy',
            default => 'refused',
        };
    }

    // ── Kept between askings ───────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $state */
    private static function remember(array $state): void
    {
        SiteSetting::set(self::STATE_SETTING, json_encode($state), self::GROUP);
    }

    /** Keeps what went wrong for the admin page, and says it once in the log, never again while it stays the same. */
    private static function rememberFailure(RuntimeException $failed, string $key): void
    {
        $kind = self::KINDS[$failed->getCode()] ?? 'refused';
        $state = self::state();
        $before = $state['failed']['kind'] ?? null;
        $state['failed'] = ['at' => now()->toIso8601String(), 'kind' => $kind, 'message' => self::withoutKey($failed->getMessage(), $key)];
        self::remember($state);
        if ($before !== $kind && $kind !== 'busy') {
            Log::warning('Facebook ad cost was not read: '.$state['failed']['message']);
        }
    }

    private static function withoutKey(string $text, string $key): string
    {
        return str_replace($key, '[the key]', $text);
    }

    /** Today, as the ad account counts its days. */
    private static function today(?CarbonInterface $now = null, ?string $zone = null): CarbonImmutable
    {
        return CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(self::knownZone((string) $zone) ?? self::zone() ?? AdsAtAGlance::ZONE)->startOfDay();
    }

    /** A time zone's name, when it is one this server knows. */
    private static function knownZone(string $zone): ?string
    {
        return $zone !== '' && rescue(fn () => new \DateTimeZone($zone), null, false) !== null ? $zone : null;
    }

    /** The first day the first asking reads. */
    private static function firstDay(CarbonImmutable $today): string
    {
        return max(self::SINCE, $today->subDays(self::FIRST_DAYS - 1)->format('Y-m-d'));
    }
}
