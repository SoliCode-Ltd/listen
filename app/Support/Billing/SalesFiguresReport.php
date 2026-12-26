<?php

namespace App\Support\Billing;

use App\Services\Acquisition\SourceReport;
use App\Support\Acquisition\Channels;
use App\Support\PlanCostEstimate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Billing → Sign-up and sales figures (App\Filament\Pages\SalesFigures): the totals an ads review
 * asks the site's own database for, as lines of text the owner can read, copy or download.
 *
 *   1. new accounts per day, and by the country they signed up from;
 *   2. the path from sign-up to a first voice and a first payment, by country, and for members
 *      who came from Google Ads (the site's own source record, App\Models\MemberSource);
 *   3. paid orders by the member's country, every way of paying, new and repeat;
 *   4. where members came from, per week (App\Services\Acquisition\SourceReport);
 *   5. what a paying member is worth, by the month of their first payment;
 *   6. how much voice free and paying members use, and what a minute costs;
 *   7. a daily table of sign-ups, first payments and money, Gulf six against the rest.
 *
 * Totals only: no name, email, account id or card. Days are Africa/Cairo days, ending on the
 * chosen day. Money is in US dollars, refunds taken off, at the site's kept rates (or the table
 * below where it has none). Admin accounts and the test members are left out. It only reads.
 */
class SalesFiguresReport
{
    public const ZONE = 'Africa/Cairo';

    private const GULF = ['SA', 'KW', 'QA', 'AE', 'BH', 'OM'];

    private const IRAQ_LEBANON = ['IQ', 'LB'];

    private const OTHER_ARAB = ['DZ', 'MA', 'TN', 'LY', 'SD', 'SY', 'YE', 'JO', 'PS', 'MR', 'SO', 'DJ', 'KM'];

    /** Always shown on their own, even with nothing to show. */
    private const NAMED = ['DZ', 'SY', 'SD', 'YE', 'MA', 'TN', 'JO', 'IQ', 'LB', 'LY', 'PS'];

    /** Units of the currency for one US dollar: used only where the site has no kept rate. */
    private const PINNED_RATES = [
        'EGP' => 52.35, 'SAR' => 3.75, 'AED' => 3.6725, 'QAR' => 3.64, 'KWD' => 0.307, 'BHD' => 0.376, 'OMR' => 0.3845,
        'JOD' => 0.709, 'EUR' => 0.92, 'GBP' => 0.79, 'TRY' => 34.0, 'MAD' => 10.0, 'TND' => 3.1, 'DZD' => 134.0, 'IQD' => 1310.0,
        'LBP' => 89500.0, 'LYD' => 4.85, 'CAD' => 1.36, 'AUD' => 1.5, 'INR' => 83.0, 'PKR' => 279.0, 'MYR' => 4.4, 'SEK' => 10.5, 'CHF' => 0.88,
    ];

    /**
     * @param  string|null  $toDay  the report's last day (Y-m-d, a Cairo day); today when null
     * @return list<string>
     */
    public static function lines(?string $toDay = null): array
    {
        $to = Carbon::parse(($toDay ?: Carbon::now(self::ZONE)->toDateString()).' 00:00:00', self::ZONE);
        $w90 = [$to->copy()->subDays(91)->toDateString(), $to->toDateString()];
        $w30 = [$to->copy()->subDays(30)->toDateString(), $to->copy()->addDay()->toDateString()];
        $w30full = [$w30[0], $to->toDateString()];
        $dec = [$to->copy()->startOfMonth()->toDateString(), $w30[1]];
        $months = array_map(static fn (int $back): string => $to->copy()->startOfMonth()->subMonthsNoOverflow($back)->format('Y-m'), [3, 2, 1, 0]);
        $checkMonth = $months[1];
        $since = $to->copy()->subDays(63)->toDateString();
        // A window's days in words: its last day is the one before its end.
        $span = static fn (array $w): string => Carbon::parse($w[0])->format('j M').' - '.Carbon::parse($w[1])->subDay()->format('j M Y');
        [$l90, $l30, $l30full, $lDec] = [$span($w90), $span($w30), $span($w30full), $span($dec)];

        $out = [];
        $p = static function (string $line = '') use (&$out): void {
            $out[] = $line;
        };
        $row = static function (array $cells) use (&$out): void {
            $out[] = implode(' | ', array_map(static fn ($c): string => is_float($c) ? number_format($c, 2, '.', '') : (string) $c, $cells));
        };

        $utc = static fn (string $cairoDay): string => Carbon::parse($cairoDay.' 00:00:00', self::ZONE)->utc()->toDateTimeString();
        $dayOf = static fn (?string $utcTime): ?string => $utcTime ? Carbon::parse($utcTime, 'UTC')->setTimezone(self::ZONE)->toDateString() : null;
        $inDays = static fn (?string $day, array $w): bool => $day !== null && $day >= $w[0] && $day < $w[1];
        $pct = static fn (int|float $part, int|float $whole): string => $whole > 0 ? number_format($part / $whole * 100, 1).'%' : '-';
        $money = static fn (float $v): string => '$'.number_format($v, 0, '.', ',');
        $median = static function (array $values): ?float {
            if ($values === []) {
                return null;
            }
            sort($values);
            $n = count($values);

            return $n % 2 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
        };
        $group = static fn (?string $c): string => match (true) {
            $c === null || $c === '' => 'unknown country',
            in_array($c, self::GULF, true) => 'Gulf six',
            in_array($c, self::IRAQ_LEBANON, true) => 'Iraq + Lebanon',
            $c === 'EG' => 'Egypt',
            in_array($c, self::OTHER_ARAB, true) => 'other Arab',
            default => 'rest of world',
        };
        $groups = ['Gulf six', 'Iraq + Lebanon', 'Egypt', 'other Arab', 'rest of world', 'unknown country'];
        $gulfOrNot = static fn (?string $c): string => in_array((string) $c, self::GULF, true) ? 'gulf' : 'other';
        $has = static fn (string $table, ?string $column = null): bool => Schema::hasTable($table) && ($column === null || Schema::hasColumn($table, $column));

        // ── Who is left out, and the dollar rates ─────────────────────────────────────────────
        $tests = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) config('services.voice_ratings.test_members', '')) ?: [])));
        $admins = DB::table('users')->where('is_admin', true)->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $skip = array_values(array_unique(array_merge($tests, $admins)));

        $kept = [];
        try {
            $cached = Cache::get('billing:usd_fx_rates:v3');
            $kept = is_array($cached) ? $cached : [];
        } catch (Throwable) {
            $kept = [];
        }
        $rateUsed = [];
        $unconverted = [];
        $divisor = static fn (string $currency): int => match (true) {
            in_array($currency, ['JPY', 'KRW', 'VND', 'CLP', 'IDR', 'IQD'], true) => 1,
            in_array($currency, ['BHD', 'KWD', 'OMR', 'JOD', 'TND', 'LYD'], true) => 1000,
            default => 100,
        };
        $usd = static function (int $minor, ?string $currency, bool $aPayment = false) use ($kept, $divisor, &$rateUsed, &$unconverted): float {
            $currency = strtoupper(trim((string) $currency)) ?: 'USD';
            if ($currency === 'USD') {
                return $minor / 100;
            }
            $rate = (float) ($kept[$currency] ?? 0);
            $from = 'the site\'s kept rate';
            if ($rate <= 0) {
                $rate = (float) (self::PINNED_RATES[$currency] ?? 0);
                $from = 'this report\'s own table';
            }
            if ($rate <= 0) {
                $unconverted[$currency] = ($unconverted[$currency] ?? 0) + ($aPayment ? 1 : 0);

                return 0.0;
            }
            $rateUsed[$currency] = [$rate, $from];

            return $minor / $divisor($currency) / $rate;
        };

        // Who came from Google Ads: the site's source record says so (member_sources, kept at sign-up).
        // An account with no record (made before the record began), or whose record says nothing could
        // be kept, counts only where a Google click id was kept on it, which mostly happens at
        // checkout, as the admin's own source report reads them (SourceReport::place).
        $sourced = $has('member_sources');
        $clicked = "u.ads_click_id is not null and u.ads_click_id <> ''";
        $fromAd = $sourced
            ? "case when ms.id is not null and ms.channel <> '".Channels::UNKNOWN."' then (case when ms.channel = '".Channels::GOOGLE_ADS."' then 1 else 0 end) when ".$clicked.' then 1 else 0 end'
            : 'case when '.$clicked.' then 1 else 0 end';
        $recordedOn = $sourced ? $dayOf(DB::table('member_sources')->min('created_at')) : null;

        // ── Payments: every kept payment, oldest first ────────────────────────────────────────
        $kind = static function (?string $description, string $method): string {
            $d = (string) $description;

            return match (true) {
                stripos($d, 'Extra Credits') !== false, stripos($d, 'pack') !== false => 'extra credits',
                stripos($d, 'Subscription creation') !== false => 'subscription start',
                stripos($d, 'Subscription update') !== false => 'subscription renewal or change',
                in_array($method, ['instapay', 'vodafone_cash'], true) => 'plan paid by hand',
                default => 'other',
            };
        };
        $byHand = static fn (string $method): bool => in_array($method, ['instapay', 'vodafone_cash'], true);

        $payments = [];
        $firstAt = [];
        $firstRef = [];
        $perUser = [];
        $refundedAway = 0;
        $rows = DB::table('payments as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->when($sourced, static fn ($q) => $q->leftJoin('member_sources as ms', 'ms.user_id', '=', 'p.user_id'))
            ->when($skip !== [], static fn ($q) => $q->where(static fn ($w) => $w->whereNull('p.user_id')->orWhereNotIn('p.user_id', $skip)))
            ->orderBy('p.paid_at')->orderBy('p.id')
            ->get(['p.user_id', 'p.paid_at', 'p.amount_minor', 'p.refunded_minor', 'p.currency', 'p.method', 'p.card_country', 'p.description', 'p.reference',
                'u.country_code', 'u.created_at as joined_at', DB::raw($fromAd.' as from_ad')]);
        foreach ($rows as $r) {
            $net = max(0, (int) $r->amount_minor - (int) $r->refunded_minor);
            if ($net <= 0) {
                $refundedAway++;

                continue;
            }
            $uid = $r->user_id !== null ? (int) $r->user_id : null;
            $first = $uid !== null && ! isset($firstAt[$uid]);
            if ($first) {
                $firstAt[$uid] = (string) $r->paid_at;
                $firstRef[$uid] = (string) $r->reference;
            }
            $payment = [
                'u' => $uid, 'at' => (string) $r->paid_at, 'day' => $dayOf((string) $r->paid_at), 'usd' => $usd($net, $r->currency, true),
                'kind' => $kind($r->description, (string) $r->method), 'method' => (string) $r->method, 'card' => $r->card_country ? strtoupper((string) $r->card_country) : null,
                'country' => $r->country_code ? strtoupper((string) $r->country_code) : null, 'first' => $first, 'ad' => (int) $r->from_ad === 1,
                'joined' => $r->joined_at ? (string) $r->joined_at : null, 'deleted' => $uid === null,
            ];
            $payments[] = $payment;
            if ($uid !== null) {
                $perUser[$uid][] = count($payments) - 1;
            }
        }
        unset($rows);

        // ── Accounts made since 22 September ──────────────────────────────────────────────────
        $users = [];
        foreach (DB::table('users as u')->where('u.created_at', '>=', $utc($w90[0]))
            ->when($sourced, static fn ($q) => $q->leftJoin('member_sources as ms', 'ms.user_id', '=', 'u.id'))
            ->where(static fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
            ->when($tests !== [], static fn ($q) => $q->whereNotIn('u.id', $tests))
            ->orderBy('u.id')
            ->select(['u.id', 'u.created_at', 'u.country_code', DB::raw($fromAd.' as from_ad'), DB::raw(($sourced ? 'ms.campaign' : 'null').' as campaign'),
                DB::raw('case when u.email_verified_at is null then 0 else 1 end as verified')])
            ->cursor() as $u) {
            $ad = (int) $u->from_ad === 1;
            $users[(int) $u->id] = ['day' => $dayOf((string) $u->created_at), 'at' => (string) $u->created_at,
                'country' => $u->country_code ? strtoupper((string) $u->country_code) : null, 'ad' => $ad, 'verified' => (int) $u->verified === 1,
                'campaign' => $ad && filled($u->campaign) ? mb_substr((string) $u->campaign, 0, 60) : null];
        }
        $minId = $users === [] ? PHP_INT_MAX : min(array_keys($users));

        // What each of those accounts made: finished studio voices and demo voices.
        $made = [];
        $add = static function (iterable $rows) use (&$made): void {
            foreach ($rows as $g) {
                $id = (int) $g->user_id;
                $made[$id]['n'] = ($made[$id]['n'] ?? 0) + (int) $g->n;
                $made[$id]['s'] = ($made[$id]['s'] ?? 0) + (float) $g->s;
                $made[$id]['c'] = ($made[$id]['c'] ?? 0) + (float) $g->c;
            }
        };
        $sums = 'user_id, count(*) as n, coalesce(sum(duration_seconds), 0) as s, coalesce(sum(tts_cost_estimate_usd), 0) as c';
        $add(DB::table('audio_generations')->where('user_id', '>=', $minId)->where('status', 'done')->groupBy('user_id')->selectRaw($sums)->get());
        if ($has('demo_voice_generations', 'user_id')) {
            $add(DB::table('demo_voice_generations')->whereNotNull('user_id')->where('user_id', '>=', $minId)->groupBy('user_id')->selectRaw($sums)->get());
        }

        // ── Plans, and the plan each payer is on ──────────────────────────────────────────────
        $planSlug = [];
        $planRow = [];
        $priceToPlan = [];
        foreach (DB::table('plans')->get() as $plan) {
            $planSlug[(int) $plan->id] = (string) $plan->slug;
            $planRow[(string) $plan->slug] = $plan;
            foreach (['monthly' => $plan->stripe_price_monthly ?? null, 'yearly' => $plan->stripe_price_yearly ?? null] as $cycle => $price) {
                if (filled($price)) {
                    $priceToPlan[(string) $price] = $plan->slug.' '.$cycle;
                }
            }
        }
        $cardPlan = [];
        if ($has('billing_subscriptions')) {
            foreach (DB::table('billing_subscriptions')->orderBy('created_at')->orderBy('id')->get(['user_id', 'stripe_price']) as $s) {
                $cardPlan[(int) $s->user_id] ??= $priceToPlan[(string) $s->stripe_price] ?? null;
            }
        }
        $nowPlan = [];
        $activePlan = [];
        foreach (DB::table('subscriptions')->orderBy('id')->get(['user_id', 'plan_id', 'status']) as $s) {
            $nowPlan[(int) $s->user_id] = $planSlug[(int) $s->plan_id] ?? 'unknown';
            if ((string) $s->status === 'active') {
                $activePlan[(int) $s->user_id] = $planSlug[(int) $s->plan_id] ?? 'unknown';
            }
        }
        $manualPlan = [];
        $manualIds = [];
        foreach ($firstRef as $ref) {
            if (str_starts_with($ref, 'manual:')) {
                $manualIds[] = (int) substr($ref, 7);
            }
        }
        if ($manualIds !== [] && $has('manual_payment_requests')) {
            foreach (array_chunk($manualIds, 1000) as $chunk) {
                foreach (DB::table('manual_payment_requests')->whereIn('id', $chunk)->get(['id', 'plan_id', 'billing_cycle']) as $m) {
                    $manualPlan[(int) $m->id] = ($planSlug[(int) $m->plan_id] ?? 'unknown').' '.((string) $m->billing_cycle ?: 'monthly').' (paid by hand)';
                }
            }
        }
        $planOf = static function (int $uid) use ($firstRef, $manualPlan, $cardPlan, $nowPlan): string {
            $ref = $firstRef[$uid] ?? '';
            if (str_starts_with($ref, 'manual:')) {
                return $manualPlan[(int) substr($ref, 7)] ?? 'unknown (paid by hand)';
            }

            return $cardPlan[$uid] ?? (isset($nowPlan[$uid]) ? $nowPlan[$uid].' (plan now, cycle not known)' : 'unknown');
        };

        // ══ The report ════════════════════════════════════════════════════════════════════════
        $p('Sign-up and sales figures, to '.$to->format('j M Y').' (Africa/Cairo days)');
        $p('Made '.Carbon::now(self::ZONE)->format('j M Y H:i').' Cairo time, on '.parse_url((string) config('app.url'), PHP_URL_HOST).', database '.DB::connection()->getDriverName().'.');
        $p();
        $p('== 0. What was read, and what was assumed ==');
        $p('Tables and columns: users (id, created_at, country_code, is_admin, whether ads_click_id and email_verified_at are set); payments (user_id, paid_at, amount_minor, refunded_minor, currency, method, card_country, description, reference); audio_generations and demo_voice_generations (user_id, status, duration_seconds, tts_cost_estimate_usd, created_at); plans; subscriptions (user_id, plan_id, status); billing_subscriptions (user_id, stripe_price); manual_payment_requests (plan_id, billing_cycle, country_code, status); member_sources and the older traces, through the admin\'s own source report; provider_spend.');
        $p('Days are Africa/Cairo days. Left out: '.count($admins).' admin accounts and '.count($tests).' test members. A deleted account is gone from the sign-up counts; its payments are kept and shown as "deleted accounts".');
        $p('Sign-up country: users.country_code, which the site sets once, at the member\'s first sign-in, from the visitor\'s network address. It is not the card\'s country. Accounts with no country recorded are shown as "unknown country".');
        $p('A payment: one row of the site\'s payment ledger (each successful card charge imported from the payment processor, and each approved pay-by-hand request), counted when anything of it is kept after refunds. '.$refundedAway.' fully refunded payments are left out.');
        $p('"New" is a member\'s first kept payment ever. "Repeat" is any later one: a renewal, a plan change or extra credits (extra credits are also shown on their own, told by the payment\'s description).');
        $p('"Used" means at least one finished voice in the studio or one demo voice under the account.');
        $p('"From Google Ads" follows the site\'s own source record, kept at sign-up'.($recordedOn ? ' since '.Carbon::parse($recordedOn)->format('j M Y') : ' (nothing is recorded yet)')
            .'. An account with no record, or whose record says nothing could be kept, counts only where a Google click id was kept on it, which mostly happens at checkout: so before that day, and for those members, this marks payers more than sign-ups.');
        $p('Plan: the payment row does not hold the plan. For a card payer it is the plan of their card subscription as it stands now; for a pay-by-hand payer, the plan of that request; else the plan of their account now.');
        $ledgerLast = DB::table('payments')->max('paid_at');
        $p('Ledger: '.count($payments).' kept payments in all; the latest is from '.($ledgerLast ? Carbon::parse($ledgerLast, 'UTC')->setTimezone(self::ZONE)->format('j M Y H:i') : 'never').' Cairo time.');
        $recent = [];
        foreach ($payments as $pm) {
            if ($inDays($pm['day'], $w30)) {
                $recent[$pm['method']] = ($recent[$pm['method']] ?? 0) + 1;
            }
        }
        arsort($recent);
        $p('Payments '.$l30.' by way of paying: '.implode(', ', array_map(static fn ($m, $n): string => ($m ?: 'not recorded').' '.$n, array_keys($recent), $recent)).'.');

        // ── 1. Registrations ──────────────────────────────────────────────────────────────────
        $p();
        $p('== 1. New accounts per day, '.$l30.' ==');
        $perDay = [];
        $perCountry = [];
        $total30 = ['all' => 0, 'ad' => 0, 'verified' => 0, 'used' => 0];
        foreach ($users as $id => $u) {
            if (! $inDays($u['day'], $w30)) {
                continue;
            }
            $g = $group($u['country']);
            $perDay[$u['day']]['all'] = ($perDay[$u['day']]['all'] ?? 0) + 1;
            $perDay[$u['day']][$g] = ($perDay[$u['day']][$g] ?? 0) + 1;
            $perDay[$u['day']]['ad'] = ($perDay[$u['day']]['ad'] ?? 0) + ($u['ad'] ? 1 : 0);
            if ($u['day'] < $w30full[1]) {
                $total30['all']++;
                $total30['ad'] += $u['ad'] ? 1 : 0;
                $total30['verified'] += $u['verified'] ? 1 : 0;
                $total30['used'] += isset($made[$id]) ? 1 : 0;
                $c = $u['country'] ?? 'unknown';
                $perCountry[$c]['all'] = ($perCountry[$c]['all'] ?? 0) + 1;
                $perCountry[$c]['ad'] = ($perCountry[$c]['ad'] ?? 0) + ($u['ad'] ? 1 : 0);
            }
        }
        ksort($perDay);
        $row(array_merge(['day', 'all'], $groups, ['from Google Ads']));
        foreach ($perDay as $day => $d) {
            $row(array_merge([$day, $d['all'] ?? 0], array_map(static fn (string $g) => $d[$g] ?? 0, $groups), [$d['ad'] ?? 0]));
        }
        $p('Total '.$l30full.': '.$total30['all'].' new accounts. Of them: '.$total30['ad'].' came from Google Ads ('.$pct($total30['ad'], $total30['all']).'), '
            .$total30['verified'].' confirmed their email ('.$pct($total30['verified'], $total30['all']).'), '.$total30['used'].' made at least one voice ('.$pct($total30['used'], $total30['all']).').');
        $p('By sign-up country, '.$l30full.' (new accounts, of them from Google Ads):');
        uasort($perCountry, static fn (array $a, array $b): int => $b['all'] <=> $a['all']);
        $shown = 0;
        $rest = ['all' => 0, 'ad' => 0, 'n' => 0];
        foreach ($perCountry as $c => $d) {
            if ($shown < 30) {
                $row([$c, $d['all'], $d['ad'] ?? 0]);
                $shown++;
            } else {
                $rest['all'] += $d['all'];
                $rest['ad'] += $d['ad'] ?? 0;
                $rest['n']++;
            }
        }
        if ($rest['n'] > 0) {
            $row([$rest['n'].' other countries', $rest['all'], $rest['ad']]);
        }

        // ── 2. Funnel ─────────────────────────────────────────────────────────────────────────
        $p();
        $p('== 2. From sign-up to first payment, accounts made '.$l90.' ==');
        $p('Accounts made in December have had little time to pay, so the paid share of the whole window understates what the older ones reach.');
        $funnel = [];
        $bump = static function (array &$bucket, array $u, bool $used, ?float $days): void {
            $bucket['reg'] = ($bucket['reg'] ?? 0) + 1;
            $bucket['used'] = ($bucket['used'] ?? 0) + ($used ? 1 : 0);
            if ($days !== null) {
                $bucket['paid'] = ($bucket['paid'] ?? 0) + 1;
                $bucket['days'][] = $days;
            }
        };
        foreach ($users as $id => $u) {
            if (! $inDays($u['day'], $w90)) {
                continue;
            }
            $days = isset($firstAt[$id]) ? max(0, (strtotime($firstAt[$id]) - strtotime($u['at'])) / 86400) : null;
            $used = isset($made[$id]);
            $keys = ['c:'.($u['country'] ?? 'unknown'), 'g:'.$group($u['country']), 't:all'];
            if ($recordedOn !== null && $u['day'] >= $recordedOn) {
                $keys[] = 'a:'.($u['ad'] ? 'from Google Ads' : 'not from Google Ads').', '.$group($u['country']);
                $keys[] = 'a:'.($u['ad'] ? 'from Google Ads' : 'not from Google Ads').', all';
                if ($u['campaign'] !== null) {
                    $keys[] = 'k:'.$u['campaign'];
                }
            }
            foreach ($keys as $key) {
                $funnel[$key] ??= [];
                $bump($funnel[$key], $u, $used, $days);
            }
        }
        $funnelRow = static function (string $label, array $b) use ($row, $pct, $median): void {
            $days = $b['days'] ?? [];
            $paid = $b['paid'] ?? 0;
            $within = static fn (float $limit): int => count(array_filter($days, static fn (float $d): bool => $d <= $limit));
            $m = $median($days);
            $row([$label, $b['reg'] ?? 0, $b['used'] ?? 0, $pct($b['used'] ?? 0, $b['reg'] ?? 0), $paid, $pct($paid, $b['reg'] ?? 0), $m === null ? '-' : number_format($m, 1),
                $pct($within(1), $paid), $pct($within(3), $paid), $pct($within(7), $paid), $pct($within(30), $paid)]);
        };
        $row(['sign-up country', 'accounts', 'used', 'used %', 'paid', 'paid %', 'median days to first payment', 'of payers: within 24h', 'within 3 days', 'within 7 days', 'within 30 days']);
        $countries = array_filter($funnel, static fn (string $k): bool => str_starts_with($k, 'c:'), ARRAY_FILTER_USE_KEY);
        uasort($countries, static fn (array $a, array $b): int => ($b['reg'] ?? 0) <=> ($a['reg'] ?? 0));
        $shownCountries = [];
        $other = [];
        foreach ($countries as $key => $b) {
            $code = substr($key, 2);
            if (count($shownCountries) < 30 || in_array($code, self::NAMED, true) || in_array($code, self::GULF, true)) {
                $funnelRow($code, $b);
                $shownCountries[] = $code;
            } else {
                $other['reg'] = ($other['reg'] ?? 0) + ($b['reg'] ?? 0);
                $other['used'] = ($other['used'] ?? 0) + ($b['used'] ?? 0);
                $other['paid'] = ($other['paid'] ?? 0) + ($b['paid'] ?? 0);
                $other['days'] = array_merge($other['days'] ?? [], $b['days'] ?? []);
            }
        }
        if ($other !== []) {
            $funnelRow('all other countries', $other);
        }
        foreach ($groups as $g) {
            $funnelRow('GROUP '.$g, $funnel['g:'.$g] ?? []);
        }
        $funnelRow('ALL', $funnel['t:all'] ?? []);
        if ($recordedOn === null) {
            $p('The site has no source record yet, so these accounts cannot be told apart by where they came from.');
        } else {
            $p('The accounts made since '.Carbon::parse(max($recordedOn, $w90[0]))->format('j M Y').' (the source record\'s first day in this window), by whether they came from Google Ads:');
            foreach (['from Google Ads', 'not from Google Ads'] as $ad) {
                foreach (array_merge($groups, ['all']) as $g) {
                    if (isset($funnel['a:'.$ad.', '.$g])) {
                        $funnelRow(strtoupper($ad).', '.($g === 'all' ? 'ALL' : $g), $funnel['a:'.$ad.', '.$g]);
                    }
                }
            }
            $byCampaign = array_filter($funnel, static fn (string $k): bool => str_starts_with($k, 'k:'), ARRAY_FILTER_USE_KEY);
            uasort($byCampaign, static fn (array $a, array $b): int => ($b['reg'] ?? 0) <=> ($a['reg'] ?? 0));
            if ($byCampaign !== []) {
                $p('Those from Google Ads, by campaign:');
                foreach (array_slice($byCampaign, 0, 12, true) as $key => $b) {
                    $funnelRow(substr($key, 2), $b);
                }
            }
        }

        // ── 3. Paid orders ────────────────────────────────────────────────────────────────────
        $p();
        $p('== 3. Paid orders by the member\'s sign-up country, '.$l90.', every way of paying ==');
        $orders = [];
        $cardCountries = [];
        $startsByCard = [];
        foreach ($payments as $pm) {
            if (! $inDays($pm['day'], $w90)) {
                continue;
            }
            $key = $pm['deleted'] ? 'deleted accounts' : ($pm['country'] ?? 'unknown');
            foreach ([$key, 'G:'.($pm['deleted'] ? 'deleted accounts' : $group($pm['country'])), 'T:all'] as $k) {
                $o = &$orders[$k];
                $o['n'] = ($o['n'] ?? 0) + 1;
                $o['usd'] = ($o['usd'] ?? 0) + $pm['usd'];
                $part = $pm['first'] ? 'new' : 'repeat';
                $o[$part.'_n'] = ($o[$part.'_n'] ?? 0) + 1;
                $o[$part.'_usd'] = ($o[$part.'_usd'] ?? 0) + $pm['usd'];
                if ($pm['kind'] === 'extra credits') {
                    $o['extra_n'] = ($o['extra_n'] ?? 0) + 1;
                    $o['extra_usd'] = ($o['extra_usd'] ?? 0) + $pm['usd'];
                }
                $way = $byHand($pm['method']) ? 'hand' : 'card';
                $o[$way] = ($o[$way] ?? 0) + 1;
                unset($o);
            }
            if ($pm['first'] && ! $byHand($pm['method'])) {
                $cardCountries[$pm['card'] ?? 'not recorded'] = ($cardCountries[$pm['card'] ?? 'not recorded'] ?? 0) + 1;
            }
            if ($pm['kind'] === 'subscription start') {
                $startsByCard[$pm['card'] ?? 'not recorded'] = ($startsByCard[$pm['card'] ?? 'not recorded'] ?? 0) + 1;
            }
        }
        $orderRow = static function (string $label, array $o) use ($row, $money): void {
            $row([$label, $o['n'] ?? 0, $money($o['usd'] ?? 0), $o['new_n'] ?? 0, $money($o['new_usd'] ?? 0), $o['repeat_n'] ?? 0, $money($o['repeat_usd'] ?? 0),
                $o['extra_n'] ?? 0, $money($o['extra_usd'] ?? 0), $o['card'] ?? 0, $o['hand'] ?? 0]);
        };
        $row(['country', 'orders', 'money', 'new orders', 'new money', 'repeat orders', 'repeat money', 'of all: extra-credit orders', 'extra-credit money', 'paid by card or wallet', 'paid by hand']);
        $byCountry = array_filter($orders, static fn (string $k): bool => ! str_starts_with($k, 'G:') && ! str_starts_with($k, 'T:'), ARRAY_FILTER_USE_KEY);
        uasort($byCountry, static fn (array $a, array $b): int => ($b['usd'] ?? 0) <=> ($a['usd'] ?? 0));
        foreach ($byCountry as $c => $o) {
            $orderRow((string) $c, $o);
        }
        foreach (self::NAMED as $c) {
            if (! isset($byCountry[$c])) {
                $orderRow($c.' (none)', []);
            }
        }
        foreach (array_merge($groups, ['deleted accounts']) as $g) {
            $orderRow('GROUP '.$g, $orders['G:'.$g] ?? []);
        }
        $orderRow('ALL', $orders['T:all'] ?? []);
        $p('For deleted accounts the member is gone, so new and repeat cannot be told apart: their orders are shown under repeat.');

        $local = strtoupper((string) (DB::table('site_settings')->where('key', 'pricing_local_country_code')->value('value') ?: 'EG'));
        $p('Ways to pay the site offers: card (and the phone wallets on it) in every country; the two pay-by-hand ways only in '.$local.'.');
        $p('For the Arab countries outside the Gulf, over all time: accounts made '.$l90.', members who ever paid, and how they paid.');
        $everByCountry = [];
        foreach ($payments as $pm) {
            if ($pm['deleted'] || ! in_array((string) $pm['country'], self::NAMED, true)) {
                continue;
            }
            $e = &$everByCountry[$pm['country']];
            $e['payers'][$pm['u']] = true;
            $e['methods'][$pm['method'] ?: 'not recorded'] = ($e['methods'][$pm['method'] ?: 'not recorded'] ?? 0) + 1;
            $e['cards'][$pm['card'] ?? 'not recorded'] = ($e['cards'][$pm['card'] ?? 'not recorded'] ?? 0) + 1;
            unset($e);
        }
        $row(['country', 'accounts '.$l90.'', 'members who ever paid', 'payments by way of paying (all time)', 'payments by card country (all time)']);
        $listing = static function (array $counts): string {
            arsort($counts);

            return $counts === [] ? '-' : implode(', ', array_map(static fn ($k, $n): string => $k.' '.$n, array_keys($counts), $counts));
        };
        foreach (self::NAMED as $c) {
            $row([$c, $funnel['c:'.$c]['reg'] ?? 0, count($everByCountry[$c]['payers'] ?? []), $listing($everByCountry[$c]['methods'] ?? []), $listing($everByCountry[$c]['cards'] ?? [])]);
        }
        if ($has('manual_payment_requests', 'country_code')) {
            $asked = DB::table('manual_payment_requests')->where('created_at', '>=', $utc($w90[0]))->where('created_at', '<', $utc($w90[1]))
                ->groupBy('country_code', 'status')->selectRaw('country_code, status, count(*) as n')->get();
            $p('Pay-by-hand requests made '.$l90.', by the country on the request and outcome: '
                .($asked->isEmpty() ? 'none' : $asked->map(static fn ($a): string => ($a->country_code ?: 'no country').' '.$a->status.' '.$a->n)->implode(', ')).'.');
        }

        // ── 4. Attribution ────────────────────────────────────────────────────────────────────
        $p();
        $p('== 4. Where members came from ==');
        $p('Kept at sign-up: member_sources (channel, detail, campaign, landing path, referring site, when they came, and the same for the first visit). Kept on the account, mostly when the member reaches checkout: users.ads_click_id and ads_click_at (the Google click id). Kept at purchase: ads_purchases (the click id, value, currency, time) and manual_payment_requests.gclid.');
        $p('So the Google click id IS stored for purchases, and the source record tells which sign-ups came from an ad.');
        $p('The site\'s source record starts on '.(SourceReport::recordedSince()?->setTimezone(self::ZONE)->toDateString() ?? 'no date (nothing recorded yet)').'.');
        if ($has('ads_purchases')) {
            $ap = DB::table('ads_purchases')->where('purchased_at', '>=', $utc($since))->groupBy('source')->selectRaw('source, count(*) as n')->get();
            $p('Purchases kept for upload to Google since '.Carbon::parse($since)->format('j M').', by where the click id came from: '.($ap->isEmpty() ? 'none' : $ap->map(static fn ($a): string => ($a->source ?: 'not recorded').' '.$a->n)->implode(', ')).'.');
        }
        $report = app(SourceReport::class);
        $sum = static function (array $moneyByCurrency) use ($usd): float {
            $total = 0.0;
            foreach ($moneyByCurrency as $currency => $minor) {
                $total += $usd((int) $minor, (string) $currency);
            }

            return $total;
        };
        $p('Per week (Cairo weeks of 7 days, the last ending '.$to->format('j M').'): new accounts, those who have paid since, and what they have paid so far.');
        $weekStart = $to->copy()->subDays(62);
        while ($weekStart->toDateString() < $w30[1]) {
            $weekEnd = $weekStart->copy()->addDays(7);
            $built = $report->build($weekStart->copy()->utc(), $weekEnd->copy()->utc());
            $t = $built['totals'];
            $p('-- week of '.$weekStart->toDateString().': '.$t['members'].' new accounts, '.$t['paid'].' paid ('.$pct($t['paid'], $t['members']).'), '.$money($sum($t['money'])).' so far');
            foreach ($built['channels'] as $channel) {
                $row(['   source: '.$channel['label'], $channel['members'], 'paid '.$channel['paid'], $money($sum($channel['money']))]);
            }
            foreach ($built['campaigns'] as $campaign) {
                $row(['   campaign: '.mb_substr((string) $campaign['label'], 0, 60).' ['.$campaign['channel'].']', $campaign['members'], 'paid '.$campaign['paid'], $money($sum($campaign['money']))]);
            }
            $weekStart = $weekEnd;
        }
        $whole = $report->build(Carbon::parse($utc($w30full[0]), 'UTC'), Carbon::parse($utc($w30full[1]), 'UTC'));
        $p('-- '.$l30full.' as one block:');
        foreach ($whole['channels'] as $channel) {
            $row(['   source: '.$channel['label'], $channel['members'], 'paid '.$channel['paid'], $money($sum($channel['money']))]);
            foreach (array_slice($channel['details'] ?? [], 0, 6) as $detail) {
                $row(['        '.mb_substr((string) $detail['label'], 0, 60), $detail['members'], 'paid '.$detail['paid']]);
            }
        }
        foreach ($whole['landings'] as $landing) {
            $row(['   landing page: '.mb_substr((string) $landing['label'], 0, 60), $landing['members'], 'paid '.$landing['paid']]);
        }

        // ── 5. Value ──────────────────────────────────────────────────────────────────────────
        $p();
        $p('== 5. What a paying member is worth, by the month of their first payment ==');
        $p('Money is everything the member has paid to date. A yearly payer is not due again inside this window, so "paid again" is low for yearly plans by nature.');
        $cohorts = [];
        foreach ($firstAt as $uid => $at) {
            $month = substr((string) $dayOf($at), 0, 7);
            if (! in_array($month, $months, true)) {
                continue;
            }
            $total = 0.0;
            $again = 0;
            $planAgain = 0;
            foreach ($perUser[$uid] as $i => $index) {
                $total += $payments[$index]['usd'];
                if ($i > 0) {
                    $again++;
                    $planAgain += $payments[$index]['kind'] === 'extra credits' ? 0 : 1;
                }
            }
            $country = $payments[$perUser[$uid][0]]['country'];
            foreach (['all' => 'ALL', 'plan' => $planOf($uid), 'group' => $group($country)] as $type => $label) {
                $c = &$cohorts[$month][$type][$label];
                $c['n'] = ($c['n'] ?? 0) + 1;
                $c['usd'] = ($c['usd'] ?? 0) + $total;
                $c['first'] = ($c['first'] ?? 0) + $payments[$perUser[$uid][0]]['usd'];
                $c['again'] = ($c['again'] ?? 0) + ($again > 0 ? 1 : 0);
                $c['plan_again'] = ($c['plan_again'] ?? 0) + ($planAgain > 0 ? 1 : 0);
                unset($c);
            }
        }
        foreach ($months as $month) {
            $p('-- first payment in '.$month);
            $row(['split', 'paying members', 'first payment, average', 'paid to date per member', 'paid a second time (anything)', 'paid a second time (a plan, not extra credits)']);
            foreach (['all', 'group', 'plan'] as $type) {
                $set = $cohorts[$month][$type] ?? [];
                uasort($set, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
                foreach ($set as $label => $c) {
                    $row([($type === 'all' ? '' : $type.': ').$label, $c['n'], $money($c['first'] / $c['n']), $money($c['usd'] / $c['n']), $pct($c['again'], $c['n']), $pct($c['plan_again'], $c['n'])]);
                }
            }
        }

        // ── 6. Use and cost ───────────────────────────────────────────────────────────────────
        $p();
        $p('== 6. How much voice members use, and what it costs ==');
        $perMinute = PlanCostEstimate::costPerMinute();
        $perMinute2027 = PlanCostEstimate::costPerMinute(Carbon::create(2027, 1, 2));
        $p('The site\'s own cost figure for a minute of voice (the provider\'s list price, high estimate): $'.number_format($perMinute, 4).' now, $'.number_format($perMinute2027, 4).' from 1 Jan 2027. A minute is 900 credits.');
        $window = [$utc($w30full[0]), $utc($w30full[1])];
        $measure = static function (string $table, ?string $status) use ($window): object {
            return DB::table($table)->where('created_at', '>=', $window[0])->where('created_at', '<', $window[1])
                ->when($status !== null, static fn ($q) => $q->where('status', $status))
                ->selectRaw('count(*) as n, coalesce(sum(duration_seconds), 0) as s, coalesce(sum(tts_cost_estimate_usd), 0) as c')->first();
        };
        $studio = $measure('audio_generations', 'done');
        $p('Measured '.$l30full.', studio: '.number_format((int) $studio->n).' voices, '.number_format($studio->s / 60).' minutes, estimated provider cost '.$money((float) $studio->c)
            .($studio->s > 0 ? ' = $'.number_format($studio->c / ($studio->s / 60), 4).' a minute' : '').'.');
        if ($has('demo_voice_generations')) {
            $demo = $measure('demo_voice_generations', null);
            $p('Measured '.$l30full.', free demo: '.number_format((int) $demo->n).' voices, '.number_format($demo->s / 60).' minutes, estimated provider cost '.$money((float) $demo->c)
                .($demo->s > 0 ? ' = $'.number_format($demo->c / ($demo->s / 60), 4).' a minute' : '').'.');
        }
        if ($has('provider_spend')) {
            $spend = DB::table('provider_spend')->where('hour', '>=', $window[0])->where('hour', '<', $window[1])
                ->groupBy('provider', 'source')->selectRaw('provider, source, sum(cost_usd) as c, sum(calls) as n')->orderByDesc('c')->limit(14)->get();
            $p('Provider spend the site recorded '.$l30full.', by what it was for:');
            foreach ($spend as $s) {
                $row(['   '.$s->provider.' / '.mb_substr((string) $s->source, 0, 50), number_format((int) $s->n).' calls', '$'.number_format((float) $s->c, 2)]);
            }
        }
        $free = ['n' => 0, 'used' => 0, 's' => 0.0, 'c' => 0.0, 'voices' => 0];
        foreach ($users as $id => $u) {
            if (! $inDays($u['day'], $w90) || isset($firstAt[$id])) {
                continue;
            }
            $free['n']++;
            if (isset($made[$id])) {
                $free['used']++;
                $free['s'] += $made[$id]['s'];
                $free['c'] += $made[$id]['c'];
                $free['voices'] += $made[$id]['n'];
            }
        }
        $p('Never-paid accounts made '.$l90.': '.number_format($free['n']).'; '.number_format($free['used']).' of them made a voice ('.$pct($free['used'], $free['n']).'). Together '
            .number_format($free['voices']).' voices, '.number_format($free['s'] / 60).' minutes.');
        if ($free['n'] > 0) {
            $p('Per never-paid account: '.number_format($free['s'] / 60 / $free['n'], 2).' minutes ('.number_format($free['s'] * 15 / $free['n']).' credits), estimated provider cost $'.number_format($free['c'] / $free['n'], 4)
                .'. Per one that made a voice: '.($free['used'] > 0 ? number_format($free['s'] / 60 / $free['used'], 2).' minutes, $'.number_format($free['c'] / $free['used'], 4) : '-').'.');
        }
        $p('Members on a paid plan now, and their studio use '.$l30full.' (30 days):');
        $use30 = [];
        foreach (DB::table('audio_generations')->where('created_at', '>=', $window[0])->where('created_at', '<', $window[1])->where('status', 'done')->whereNotNull('user_id')
            ->groupBy('user_id')->selectRaw($sums)->get() as $g) {
            $use30[(int) $g->user_id] = ['s' => (float) $g->s, 'c' => (float) $g->c];
        }
        $byPlan = [];
        foreach ($activePlan as $uid => $slug) {
            if ($slug === 'free' || in_array($uid, $skip, true)) {
                continue;
            }
            $b = &$byPlan[$slug];
            $b['n'] = ($b['n'] ?? 0) + 1;
            $b['active'] = ($b['active'] ?? 0) + (isset($use30[$uid]) ? 1 : 0);
            $b['s'] = ($b['s'] ?? 0) + ($use30[$uid]['s'] ?? 0);
            $b['c'] = ($b['c'] ?? 0) + ($use30[$uid]['c'] ?? 0);
            $b['minutes'][] = ($use30[$uid]['s'] ?? 0) / 60;
            unset($b);
        }
        uasort($byPlan, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        $row(['plan', 'members', 'made a voice in the 30 days', 'minutes per member, average', 'median', 'credits per member, average', 'plan\'s credits a month', 'share of the plan used', 'estimated provider cost per member', 'at the list cost a minute', 'plan price a month (list, USD)']);
        foreach ($byPlan as $slug => $b) {
            $plan = $planRow[$slug] ?? null;
            $credits = (int) ($plan->monthly_chars ?? 0);
            $avgMinutes = $b['s'] / 60 / $b['n'];
            $row([$slug, $b['n'], $b['active'], number_format($avgMinutes, 1), number_format((float) $median($b['minutes']), 1), number_format($b['s'] * 15 / $b['n']), number_format($credits),
                $credits > 0 ? $pct($b['s'] * 15 / $b['n'], $credits) : '-', '$'.number_format($b['c'] / $b['n'], 2), '$'.number_format($avgMinutes * $perMinute, 2), '$'.number_format(((int) ($plan->price_cents ?? 0)) / 100, 2)]);
        }

        // ── 7. Daily table ────────────────────────────────────────────────────────────────────
        $p();
        $p('== 7. Day by day, '.$lDec.': Gulf six against every other country ==');
        $p('"From an ad" means the member came from Google Ads (see the note at the top). First payments and money are counted on the day paid, for the member\'s sign-up country.');
        $daily = [];
        foreach ($users as $u) {
            if ($inDays($u['day'], $dec)) {
                $side = $gulfOrNot($u['country']);
                $daily[$u['day']][$side]['reg'] = ($daily[$u['day']][$side]['reg'] ?? 0) + 1;
                $daily[$u['day']][$side]['reg_ad'] = ($daily[$u['day']][$side]['reg_ad'] ?? 0) + ($u['ad'] ? 1 : 0);
            }
        }
        foreach ($payments as $pm) {
            if ($inDays($pm['day'], $dec)) {
                $side = $gulfOrNot($pm['country']);
                $d = &$daily[$pm['day']][$side];
                $d['usd'] = ($d['usd'] ?? 0) + $pm['usd'];
                if ($pm['first']) {
                    $d['first'] = ($d['first'] ?? 0) + 1;
                    $d['first_usd'] = ($d['first_usd'] ?? 0) + $pm['usd'];
                    $d['first_ad'] = ($d['first_ad'] ?? 0) + ($pm['ad'] ? 1 : 0);
                }
                unset($d);
            }
        }
        ksort($daily);
        $cells = static fn (array $d): array => [$d['reg'] ?? 0, $d['reg_ad'] ?? 0, $d['first'] ?? 0, $d['first_ad'] ?? 0, '$'.number_format($d['first_usd'] ?? 0), '$'.number_format($d['usd'] ?? 0)];
        $row(['day', 'GULF accounts', 'from an ad', 'first payments', 'from an ad', 'first-payment money', 'all money', 'OTHER accounts', 'from an ad', 'first payments', 'from an ad', 'first-payment money', 'all money']);
        foreach ($daily as $day => $d) {
            $row(array_merge([$day], $cells($d['gulf'] ?? []), $cells($d['other'] ?? [])));
        }
        // ── Checks against the ads review's own figures ───────────────────────────────────────
        $p();
        $p('== Checks ==');
        $firsts = ['all' => 0, 'card' => 0, 'hand' => 0];
        foreach ($payments as $pm) {
            if ($pm['first'] && $inDays($pm['day'], $w90)) {
                $firsts['all']++;
                $firsts[$byHand($pm['method']) ? 'hand' : 'card']++;
            }
        }
        arsort($cardCountries);
        arsort($startsByCard);
        $p('First payments ever, '.$l90.': '.$firsts['all'].' ('.$firsts['card'].' by card or wallet, '.$firsts['hand'].' by hand).');
        $p('Those card first payments by the CARD\'s country: '.$listing(array_slice($cardCountries, 0, 14, true)).'.');
        $p('Card charges labelled as the start of a subscription, same window: '.array_sum($startsByCard).'; by card country: '.$listing(array_slice($startsByCard, 0, 10, true)).'.');
        $october = ['n' => 0, 'again' => 0, 'card' => 0, 'card_again' => 0];
        foreach ($firstAt as $uid => $at) {
            if (substr((string) $dayOf($at), 0, 7) !== $checkMonth) {
                continue;
            }
            $again = 0;
            foreach ($perUser[$uid] as $i => $index) {
                $again += $i > 0 && $payments[$index]['kind'] !== 'extra credits' ? 1 : 0;
            }
            $card = ! $byHand($payments[$perUser[$uid][0]]['method']);
            $october['n']++;
            $october['again'] += $again > 0 ? 1 : 0;
            $october['card'] += $card ? 1 : 0;
            $october['card_again'] += $card && $again > 0 ? 1 : 0;
        }
        $p('First payers of '.$checkMonth.': '.$october['n'].', of whom '.$october['again'].' paid for a plan again; card payers only: '.$october['card'].', '.$october['card_again'].' again.');
        ksort($rateUsed);
        $p('Dollar rates used (units for one dollar): '.($rateUsed === [] ? 'none needed' : implode(', ', array_map(static fn ($c, $r): string => $c.' '.$r[0].' ('.$r[1].')', array_keys($rateUsed), $rateUsed))).'; the dollar itself is 1.');
        $p($unconverted === [] ? 'Every payment\'s currency had a rate.' : 'NOT CONVERTED, and so missing from the money above: '.$listing($unconverted).' payments.');

        return $out;
    }
}
