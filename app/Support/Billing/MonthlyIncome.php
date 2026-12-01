<?php

namespace App\Support\Billing;

use App\Models\Payment;
use App\Services\LocalizedPricingService;
use Illuminate\Support\Carbon;

/**
 * Money members paid, month by month (Billing → Income), from the payment
 * ledger (App\Services\Billing\PaymentLedger): card, Apple Pay, Google Pay and Link in one group,
 * InstaPay and Vodafone Cash in another, each after refunds and in its own currency. Stripe's fees
 * come from Stripe (App\Support\Billing\StripeFeesByMonth): the fee on each of our card payments,
 * and Stripe's own fees for the account. The month's net is what members paid after refunds less
 * those fees, in US dollars, other currencies converted at the rate the site uses for its prices
 * today (so a past month's pounds are counted at today's rate); InstaPay and Vodafone Cash carry no
 * Stripe fee. Admins' own payments are left out.
 * The ledger is added up by the database; Stripe's fees are the ones kept (StripeFeesByMonth), so
 * opening the page does not wait for Stripe.
 * Every month from the first payment to this one is listed, newest first, empty ones included;
 * this month, not over yet, is not compared with the month before.
 */
final class MonthlyIncome
{
    /** Paid by hand, in the member's own currency, approved by the team. */
    public const BY_HAND = [Payment::METHOD_INSTAPAY, Payment::METHOD_VODAFONE_CASH];

    /**
     * @return array{
     *     months: list<array{month: string, current: bool, payments: int, card_count: int, by_hand_count: int,
     *         card: array<string, int>, by_hand: array<string, int>, refunded: array<string, int>,
     *         total_usd_minor: int, change: float|null}>,
     *     totals: array{payments: int, card_count: int, by_hand_count: int, card: array<string, int>,
     *         by_hand: array<string, int>, refunded: array<string, int>, total_usd_minor: int},
     *     rates: array<string, float>,
     *     unconverted: list<string>
     * }
     */
    public static function sheet(?Carbon $now = null): array
    {
        $now ??= now();
        // Added up by the database: one row per month, method and currency, however many payments.
        $month = 'substr(paid_at, 1, 7)';
        $sums = Payment::query()
            ->whereNotNull('paid_at')
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereDoesntHave('user', fn ($u) => $u->where('is_admin', true)))
            ->selectRaw("{$month} as ym, method, upper(currency) as currency, count(*) as n,"
                .' sum(case when amount_minor > refunded_minor then amount_minor - refunded_minor else 0 end) as net_minor,'
                .' sum(case when refunded_minor > 0 then refunded_minor else 0 end) as refunded_minor')
            ->groupByRaw("{$month}, method, upper(currency)")
            ->orderBy('ym')
            ->get();

        $empty = fn (string $month): array => [
            'month' => $month, 'current' => $month === $now->format('Y-m'),
            'payments' => 0, 'card_count' => 0, 'by_hand_count' => 0,
            'card' => [], 'by_hand' => [], 'refunded' => [], 'card_fees' => [], 'stripe_fees' => [], 'fees_known' => false,
            'total_usd_minor' => 0, 'fees_usd_minor' => 0, 'net_usd_minor' => 0, 'change' => null,
        ];
        $fees = StripeFeesByMonth::get();
        $months = [];
        if ($sums->isNotEmpty()) {
            $cursor = Carbon::createFromFormat('Y-m-d', $sums->first()->ym.'-01')->startOfMonth();
            $last = $now->copy()->startOfMonth();
            while ($cursor->lessThanOrEqualTo($last)) {
                $months[$cursor->format('Y-m')] = $empty($cursor->format('Y-m'));
                $cursor->addMonthNoOverflow();
            }
        }

        foreach ($sums as $sum) {
            $key = (string) $sum->ym;
            $months[$key] ??= $empty($key);
            $currency = (string) $sum->currency ?: 'USD';
            $group = in_array($sum->method, self::BY_HAND, true) ? 'by_hand' : 'card';
            $months[$key]['payments'] += (int) $sum->n;
            $months[$key][$group.'_count'] += (int) $sum->n;
            $months[$key][$group][$currency] = ($months[$key][$group][$currency] ?? 0) + (int) $sum->net_minor;
            if ((int) $sum->refunded_minor > 0) {
                $months[$key]['refunded'][$currency] = ($months[$key]['refunded'][$currency] ?? 0) + (int) $sum->refunded_minor;
            }
        }
        ksort($months);

        foreach ($months as $key => $row) {
            $read = $fees['months'][$key] ?? null;
            // Known when Stripe's figures for the month were read in full, or nothing was paid by card.
            $months[$key]['fees_known'] = $fees !== null && (($read['complete'] ?? false) || $row['card'] === []);
            $months[$key]['card_fees'] = $read !== null && $read['complete'] ? $read['card'] : [];
            $months[$key]['stripe_fees'] = $read !== null && $read['complete'] ? $read['stripe'] : [];
        }

        // One rate per currency, read once.
        $rates = [];
        $unconverted = [];
        $pricing = app(LocalizedPricingService::class);
        foreach ($months as $row) {
            foreach (array_keys($row['card'] + $row['by_hand'] + $row['card_fees'] + $row['stripe_fees']) as $currency) {
                if (! isset($rates[$currency])) {
                    $rates[$currency] = $currency === 'USD' ? 1.0 : (float) rescue(fn () => $pricing->unitsPerUsd($currency), 0.0, false);
                }
            }
        }
        $toUsd = function (array $amounts) use ($rates, &$unconverted): int {
            $usd = 0.0;
            foreach ($amounts as $currency => $minor) {
                if (($rates[$currency] ?? 0) <= 0) {
                    $unconverted[$currency] = $currency;

                    continue;
                }
                $usd += $minor / $rates[$currency];
            }

            return (int) round($usd);
        };

        $totals = ['payments' => 0, 'card_count' => 0, 'by_hand_count' => 0, 'card' => [], 'by_hand' => [], 'refunded' => [],
            'card_fees' => [], 'stripe_fees' => [], 'total_usd_minor' => 0, 'fees_usd_minor' => 0, 'net_usd_minor' => 0];
        $previous = null;
        foreach ($months as $key => $row) {
            $row['total_usd_minor'] = $toUsd($row['card']) + $toUsd($row['by_hand']);
            $row['fees_usd_minor'] = $toUsd($row['card_fees']) + $toUsd($row['stripe_fees']);
            $row['net_usd_minor'] = $row['total_usd_minor'] - $row['fees_usd_minor'];
            // Net month on month; this month is not over, so it is not compared with a whole month.
            $row['change'] = ! $row['current'] && $previous !== null && $previous > 0 ? (float) $row['net_usd_minor'] / $previous - 1 : null;
            $previous = $row['net_usd_minor'];
            $months[$key] = $row;

            foreach (['payments', 'card_count', 'by_hand_count', 'total_usd_minor', 'fees_usd_minor', 'net_usd_minor'] as $field) {
                $totals[$field] += $row[$field];
            }
            foreach (['card', 'by_hand', 'refunded', 'card_fees', 'stripe_fees'] as $field) {
                foreach ($row[$field] as $currency => $minor) {
                    $totals[$field][$currency] = ($totals[$field][$currency] ?? 0) + $minor;
                }
            }
        }

        return [
            'months' => array_values(array_reverse($months)),
            'totals' => $totals,
            'rates' => array_filter($rates, fn (float $rate, string $currency): bool => $currency !== 'USD' && $rate > 0, ARRAY_FILTER_USE_BOTH),
            'unconverted' => array_values($unconverted),
            'fees_known' => $fees !== null && collect($months)->every(fn (array $row): bool => $row['fees_known']),
            'fees_read_at' => $fees['read_at'] ?? null,
            'fees_error' => $fees['error'] ?? null,
        ];
    }

    /**
     * The years with payments, newest first (this year always included).
     *
     * @return list<int>
     */
    public static function years(array $sheet, ?Carbon $now = null): array
    {
        $years = [(int) ($now ?? now())->format('Y')];
        foreach ($sheet['months'] as $row) {
            $years[] = (int) substr($row['month'], 0, 4);
        }
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    /**
     * One year of the sheet: its months, January first, and their total.
     *
     * @return array{months: list<array<string, mixed>>, totals: array<string, mixed>, fees_known: bool}
     */
    public static function year(array $sheet, int $year): array
    {
        $months = array_values(array_reverse(array_filter($sheet['months'], fn (array $row): bool => str_starts_with($row['month'], $year.'-'))));
        $totals = ['payments' => 0, 'card_count' => 0, 'by_hand_count' => 0, 'card' => [], 'by_hand' => [], 'refunded' => [],
            'card_fees' => [], 'stripe_fees' => [], 'total_usd_minor' => 0, 'fees_usd_minor' => 0, 'net_usd_minor' => 0];
        foreach ($months as $row) {
            foreach (['payments', 'card_count', 'by_hand_count', 'total_usd_minor', 'fees_usd_minor', 'net_usd_minor'] as $field) {
                $totals[$field] += $row[$field];
            }
            foreach (['card', 'by_hand', 'refunded', 'card_fees', 'stripe_fees'] as $field) {
                foreach ($row[$field] as $currency => $minor) {
                    $totals[$field][$currency] = ($totals[$field][$currency] ?? 0) + $minor;
                }
            }
        }

        return [
            'months' => $months,
            'totals' => $totals,
            'fees_known' => collect($months)->every(fn (array $row): bool => $row['fees_known']),
        ];
    }

    /** "$1,015.60", "EGP 1,767.00", several joined with " + ", or "—" for none. */
    public static function money(array $amounts): string
    {
        $parts = [];
        ksort($amounts);
        foreach ($amounts as $currency => $minor) {
            if ($minor <= 0) {
                continue;
            }
            $value = number_format($minor / 100, 2);
            $parts[] = $currency === 'USD' ? '$'.$value : $currency.' '.$value;
        }

        return $parts === [] ? '—' : implode(' + ', $parts);
    }

    /** The sheet as CSV, one row per month and a total, in the same columns as the page. */
    public static function csv(?int $year = null, ?Carbon $now = null): string
    {
        $sheet = self::sheet($now);
        if ($year !== null) {
            $chosen = self::year($sheet, $year);
            $sheet['months'] = array_values(array_reverse($chosen['months']));
            $sheet['totals'] = $chosen['totals'];
        }
        $currencies = [];
        foreach ($sheet['months'] as $row) {
            $currencies += array_flip(array_keys($row['card'] + $row['by_hand'] + $row['refunded'] + $row['card_fees'] + $row['stripe_fees']));
        }
        $currencies = array_keys($currencies);
        sort($currencies);

        $out = fopen('php://temp', 'r+');
        $head = ['Month', 'Payments', 'Card and wallet payments', 'InstaPay and Vodafone Cash payments'];
        foreach ($currencies as $currency) {
            $head[] = "Card and wallets ({$currency})";
            $head[] = "InstaPay and Vodafone Cash ({$currency})";
            $head[] = "Refunded ({$currency})";
            $head[] = "Stripe card fees ({$currency})";
            $head[] = "Stripe's own fees ({$currency})";
        }
        array_push($head, 'Paid after refunds (USD)', 'Stripe fees (USD)', 'Net (USD)', 'Net change on the month before (%)');
        fputcsv($out, $head);
        $line = function (string $label, array $row, ?float $change) use ($out, $currencies): void {
            $cells = [$label, $row['payments'], $row['card_count'], $row['by_hand_count']];
            foreach ($currencies as $currency) {
                foreach (['card', 'by_hand', 'refunded', 'card_fees', 'stripe_fees'] as $key) {
                    $cells[] = number_format(($row[$key][$currency] ?? 0) / 100, 2, '.', '');
                }
            }
            $cells[] = number_format($row['total_usd_minor'] / 100, 2, '.', '');
            $cells[] = number_format($row['fees_usd_minor'] / 100, 2, '.', '');
            $cells[] = number_format($row['net_usd_minor'] / 100, 2, '.', '');
            $cells[] = $change === null ? '' : number_format($change * 100, 1, '.', '');
            fputcsv($out, $cells);
        };
        foreach ($sheet['months'] as $row) {
            $line(Carbon::createFromFormat('Y-m-d', $row['month'].'-01')->format('F Y').($row['current'] ? ' (so far)' : ''), $row, $row['change']);
        }
        $line($year !== null ? 'Total '.$year : 'Total', $sheet['totals'], null);
        if (! $sheet['fees_known']) {
            fputcsv($out, ['Stripe could not be read, so its fees are not taken off: the net here is before Stripe fees.']);
        }
        foreach ($sheet['rates'] as $currency => $rate) {
            fputcsv($out, ["{$currency} counted at {$rate} per US dollar (the rate the site uses for its prices on ".now()->toDateString().')']);
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
