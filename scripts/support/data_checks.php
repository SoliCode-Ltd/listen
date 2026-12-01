<?php

/*
 * One-off, read-only: the exact grouped query the faster "Money by month" uses, run on live's
 * MySQL before it is deployed, to prove it works there and gives the same sums. Totals only.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), ' driver: ', DB::connection()->getDriverName(), ' sql_mode: ', DB::selectOne('select @@sql_mode as m')->m, "\n";
$t = microtime(true);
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
echo 'query in ', round((microtime(true) - $t) * 1000, 1), " ms, rows: ", $sums->count(), "\n";
foreach ($sums as $r) {
    echo "  {$r->ym} | {$r->method} | {$r->currency}: {$r->n}, net ".number_format($r->net_minor / 100, 2).', refunded '.number_format($r->refunded_minor / 100, 2)."\n";
}
