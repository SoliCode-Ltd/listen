<?php

/*
 * One-off, read-only, after "Money by month" went live: what the sheet shows per month (paid,
 * Stripe card fees, Stripe's own fees, net), to compare with Stripe's own balance figures. Totals
 * only: no member data. Writes nothing (Stripe is only read; the fee cache is the app's own).
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Billing\MonthlyIncome;
use Illuminate\Support\Facades\DB;

echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$t = microtime(true);
$sheet = MonthlyIncome::sheet();
echo 'read in ', round(microtime(true) - $t, 2), " s; fees known: ", $sheet['fees_known'] ? 'yes' : 'NO', '; rates: ', json_encode($sheet['rates']), "\n";
foreach ($sheet['months'] as $r) {
    echo '  ', $r['month'], ($r['current'] ? ' (so far)' : ''), ': ', $r['payments'], ' payments | card ', MonthlyIncome::money($r['card']),
        ' | by hand ', MonthlyIncome::money($r['by_hand']), ' | refunded ', MonthlyIncome::money($r['refunded']),
        ' | card fees ', MonthlyIncome::money($r['card_fees']), ' | Stripe own ', MonthlyIncome::money($r['stripe_fees']),
        ' | paid $', number_format($r['total_usd_minor'] / 100, 2), ' | net $', number_format($r['net_usd_minor'] / 100, 2),
        ' | change ', $r['change'] === null ? '-' : round($r['change'] * 100).'%', "\n";
}
echo '  TOTAL: paid $', number_format($sheet['totals']['total_usd_minor'] / 100, 2), ' | fees $', number_format($sheet['totals']['fees_usd_minor'] / 100, 2), ' | net $', number_format($sheet['totals']['net_usd_minor'] / 100, 2), "\n";
