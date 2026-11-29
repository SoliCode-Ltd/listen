<?php

/*
 * One-off, read-only overview for the owner: when members started joining, sign-ups
 * per month, paying members, payments and revenue per month (by currency), and how
 * many first-time buyers paid again. Totals only; no member is named.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'first member joined: ', DB::table('users')->min('created_at'), "\n";
echo 'members now: ', DB::table('users')->count(), "\n";
echo "== sign-ups per month ==\n";
foreach (DB::table('users')->selectRaw("DATE_FORMAT(created_at, '%Y-%m') m, count(*) n")->groupBy('m')->orderBy('m')->get() as $r) {
    echo "  {$r->m}: {$r->n}\n";
}

$pay = DB::table('payments')->whereColumn('refunded_minor', '<', 'amount_minor')->orderBy('paid_at')->get(['user_id', 'paid_at', 'amount_minor', 'refunded_minor', 'currency']);
echo "== payments per month: count, paying members, revenue by currency (after refunds) ==\n";
$months = [];
foreach ($pay as $p) {
    $m = Carbon::parse($p->paid_at, 'UTC')->tz('Africa/Cairo')->format('Y-m');
    $months[$m]['n'] = ($months[$m]['n'] ?? 0) + 1;
    $months[$m]['users'][$p->user_id] = true;
    $cur = strtoupper($p->currency);
    $months[$m]['rev'][$cur] = ($months[$m]['rev'][$cur] ?? 0) + ($p->amount_minor - $p->refunded_minor) / 100;
}
foreach ($months as $m => $x) {
    $rev = implode(', ', array_map(fn ($c, $v) => $c.' '.number_format($v, 2), array_keys($x['rev']), $x['rev']));
    echo "  $m: {$x['n']} payments, ".count($x['users'])." members, $rev\n";
}
$byUser = $pay->groupBy('user_id');
echo 'members who ever paid: ', $byUser->count(), "\n";
echo 'members who paid more than once: ', $byUser->filter(fn ($g) => $g->count() > 1)->count(), "\n";
// First-time buyers at least 35 days ago: did they pay again?
$cut = now()->subDays(35);
$old = $byUser->filter(fn ($g) => Carbon::parse($g->first()->paid_at)->lt($cut));
echo 'first paid 35+ days ago: ', $old->count(), '; of them paid again: ', $old->filter(fn ($g) => $g->count() > 1)->count(), "\n";

$subs = DB::table('billing_subscriptions')->where('type', 'default')->whereIn('stripe_status', ['active', 'trialing', 'past_due']);
echo 'card subscriptions running now: ', (clone $subs)->count(), ' (set to end: ', (clone $subs)->whereNotNull('ends_at')->count(), ")\n";
$planCol = DB::getSchemaBuilder()->hasTable('subscriptions') ? 'subscriptions' : null;
if ($planCol) {
    $paid = DB::table('subscriptions')->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
        ->where('subscriptions.status', 'active')->where('plans.price_cents', '>', 0)
        ->where(fn ($q) => $q->whereNull('subscriptions.current_period_end')->orWhere('subscriptions.current_period_end', '>', now()));
    echo 'members on a paid plan now (any way of paying): ', (clone $paid)->distinct()->count('subscriptions.user_id'), "\n";
    foreach ((clone $paid)->selectRaw('plans.name, count(distinct subscriptions.user_id) n')->groupBy('plans.name')->orderByDesc('n')->get() as $r) {
        echo "  {$r->name}: {$r->n}\n";
    }
}
echo 'cancellations counted: ', DB::table('subscription_cancellations')->whereNotNull('cancelled_at')->whereNull('resumed_at')->count(), "\n";
