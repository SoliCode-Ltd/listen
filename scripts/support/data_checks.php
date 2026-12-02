<?php
// One-off, read-only, counts only: payments per Cairo day for the last 10 days, admins left out.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$tz = 'Africa/Cairo';
$since = now()->setTimezone($tz)->subDays(10)->startOfDay()->setTimezone('UTC');
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->all();
$rows = DB::table('payments')->where('paid_at', '>=', $since)->when($admins, fn ($q) => $q->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $admins)))->get(['paid_at', 'method', 'amount_minor', 'refunded_minor', 'currency', 'description']);
$days = [];
foreach ($rows as $r) {
    $d = \Carbon\Carbon::parse($r->paid_at, 'UTC')->setTimezone($tz)->format('Y-m-d D');
    $k = strtoupper($r->currency);
    $days[$d]['n'] = ($days[$d]['n'] ?? 0) + 1;
    $days[$d]['new'] = ($days[$d]['new'] ?? 0) + (str_contains((string) $r->description, 'creation') || in_array($r->method, ['instapay', 'vodafone_cash'], true) ? 1 : 0);
    $days[$d][$k] = ($days[$d][$k] ?? 0) + ($r->amount_minor - $r->refunded_minor) / 100;
}
ksort($days);
echo "== payments per Cairo day (count, of which new subscriptions or manual payments, net by currency) ==\n";
foreach ($days as $d => $v) { $n = $v['n']; $new = $v['new']; unset($v['n'], $v['new']); echo "  {$d}: {$n} payments, {$new} new | ".json_encode($v)."\n"; }
