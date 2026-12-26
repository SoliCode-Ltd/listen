<?php

namespace App\Support\Billing;

use App\Models\Expense;
use App\Services\Acquisition\SourceReport;
use App\Services\LocalizedPricingService;
use App\Support\Acquisition\Channels;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Billing → Spending, "Your ads": for each ad network, what it cost in a period beside what the
 * site itself counted from it: new members, new paying members, and what they first paid.
 *
 * - The cost is the Advertising spending kept for the network: Google Ads' arrives by itself
 *   (AdSpendFeed), and Facebook's too once a key is kept (MetaAdSpend); another network's is
 *   typed in (the spending form's "Ad network"), for one day or for a stretch of days it is
 *   then spread evenly over.
 * - New members and first payments are the site's own record of where each member came from
 *   (SourceReport), never the networks' counts, so the networks are measured the same way.
 *   Admins and the team's test members are left out, as on the figures page.
 * - Days are Cairo days (the Google Ads account's, and the figures page's). "Last 7 days" and
 *   "Last 30 days" are whole days, ending yesterday; today is its own, unfinished, period.
 * - A network's boxes are in the currency its cost is charged in; "All ads together" is in the
 *   currency Google Ads is charged in, at the rate the site uses for its prices today.
 */
final class AdsAtAGlance
{
    public const ZONE = SalesFiguresReport::ZONE;

    public const PERIODS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'Last 7 days', 'month' => 'Last 30 days'];

    /** Every ad network a member can have come from. */
    public const NETWORKS = [Channels::GOOGLE_ADS, Channels::META_ADS, Channels::CHATGPT_ADS, Channels::TIKTOK_ADS, Channels::OTHER_ADS];

    /** Shown even with nothing to show: the two the business advertises on. */
    public const ALWAYS = [Channels::GOOGLE_ADS, Channels::META_ADS];

    /** The spending line's own place for its network and the last day it covers (Expense::meta). */
    public const NETWORK = 'network';

    public const UNTIL = 'until';

    /** How far back a typed-in cost may begin and still reach into a period. */
    private const LONGEST_STRETCH_DAYS = 92;

    public function __construct(
        private readonly SourceReport $sources,
        private readonly LocalizedPricingService $pricing,
    ) {}

    /**
     * The networks a cost is typed in for: Google Ads' arrives by itself, and typing it too
     * would count it twice.
     *
     * @return array<string, string>
     */
    public static function typedNetworks(): array
    {
        return collect(self::NETWORKS)->reject(fn (string $key): bool => $key === Channels::GOOGLE_ADS)
            ->mapWithKeys(fn (string $key): array => [$key => Channels::label($key)])->all();
    }

    /** The network a spending line is for, or null when it is not an ad network's cost. */
    public static function networkOf(Expense $expense): ?string
    {
        if ($expense->category !== Expense::ADS) {
            return null;
        }
        if ($expense->source === Expense::SOURCE_GOOGLE_ADS) {
            return Channels::GOOGLE_ADS;
        }
        if ($expense->source === Expense::SOURCE_META_ADS) {
            return Channels::META_ADS;
        }
        $network = (string) ($expense->meta[self::NETWORK] ?? '');

        return isset(self::typedNetworks()[$network]) ? $network : null;
    }

    /** The last day a typed-in cost covers: its own day unless a later one was given. */
    public static function lastDayOf(Expense $expense): string
    {
        $first = $expense->spent_on->format('Y-m-d');
        $until = (string) ($expense->meta[self::UNTIL] ?? '');

        return self::networkOf($expense) !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) === 1 && $until > $first ? $until : $first;
    }

    /**
     * A period's days.
     *
     * @return array{key: string, first: string, last: string, days: int, running: bool, label: string, from: CarbonImmutable, to: CarbonImmutable}
     */
    public static function window(string $period, ?CarbonInterface $now = null): array
    {
        $period = isset(self::PERIODS[$period]) ? $period : 'week';
        $today = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(self::ZONE)->startOfDay();
        [$first, $last] = match ($period) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'month' => [$today->subDays(30), $today->subDay()],
            default => [$today->subDays(7), $today->subDay()],
        };
        $label = $first->equalTo($last)
            ? $first->format('j M').($period === 'today' ? ', so far' : '')
            : ($first->month === $last->month ? $first->format('j').' to '.$last->format('j M') : $first->format('j M').' to '.$last->format('j M'));

        return [
            'key' => $period,
            'first' => $first->format('Y-m-d'),
            'last' => $last->format('Y-m-d'),
            'days' => (int) $first->diffInDays($last) + 1,
            'running' => $period === 'today',
            'label' => $label,
            // The same days as moments, in the time the database keeps (the query builder does not convert).
            'from' => $first->utc(),
            'to' => $last->addDay()->utc(),
        ];
    }

    /**
     * @return array{window: array<string, mixed>, networks: list<array<string, mixed>>, all: array<string, mixed>, notes: list<string>}
     */
    public function figures(string $period, ?CarbonInterface $now = null): array
    {
        $window = self::window($period, $now);
        $costs = $this->costs($window);
        // The team's own test members are no ad's result, as on the figures page (SalesFiguresReport).
        $tests = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) config('services.voice_ratings.test_members', '')) ?: [])));
        $signUps = $this->sources->signUps($window['from'], $window['to'], $tests);
        $firsts = $this->sources->firstPayments($window['from'], $window['to'], $tests);
        $lost = [];

        // Google Ads' currency is the one the whole is added up in: the budget is set in it.
        $home = $costs['currency'][Channels::GOOGLE_ADS] ?? 'USD';
        $networks = [];
        $all = ['spent' => $this->sum($costs['every'], $home, $lost), 'sign_ups' => 0, 'sales' => 0, 'money' => 0.0];
        $costless = [];
        foreach (self::NETWORKS as $key) {
            $spent = $costs['by'][$key] ?? null;
            // Facebook answers for these days itself: one with no line is a day it spent nothing.
            if ($spent === null && $key === Channels::META_ADS && MetaAdSpend::answersFor($window['first'], $now)) {
                $spent = [];
            }
            $members = (int) ($signUps[$key] ?? 0);
            $sales = (int) ($firsts[$key]['sales'] ?? 0);
            if ($spent === null && $members === 0 && $sales === 0 && ! in_array($key, self::ALWAYS, true)) {
                continue;
            }
            $currency = $costs['currency'][$key] ?? ($key === Channels::GOOGLE_ADS ? $home : 'USD');
            $money = $this->sum($this->major($firsts[$key]['money'] ?? []), $currency, $lost);
            $cost = $spent === null ? null : $this->sum($spent, $currency, $lost);

            $networks[] = $this->row(Channels::label($key), $currency, $cost, $members, $sales, $money, $window['days']) + [
                'key' => $key,
                'how' => $this->how($key, $spent !== null, $costs['by_hand'][$key] ?? false, $now),
                // What stands in the "Spent" box when there is no cost to show.
                'missing' => $key === Channels::META_ADS && MetaAdSpend::connected() ? 'Not arriving' : 'Not typed in',
                // Beside a cost in another currency, the same in the one the whole is added up in.
                'about' => $currency === $home || $cost === null ? null : [
                    'spent' => self::amount($this->convert($cost, $currency, $home, $lost), $home),
                    'per_sale' => $sales > 0 ? self::amount($this->convert($cost / $sales, $currency, $home, $lost), $home) : null,
                ],
            ];
            if ($spent === null && ($members > 0 || $sales > 0)) {
                $costless[$key === Channels::META_ADS && MetaAdSpend::connected() ? 'stopped' : 'typed'][] = Channels::label($key);
            }
            $all['sign_ups'] += $members;
            $all['sales'] += $sales;
            $all['money'] += $this->convert($money, $currency, $home, $lost);
        }

        $notes = [];
        if (isset($costless['typed'])) {
            $notes[] = '"All ads together" is without the cost of '.implode(' and ', $costless['typed']).', which is not typed in for these days: its cost for each sale is really higher.';
        }
        if (isset($costless['stopped'])) {
            $notes[] = '"All ads together" is without the cost of '.implode(' and ', $costless['stopped']).', which is not arriving for these days: its cost for each sale is really higher.';
        }
        $loose = $this->sum($costs['loose'], $home, $lost);
        if (abs($loose) >= 0.005) {
            $notes[] = '"All ads together" includes '.self::amount($loose, $home).' of advertising spending that names no ad network.';
        }
        if ($window['running']) {
            $facebook = MetaAdSpend::arriving($now) ? MetaAdSpend::lastReceived() : null;
            $notes[] = 'Today is not over: Google Ads\' cost for today is what it had sent by '.$this->lastSentAt()
                .($facebook === null ? '' : ', and Facebook\'s what it had reported by '.Carbon::parse($facebook['at'])->setTimezone(self::ZONE)->format('H:i')).'.';
        }
        $zone = MetaAdSpend::coveredFrom() !== null ? MetaAdSpend::zone() : null;
        if ($zone !== null && $zone !== self::ZONE) {
            $notes[] = 'Facebook counts its days in its ad account\'s own time ('.$zone.'), not Cairo\'s: a day\'s cost can sit a few hours off the day here.';
        }
        if ($lost !== []) {
            $notes[] = 'Left out, because the site has no exchange rate for them: amounts in '.implode(', ', array_keys($lost)).'.';
        }

        return [
            'window' => $window,
            'networks' => $networks,
            'all' => $this->row('All ads together', $home, $all['spent'], $all['sign_ups'], $all['sales'], $all['money'], $window['days']),
            'notes' => $notes,
        ];
    }

    /**
     * One row of boxes, its figures already as text.
     *
     * @return array<string, mixed>
     */
    private function row(string $label, string $currency, ?float $cost, int $members, int $sales, float $money, int $days): array
    {
        return [
            'label' => $label,
            'currency' => $currency,
            'spent' => $cost === null ? null : self::amount($cost, $currency),
            'spent_a_day' => $cost !== null && $days > 1 ? self::amount($cost / $days, $currency).' a day' : null,
            'sign_ups' => number_format($members),
            'per_sign_up' => $cost !== null && $members > 0 ? self::amount($cost / $members, $currency).' each' : null,
            'sales' => number_format($sales),
            'sales_share' => $members > 0 && $sales > 0 ? SourceReport::percent($sales, $members).' of the sign-ups' : null,
            'per_sale' => $cost !== null && $sales > 0 ? self::amount($cost / $sales, $currency) : null,
            'money' => $sales > 0 ? self::amount($money, $currency) : null,
            // What the sales brought against what the ads cost, when both are known.
            'back' => $cost !== null && $cost > 0 && $sales > 0 ? number_format($money / $cost * 100).'% of the cost' : null,
        ];
    }

    /**
     * The period's advertising spending: by network, the lines that name none, and all of it.
     * A typed-in cost that covers several days gives the period its share of them.
     *
     * @param  array<string, mixed>  $window
     * @return array{by: array<string, array<string, float>>, by_hand: array<string, bool>, currency: array<string, string>, loose: array<string, float>, every: array<string, float>}
     */
    private function costs(array $window): array
    {
        $by = $byHand = $loose = $every = [];
        $earliest = Carbon::parse($window['first'])->subDays(self::LONGEST_STRETCH_DAYS)->format('Y-m-d');

        foreach (Expense::query()->where('category', Expense::ADS)->whereDate('spent_on', '>=', $earliest)->whereDate('spent_on', '<=', $window['last'])->orderBy('spent_on')->get() as $expense) {
            $network = self::networkOf($expense);
            $amount = (int) $expense->amount_minor / 100;
            if ($expense->repeats_monthly && $network === null) {
                // Paid again each month: counted on each of its days that falls in the period.
                $share = count(array_filter($expense->paidOn(Carbon::parse($window['last'])), fn (string $day): bool => $day >= $window['first'] && $day <= $window['last']));
            } else {
                $first = $expense->spent_on->format('Y-m-d');
                $last = self::lastDayOf($expense);
                $covered = (int) Carbon::parse($first)->diffInDays(Carbon::parse($last)) + 1;
                $from = max($first, $window['first']);
                $to = min($last, $window['last']);
                $share = $from > $to ? 0 : ((int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1) / $covered;
            }
            if ($share <= 0) {
                continue;
            }
            $currency = strtoupper((string) $expense->currency);
            $every[$currency] = ($every[$currency] ?? 0) + $amount * $share;
            if ($network === null) {
                $loose[$currency] = ($loose[$currency] ?? 0) + $amount * $share;

                continue;
            }
            $by[$network][$currency] = ($by[$network][$currency] ?? 0) + $amount * $share;
            $byHand[$network] = ($byHand[$network] ?? false) || ! $expense->isAutomatic();
        }

        // What each network is charged in: the period's largest cost, else its latest line, whatever the day.
        $currency = [];
        foreach (self::NETWORKS as $network) {
            if (isset($by[$network])) {
                $currency[$network] = (string) array_key_first(collect($by[$network])->sortByDesc(fn (float $amount): float => abs($amount))->all());

                continue;
            }
            $latest = Expense::query()->where('category', Expense::ADS)
                ->when($network === Channels::GOOGLE_ADS,
                    fn ($q) => $q->where('source', Expense::SOURCE_GOOGLE_ADS),
                    fn ($q) => $q->where(fn ($q) => $q
                        ->where(fn ($q) => $q->where('source', Expense::SOURCE_MANUAL)->where('meta->'.self::NETWORK, $network))
                        ->when($network === Channels::META_ADS, fn ($q) => $q->orWhere('source', Expense::SOURCE_META_ADS))))
                ->orderByDesc('spent_on')->orderByDesc('id')->value('currency');
            // With no line at all yet, what Facebook said its ad account is charged in.
            $latest = is_string($latest) && $latest !== '' ? $latest : ($network === Channels::META_ADS ? MetaAdSpend::currency() : null);
            if (is_string($latest) && $latest !== '') {
                $currency[$network] = strtoupper($latest);
            }
        }

        return ['by' => $by, 'by_hand' => $byHand, 'currency' => $currency, 'loose' => $loose, 'every' => $every];
    }

    /** Where a network's cost comes from, said under its name. */
    private function how(string $network, bool $hasCost, bool $typed, ?CarbonInterface $now = null): string
    {
        if ($network === Channels::GOOGLE_ADS) {
            $last = AdSpendFeed::lastReceived();

            return 'All its campaigns together. '.($last === null
                ? 'Their cost is not arriving by itself yet: "Automatic Google Ads spend" sets it up.'
                : 'Their cost arrives by itself, last '.Carbon::parse($last['at'])->diffForHumans().'.');
        }

        // Facebook's once a key is kept: when it last answered, or that it stopped and where to see why.
        $standing = $network === Channels::META_ADS && ! ($hasCost && $typed) ? MetaAdSpend::standing($now) : null;
        if ($standing !== null && (MetaAdSpend::connected() || $hasCost)) {
            return $standing;
        }

        return $hasCost
            ? ($typed ? 'Its cost is typed in by hand.' : 'Its cost arrives by itself.')
            : 'No cost typed in for these days: "Add spending", Advertising, then this network.'
                .($network === Channels::META_ADS ? ' Or let it arrive by itself: "Automatic Facebook ads spend".' : '');
    }

    private function lastSentAt(): string
    {
        $last = AdSpendFeed::lastReceived();

        return $last === null ? 'its last sending' : Carbon::parse($last['at'])->setTimezone(self::ZONE)->format('H:i').' Cairo time';
    }

    /**
     * Payments' own smallest units to whole amounts (a dinar has a thousand, a yen none).
     *
     * @param  array<string, int>  $minor
     * @return array<string, float>
     */
    private function major(array $minor): array
    {
        $out = [];
        foreach ($minor as $currency => $amount) {
            $out[$currency] = $amount / match (true) {
                in_array($currency, ['JPY', 'KRW', 'VND', 'CLP', 'IDR', 'IQD'], true) => 1,
                in_array($currency, ['BHD', 'KWD', 'OMR', 'JOD', 'TND', 'LYD'], true) => 1000,
                default => 100,
            };
        }

        return $out;
    }

    /**
     * Amounts in several currencies as one, in $to.
     *
     * @param  array<string, float>  $amounts
     * @param  array<string, true>  $lost  currencies the site has no rate for, gathered
     */
    private function sum(array $amounts, string $to, array &$lost): float
    {
        $sum = 0.0;
        foreach ($amounts as $currency => $amount) {
            $sum += $this->convert((float) $amount, (string) $currency, $to, $lost);
        }

        return $sum;
    }

    /** @param  array<string, true>  $lost */
    private function convert(float $amount, string $from, string $to, array &$lost): float
    {
        if ($from === $to || $amount == 0.0) {
            return $amount;
        }
        $rates = [];
        foreach ([$from, $to] as $currency) {
            $rates[$currency] = $currency === 'USD' ? 1.0 : (float) rescue(fn () => $this->pricing->unitsPerUsd($currency), 0.0, false);
            if ($rates[$currency] <= 0) {
                $lost[$currency] = true;

                return 0.0;
            }
        }

        return $amount / $rates[$from] * $rates[$to];
    }

    /** An amount as it is read: E£1,234 or $35.00; only those under a hundred keep their cents. */
    public static function amount(float $amount, string $currency): string
    {
        $sign = match ($currency) {
            'EGP' => 'E£',
            'USD' => '$',
            'GBP' => '£',
            'EUR' => '€',
            default => $currency.' ',
        };

        return ($amount < 0 ? '−' : '').$sign.number_format(abs($amount), round(abs($amount), 2) >= 100 ? 0 : 2);
    }
}
