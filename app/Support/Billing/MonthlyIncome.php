<?php

namespace App\Support\Billing;

use App\Models\Payment;
use App\Services\LocalizedPricingService;
use Illuminate\Support\Carbon;

/**
 * Money members paid, month by month (Billing → Payments → "Money by month"), from the payment
 * ledger (App\Services\Billing\PaymentLedger): card, Apple Pay, Google Pay and Link in one group,
 * InstaPay and Vodafone Cash in another, each after refunds and in its own currency. Stripe's fees
 * come from Stripe (App\Support\Billing\StripeFeesByMonth): the fee on each of our card payments,
 * and Stripe's own fees for the account. The month's net is what members paid after refunds less
 * those fees, in US dollars, other currencies converted at the rate the site uses for its prices
 * today (so a past month's pounds are counted at today's rate); InstaPay and Vodafone Cash carry no
 * Stripe fee. Admins' own payments are left out.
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
        $payments = Payment::query()
            ->whereNotNull('paid_at')
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereDoesntHave('user', fn ($u) => $u->where('is_admin', true)))
            ->orderBy('paid_at')
            ->get(['method', 'amount_minor', 'refunded_minor', 'currency', 'paid_at']);

        $empty = fn (string $month): array => [
            'month' => $month, 'current' => $month === $now->format('Y-m'),
            'payments' => 0, 'card_count' => 0, 'by_hand_count' => 0,
            'card' => [], 'by_hand' => [], 'refunded' => [], 'card_fees' => [], 'stripe_fees' => [],
            'total_usd_minor' => 0, 'fees_usd_minor' => 0, 'net_usd_minor' => 0, 'change' => null,
        ];
        $fees = StripeFeesByMonth::get();
        $months = [];
        if ($payments->isNotEmpty()) {
            $cursor = $payments->first()->paid_at->copy()->startOfMonth();
            $last = $now->copy()->startOfMonth();
            while ($cursor->lessThanOrEqualTo($last)) {
                $months[$cursor->format('Y-m')] = $empty($cursor->format('Y-m'));
                $cursor->addMonthNoOverflow();
            }
        }

        foreach ($payments as $payment) {
            $month = $payment->paid_at->format('Y-m');
            $months[$month] ??= $empty($month);
            $currency = strtoupper((string) $payment->currency) ?: 'USD';
            $net = max(0, (int) $payment->amount_minor - (int) $payment->refunded_minor);
            $group = in_array($payment->method, self::BY_HAND, true) ? 'by_hand' : 'card';
            $months[$month]['payments']++;
            $months[$month][$group.'_count']++;
            $months[$month][$group][$currency] = ($months[$month][$group][$currency] ?? 0) + $net;
            if ((int) $payment->refunded_minor > 0) {
                $months[$month]['refunded'][$currency] = ($months[$month]['refunded'][$currency] ?? 0) + (int) $payment->refunded_minor;
            }
        }

        foreach ($months as $month => $row) {
            $months[$month]['card_fees'] = $fees['months'][$month]['card'] ?? [];
            $months[$month]['stripe_fees'] = $fees['months'][$month]['stripe'] ?? [];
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
        foreach ($months as $month => $row) {
            $row['total_usd_minor'] = $toUsd($row['card']) + $toUsd($row['by_hand']);
            $row['fees_usd_minor'] = $toUsd($row['card_fees']) + $toUsd($row['stripe_fees']);
            $row['net_usd_minor'] = $row['total_usd_minor'] - $row['fees_usd_minor'];
            // Net month on month; this month is not over, so it is not compared with a whole month.
            $row['change'] = ! $row['current'] && $previous !== null && $previous > 0 ? (float) $row['net_usd_minor'] / $previous - 1 : null;
            $previous = $row['net_usd_minor'];
            $months[$month] = $row;

            foreach (['payments', 'card_count', 'by_hand_count', 'total_usd_minor', 'fees_usd_minor', 'net_usd_minor'] as $key) {
                $totals[$key] += $row[$key];
            }
            foreach (['card', 'by_hand', 'refunded', 'card_fees', 'stripe_fees'] as $key) {
                foreach ($row[$key] as $currency => $minor) {
                    $totals[$key][$currency] = ($totals[$key][$currency] ?? 0) + $minor;
                }
            }
        }

        return [
            'months' => array_values(array_reverse($months)),
            'totals' => $totals,
            'rates' => array_filter($rates, fn (float $rate, string $currency): bool => $currency !== 'USD' && $rate > 0, ARRAY_FILTER_USE_BOTH),
            'unconverted' => array_values($unconverted),
            'fees_known' => $fees !== null,
            'fees_read_at' => $fees['read_at'] ?? null,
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
    public static function csv(?Carbon $now = null): string
    {
        $sheet = self::sheet($now);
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
        $line('Total', $sheet['totals'], null);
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
