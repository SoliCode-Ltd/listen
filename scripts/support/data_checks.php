<?php

/*
 * One-off, after Billing → Income went live: fills its kept Stripe fees once (what the first page
 * open, or the ten-minute background job, does: Stripe is only read), then times the page's
 * figures twice and prints them per month, to compare with Stripe. Totals only: no member data.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Billing\MonthlyIncome;
use App\Support\Billing\StripeFeesByMonth;

echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$t = microtime(true);
$fees = StripeFeesByMonth::refresh();
echo 'first read of Stripe fees: ', round(microtime(true) - $t, 2), ' s; months kept for good: ', implode(',', array_keys(array_filter($fees['settled'] ?? []))), '; error: ', $fees['error'] ?? 'none', "\n";
foreach ([1, 2] as $run) {
    $t = microtime(true);
    $sheet = MonthlyIncome::sheet();
    echo "page figures, run {$run}: ", round((microtime(true) - $t) * 1000), " ms\n";
}
$t = microtime(true);
StripeFeesByMonth::refresh();
echo 'background refresh (running month only): ', round(microtime(true) - $t, 2), " s\n";
$year = MonthlyIncome::year($sheet, 2026);
foreach ($year['months'] as $r) {
    echo '  ', $r['month'], ': card ', MonthlyIncome::money($r['card']), ' | by hand ', MonthlyIncome::money($r['by_hand']),
        ' | card fees ', MonthlyIncome::money($r['card_fees']), ' | own ', MonthlyIncome::money($r['stripe_fees']),
        ' | net $', number_format($r['net_usd_minor'] / 100, 2), ($r['fees_known'] ? '' : ' (fees unknown)'), "\n";
}
echo '  2026: paid $', number_format($year['totals']['total_usd_minor'] / 100, 2), ' | fees $', number_format($year['totals']['fees_usd_minor'] / 100, 2), ' | net $', number_format($year['totals']['net_usd_minor'] / 100, 2), "\n";
