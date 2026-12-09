<?php

namespace App\Support\Billing;

use App\Models\Expense;
use App\Services\Analytics\ApiUsageStats;
use App\Services\Analytics\ProviderCosts;
use App\Services\LocalizedPricingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money in and money out, month by month, and what is left (Billing → Profit, the
 * dashboard, the business report).
 *
 * In: what members paid after refunds (App\Support\Billing\MonthlyIncome).
 * Out: Stripe's fees (the same sheet); the AI providers; and what is kept in
 * Billing → Spending (App\Models\Expense): advertising, subscriptions and tools,
 * store accounts, servers, other.
 *
 * The AI providers' cost of a month is the provider's own bill when one is kept
 * for that month (Spending, "AI provider's own bill"), which is the only full
 * figure; otherwise the site's own count (App\Services\Analytics\ProviderCosts).
 * Both are always shown, with which one was used.
 *
 * Everything is in US cents. Each figure is rounded to the cent once, for its
 * month, and every total is the sum of those cents, so a column always adds up
 * to its total exactly. Other currencies are converted at the rate the site uses
 * for its prices today, as the income is. Months are UTC.
 */
final class MonthlyProfit
{
    /** Spending kept by hand or sent in, in the order shown (the provider's bill is its own column). */
    public const SPENDING = [Expense::ADS, Expense::SOFTWARE, Expense::STORES, Expense::HOSTING, Expense::OTHER];

    /**
     * @return array{
     *     months: list<array<string, mixed>>,
     *     totals: array<string, mixed>,
     *     rates: array<string, float>,
     *     unconverted: list<string>,
     *     fees_known: bool,
     *     ledger_from: ?string
     * }
     */
    public static function sheet(?Carbon $now = null, ?array $providerCosts = null): array
    {
        $now ??= now();
        $income = MonthlyIncome::sheet($now);
        $providerCosts ??= (new ProviderCosts(new ApiUsageStats(DB::connection()->getDriverName(), $now->copy(), $now->copy()->startOfMonth()), $now->copy()))->build();

        $unconverted = array_fill_keys($income['unconverted'], true);
        $rates = $income['rates'];
        $pricing = app(LocalizedPricingService::class);
        $toUsd = function (array $amounts) use (&$rates, &$unconverted, $pricing): int {
            $usd = 0.0;
            foreach ($amounts as $currency => $minor) {
                $currency = strtoupper((string) $currency);
                if ($currency === 'USD') {
                    $usd += $minor;

                    continue;
                }
                $rates[$currency] ??= (float) rescue(fn () => $pricing->unitsPerUsd($currency), 0.0, false);
                if ($rates[$currency] <= 0) {
                    $unconverted[$currency] = true;

                    continue;
                }
                $usd += $minor / $rates[$currency];
            }

            return (int) round($usd);
        };

        $incomeByMonth = collect($income['months'])->keyBy('month');
        $counted = collect($providerCosts['monthly'] ?? [])->keyBy('month');
        $spent = self::expensesByMonth($now);

        // Every month from the first with anything in it to this one.
        $first = collect([$incomeByMonth->keys()->min(), $counted->keys()->min(), $spent === [] ? null : min(array_keys($spent))])->filter()->min();
        $months = [];
        if ($first !== null) {
            $cursor = Carbon::createFromFormat('Y-m-d', $first.'-01', 'UTC')->startOfMonth();
            $last = $now->copy()->setTimezone('UTC')->startOfMonth();
            while ($cursor->lessThanOrEqualTo($last)) {
                $months[] = $cursor->format('Y-m');
                $cursor->addMonthNoOverflow();
            }
        }

        $rows = [];
        foreach ($months as $month) {
            $in = $incomeByMonth->get($month);
            $its = $spent[$month] ?? [];
            $countedMinor = (int) round(((float) ($counted->get($month)['total'] ?? 0)) * 100);
            $billed = isset($its[Expense::AI_PROVIDER]) ? $toUsd($its[Expense::AI_PROVIDER]) : null;
            // A bill is a cost: rows that come to nothing or less are not one, and the site's count stays.
            if ($billed !== null && $billed <= 0) {
                $billed = null;
            }

            $row = [
                'month' => $month,
                'current' => $month === $now->copy()->setTimezone('UTC')->format('Y-m'),
                'income_usd_minor' => (int) ($in['total_usd_minor'] ?? 0),
                'payments' => (int) ($in['payments'] ?? 0),
                'fees_usd_minor' => (int) ($in['fees_usd_minor'] ?? 0),
                // Known when Stripe's figures for the month were read in full, or nothing was paid by card.
                'fees_known' => (bool) ($in['fees_known'] ?? true),
                'providers_usd_minor' => $billed ?? $countedMinor,
                'providers_basis' => $billed !== null ? 'bill' : 'count',
                'providers_counted_usd_minor' => $countedMinor,
                'providers_billed_usd_minor' => $billed,
                'providers_count_basis' => (string) ($counted->get($month)['basis'] ?? ''),
                'spending' => [],
            ];
            foreach (self::SPENDING as $category) {
                $row['spending'][$category] = isset($its[$category]) ? $toUsd($its[$category]) : 0;
            }
            // Advertising as it was paid, by currency: exact, whatever the exchange rate does.
            $row['ads_paid'] = $its[Expense::ADS] ?? [];
            ksort($row['ads_paid']);
            $row['spending_usd_minor'] = $row['fees_usd_minor'] + $row['providers_usd_minor'] + array_sum($row['spending']);
            $row['profit_usd_minor'] = $row['income_usd_minor'] - $row['spending_usd_minor'];
            $rows[] = $row;
        }

        return [
            'months' => array_reverse($rows),
            'totals' => self::totals($rows),
            'rates' => array_filter($rates, fn (float $rate, string $currency): bool => $currency !== 'USD' && $rate > 0, ARRAY_FILTER_USE_BOTH),
            'unconverted' => array_keys($unconverted),
            'fees_known' => collect($rows)->every(fn (array $row): bool => $row['fees_known']),
            'ledger_from' => $providerCosts['ledger_from'] ?? null,
        ];
    }

    /**
     * The months from $since (Y-m) on, newest first, with their own totals.
     *
     * @return array{months: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public static function since(array $sheet, string $since): array
    {
        $months = array_values(array_filter($sheet['months'], fn (array $row): bool => $row['month'] >= $since));

        return ['months' => $months, 'totals' => self::totals($months)];
    }

    /**
     * The sum of the months' cents, figure by figure.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function totals(array $rows): array
    {
        $totals = [
            'income_usd_minor' => 0, 'payments' => 0, 'fees_usd_minor' => 0, 'providers_usd_minor' => 0,
            'providers_counted_usd_minor' => 0, 'providers_billed_usd_minor' => 0, 'months_with_a_bill' => 0,
            'spending' => array_fill_keys(self::SPENDING, 0), 'spending_usd_minor' => 0, 'profit_usd_minor' => 0,
            'ads_paid' => [], 'months' => count($rows),
            // False when a month's fees could not be read: the fees total is then only what was read.
            'fees_known' => true,
        ];
        foreach ($rows as $row) {
            foreach (['income_usd_minor', 'payments', 'fees_usd_minor', 'providers_usd_minor', 'providers_counted_usd_minor', 'spending_usd_minor', 'profit_usd_minor'] as $field) {
                $totals[$field] += $row[$field];
            }
            $totals['fees_known'] = $totals['fees_known'] && ($row['fees_known'] ?? true);
            if ($row['providers_billed_usd_minor'] !== null) {
                $totals['providers_billed_usd_minor'] += $row['providers_billed_usd_minor'];
                $totals['months_with_a_bill']++;
            }
            foreach (self::SPENDING as $category) {
                $totals['spending'][$category] += $row['spending'][$category] ?? 0;
            }
            foreach ($row['ads_paid'] ?? [] as $currency => $minor) {
                $totals['ads_paid'][$currency] = ($totals['ads_paid'][$currency] ?? 0) + $minor;
            }
        }
        ksort($totals['ads_paid']);

        return $totals;
    }

    /**
     * What Billing → Spending holds, by the month it was paid, its category and its
     * currency (smallest unit). One that repeats counts on each of its days.
     *
     * @return array<string, array<string, array<string, int>>>
     */
    public static function expensesByMonth(?Carbon $now = null): array
    {
        if (! rescue(fn (): bool => Schema::hasTable('expenses'), false, false)) {
            return [];
        }
        $now ??= now();
        $months = [];

        // One-off spending (a day's advertising among it) is added up by the database.
        $sums = Expense::query()
            ->where('repeats_monthly', false)
            ->where('spent_on', '<=', $now->copy()->endOfDay())
            ->selectRaw('substr(spent_on, 1, 7) as ym, category, upper(currency) as currency, sum(amount_minor) as minor')
            ->groupByRaw('substr(spent_on, 1, 7), category, upper(currency)')
            ->toBase()
            ->get();
        foreach ($sums as $sum) {
            $months[(string) $sum->ym][(string) $sum->category][(string) $sum->currency] = (int) $sum->minor
                + ($months[(string) $sum->ym][(string) $sum->category][(string) $sum->currency] ?? 0);
        }

        foreach (Expense::query()->where('repeats_monthly', true)->get() as $expense) {
            foreach ($expense->paidOn($now) as $day) {
                $month = substr($day, 0, 7);
                $currency = strtoupper((string) $expense->currency);
                $months[$month][$expense->category][$currency] = ($months[$month][$expense->category][$currency] ?? 0) + (int) $expense->amount_minor;
            }
        }
        ksort($months);

        return $months;
    }

    /**
     * Every month, oldest first, then the totals, as a CSV file for Excel or Google
     * Sheets. Dollars with two decimals; spending as positive amounts.
     */
    public static function csv(?array $sheet = null): string
    {
        $sheet ??= self::sheet();
        $amount = fn (?int $minor): string => $minor === null ? '' : number_format($minor / 100, 2, '.', '');
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_merge(
            ['Month', 'Paid by members (after refunds)', 'Payments', 'Stripe fees', 'AI providers', 'AI providers figure used',
                'AI providers: counted by the site', 'AI providers: the provider\'s bill'],
            array_map(fn (string $category): string => Expense::categoryLabel($category), self::SPENDING),
            ['All spending', 'Profit']
        ));
        $line = function (string $label, array $row, string $basis) use ($out, $amount): void {
            fputcsv($out, array_merge(
                [$label, $amount($row['income_usd_minor']), $row['payments'], self::feesRead($row) ? $amount($row['fees_usd_minor']) : 'not read', $amount($row['providers_usd_minor']), $basis,
                    $amount($row['providers_counted_usd_minor']), $amount($row['providers_billed_usd_minor'])],
                array_map(fn (string $category): string => $amount($row['spending'][$category] ?? 0), self::SPENDING),
                [$amount($row['spending_usd_minor']), $amount($row['profit_usd_minor'])]
            ));
        };
        foreach (array_reverse($sheet['months']) as $row) {
            $line($row['month'].($row['current'] ? ' (so far)' : ''), $row, $row['providers_basis'] === 'bill' ? 'the provider\'s bill' : 'the site\'s count');
        }
        $totals = $sheet['totals'];
        $line('Total', $totals + ['providers_billed_usd_minor' => $totals['months_with_a_bill'] > 0 ? $totals['providers_billed_usd_minor'] : null], '');
        if (! $sheet['fees_known']) {
            fputcsv($out, ['Stripe fees marked "not read" could not be read in full: that month\'s profit, and the totals, are before them.']);
        }
        foreach ($sheet['rates'] as $currency => $rate) {
            fputcsv($out, ["{$currency} counted at {$rate} per US dollar (the rate the site uses for its prices on ".now()->toDateString().')']);
        }
        rewind($out);

        return "\u{FEFF}".stream_get_contents($out);
    }

    /**
     * Shares of a total in whole cents that add up to it exactly: each part is
     * rounded down, and the cents left over go to the parts that lost the most.
     * (Rounding each part on its own can leave the parts a cent off their total.)
     *
     * @param  array<string, float>  $parts  in dollars
     * @return array<string, int> in cents, summing to $totalMinor
     */
    public static function split(array $parts, int $totalMinor): array
    {
        $sum = array_sum($parts);
        if ($parts === [] || $sum <= 0 || $totalMinor <= 0) {
            return array_map(fn (): int => 0, $parts);
        }
        $exact = array_map(fn (float $part): float => max(0.0, $part) / $sum * $totalMinor, $parts);
        $cents = array_map(fn (float $share): int => (int) floor($share + 1e-9), $exact);
        $left = $totalMinor - array_sum($cents);
        $lost = [];
        foreach ($exact as $key => $share) {
            $lost[$key] = $share - $cents[$key];
        }
        arsort($lost);
        foreach (array_keys($lost) as $key) {
            if ($left <= 0) {
                break;
            }
            $cents[$key]++;
            $left--;
        }

        return $cents;
    }

    /**
     * Amounts by currency as they were paid: "EGP 7,500.50 · USD 50.00".
     *
     * @param  array<string, int>  $amounts  smallest unit, by currency
     */
    public static function paid(array $amounts): string
    {
        return implode(' · ', array_map(
            fn (string $currency, int $minor): string => strtoupper($currency).' '.($minor < 0 ? '−' : '').number_format(abs($minor) / 100, 2),
            array_keys($amounts), $amounts
        ));
    }

    /**
     * Whether a fees figure is a number to print: read in full, or (a total) read for
     * some of its months. False when none of it could be read: that is never shown as 0.
     *
     * @param  array<string, mixed>  $row
     */
    public static function feesRead(array $row): bool
    {
        return ($row['fees_known'] ?? true) || (int) ($row['fees_usd_minor'] ?? 0) !== 0;
    }

    /** Stripe's fees for a card: the amount, marked when months are missing, or "not read". */
    public static function feesLabel(array $row): string
    {
        if (! self::feesRead($row)) {
            return 'not read';
        }

        return self::usd((int) ($row['fees_usd_minor'] ?? 0)).(($row['fees_known'] ?? true) ? '' : ' (some months missing)');
    }

    public static function usd(int $minor): string
    {
        return ($minor < 0 ? '−' : '').'$'.number_format(abs($minor) / 100, 2);
    }
}
