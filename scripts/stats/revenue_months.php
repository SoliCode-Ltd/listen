<?php

/*
 * Read-only: money taken, month by month and for each of the last 30 days (Saudi time), by
 * currency and how it was paid (card, Apple Pay, InstaPay...), with refunds taken off. Counts and
 * amounts only. Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/revenue_months.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$zone = 'Asia/Riyadh';
$since30 = Carbon::now($zone)->subDays(29)->startOfDay()->utc();
$out = ['zone' => $zone, 'first_payment' => null, 'months' => [], 'last_30_days' => [], 'methods_last_30_days' => []];

$first = DB::table('payments')->min('paid_at');
$out['first_payment'] = $first ? Carbon::parse($first, 'UTC')->setTimezone($zone)->toDateTimeString() : null;

$add = function (array &$bucket, $p): void {
    $currency = strtoupper((string) ($p->currency ?: 'USD'));
    $bucket[$currency]['payments'] = ($bucket[$currency]['payments'] ?? 0) + 1;
    $bucket[$currency]['gross'] = round(($bucket[$currency]['gross'] ?? 0) + $p->amount_minor / 100, 2);
    $bucket[$currency]['refunded'] = round(($bucket[$currency]['refunded'] ?? 0) + $p->refunded_minor / 100, 2);
};

foreach (DB::table('payments as p')
    ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
    ->orderBy('p.paid_at')
    ->cursor(['p.paid_at', 'p.amount_minor', 'p.refunded_minor', 'p.currency', 'p.method', 'p.description']) as $p) {
    $at = Carbon::parse($p->paid_at, 'UTC')->setTimezone($zone);
    $month = $at->format('Y-m');
    $out['months'][$month] ??= [];
    $add($out['months'][$month], $p);
    if (Carbon::parse($p->paid_at, 'UTC')->gte($since30)) {
        $day = $at->toDateString();
        $out['last_30_days'][$day] ??= [];
        $add($out['last_30_days'][$day], $p);
        $method = (string) $p->method;
        $out['methods_last_30_days'][$method] ??= [];
        $add($out['methods_last_30_days'][$method], $p);
    }
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
