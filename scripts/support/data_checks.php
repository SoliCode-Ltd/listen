<?php

/*
 * One-off, read-only: the payment ledger (Billing → Payments) by month of paid_at, method and
 * currency, with and without admins' own payments, to compare with Stripe and the approved
 * InstaPay / Vodafone Cash requests. Counts and sums only. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
echo 'ledger rows: ', Payment::query()->count(), ', first paid: ', Payment::query()->min('paid_at'), "\n";
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->all();
$rows = Payment::query()->get(['user_id', 'method', 'currency', 'amount_minor', 'refunded_minor', 'paid_at']);
$g = [];
foreach ($rows as $p) {
    $m = optional($p->paid_at)->format('Y-m') ?? 'none';
    $k = $m.' | '.$p->method.' | '.strtoupper((string) $p->currency);
    $admin = in_array($p->user_id, $admins, true) ? 'admin' : 'member';
    $g[$k][$admin]['n'] = ($g[$k][$admin]['n'] ?? 0) + 1;
    $g[$k][$admin]['gross'] = ($g[$k][$admin]['gross'] ?? 0) + $p->amount_minor;
    $g[$k][$admin]['ref'] = ($g[$k][$admin]['ref'] ?? 0) + $p->refunded_minor;
}
ksort($g);
foreach ($g as $k => $who) {
    foreach ($who as $w => $v) {
        echo "  {$k} | {$w}: {$v['n']} payments, gross ".number_format($v['gross'] / 100, 2).', refunded '.number_format($v['ref'] / 100, 2)."\n";
    }
}
echo 'distinct currencies: ', json_encode($rows->pluck('currency')->map(fn ($c) => strtoupper((string) $c))->unique()->values()), "\n";
