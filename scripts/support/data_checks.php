<?php

/*
 * One-off, read-only: when in the month do members pay? From the payments table
 * (paid Stripe charges and approved InstaPay / Vodafone Cash), in Cairo time.
 * Fully refunded payments are left out. A member's first payment is a "new purchase";
 * later ones (renewals, packs) are "repeat". Prints counts only: no member, no amount.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$tz = 'Africa/Cairo';
$rows = DB::table('payments')->whereColumn('refunded_minor', '<', 'amount_minor')
    ->orderBy('paid_at')->get(['user_id', 'paid_at', 'method', 'description']);
echo 'payments kept (not fully refunded): ', $rows->count(), "\n";
if ($rows->isEmpty()) {
    exit(0);
}
$first = Carbon::parse($rows->first()->paid_at, 'UTC')->tz($tz);
$last = Carbon::parse($rows->last()->paid_at, 'UTC')->tz($tz);
echo 'from ', $first->toDateString(), ' to ', $last->toDateTimeString(), " (Cairo)\n";
echo 'by method: ', json_encode($rows->countBy('method')->all()), "\n";

$add = function (array &$arr, $key, string $kind): void {
    $arr[$key] ??= ['new' => 0, 'repeat' => 0];
    $arr[$key][$kind]++;
};
$since = Carbon::parse('2026-10-01', $tz);
$seen = [];
$byDom = []; $byDow = []; $byDate = []; $byMonth = [];
foreach ($rows as $r) {
    $t = Carbon::parse($r->paid_at, 'UTC')->tz($tz);
    $kind = ($r->user_id && ! isset($seen[$r->user_id])) ? 'new' : 'repeat';
    if ($r->user_id) {
        $seen[$r->user_id] = true;
    }
    // Earlier payments only decide who is new; the counts start where sales really began.
    if ($t->lt($since)) {
        continue;
    }
    $add($byDom, $t->day, $kind);
    $add($byDow, $t->dayOfWeekIso, $kind);
    $add($byDate, $t->toDateString(), $kind);
    $add($byMonth, $t->format('Y-m'), $kind);
}

$first = $since->copy();
echo 'counted from ', $first->toDateString(), " (before that there were only a few sales a month)\n";
// How many times each day of the month (and weekday) occurred in the range, so a
// day that came up fewer times (the 31st, a part month) is compared fairly.
$occDom = []; $occDow = [];
for ($d = $first->copy()->startOfDay(); $d->lte($last); $d->addDay()) {
    $occDom[$d->day] = ($occDom[$d->day] ?? 0) + 1;
    $occDow[$d->dayOfWeekIso] = ($occDow[$d->dayOfWeekIso] ?? 0) + 1;
}

echo "\n== by month (new / repeat) ==\n";
foreach ($byMonth as $m => $c) {
    echo "  $m: {$c['new']} / {$c['repeat']}\n";
}

$bucket = fn (int $day) => $day <= 10 ? '1-10' : ($day <= 20 ? '11-20' : '21-end');
$b = [];
foreach ($occDom as $day => $n) {
    $k = $bucket($day);
    $b[$k] ??= ['days' => 0, 'new' => 0, 'repeat' => 0];
    $b[$k]['days'] += $n;
    $b[$k]['new'] += $byDom[$day]['new'] ?? 0;
    $b[$k]['repeat'] += $byDom[$day]['repeat'] ?? 0;
}
echo "\n== part of the month: per day on average (new purchases | repeat | all) ==\n";
foreach (['1-10', '11-20', '21-end'] as $k) {
    $x = $b[$k];
    printf("  days %-6s  new %.2f/day | repeat %.2f/day | all %.2f/day   (%d new, %d repeat over %d days)\n",
        $k, $x['new'] / $x['days'], $x['repeat'] / $x['days'], ($x['new'] + $x['repeat']) / $x['days'], $x['new'], $x['repeat'], $x['days']);
}

echo "\n== each day of the month: new purchases per occurrence (all payments) ==\n";
for ($day = 1; $day <= 31; $day++) {
    $n = $occDom[$day] ?? 0;
    if (! $n) {
        continue;
    }
    $new = $byDom[$day]['new'] ?? 0; $all = $new + ($byDom[$day]['repeat'] ?? 0);
    printf("  %2d: new %.2f (%d in %d)  all %.2f\n", $day, $new / $n, $new, $n, $all / $n);
}

$names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
echo "\n== weekday: per day on average (new | all) ==\n";
foreach ($names as $i => $name) {
    $n = $occDow[$i] ?? 0;
    if (! $n) {
        continue;
    }
    $new = $byDow[$i]['new'] ?? 0; $all = $new + ($byDow[$i]['repeat'] ?? 0);
    printf("  %s: new %.2f | all %.2f  (%d days)\n", $name, $new / $n, $all / $n, $n);
}

echo "\n== the last 21 days (new / repeat) ==\n";
for ($d = $last->copy()->subDays(20)->startOfDay(); $d->lte($last); $d->addDay()) {
    $c = $byDate[$d->toDateString()] ?? ['new' => 0, 'repeat' => 0];
    echo '  ', $d->toDateString(), ' ', $d->format('D'), ": {$c['new']} / {$c['repeat']}\n";
}
