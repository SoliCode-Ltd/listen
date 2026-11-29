<?php

/*
 * One-off, read-only: how many members the yearly invitation would reach today, by the same
 * rules as App\Support\YearlyInvite (monthly card plan running, active, not set to end, no plan
 * change waiting, at least two card payments not refunded), and how many pay by hand monthly.
 * Counts only.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BillingSubscription;
use App\Models\Payment;
use App\Services\Billing\StripePricePlans;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$prices = app(StripePricePlans::class);
$counts = ['active card' => 0, 'monthly' => 0, 'not set to end' => 0, 'no change waiting' => 0, 'paid twice+' => 0];
$byPlan = [];
foreach (BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')->get() as $s) {
    if (! $s->valid() || $s->onTrial()) {
        continue;
    }
    $counts['active card']++;
    $price = trim((string) $s->stripe_price) ?: trim((string) ($s->items()->latest('id')->value('stripe_price') ?? ''));
    $run = $price !== '' ? $prices->planFor($price) : null;
    if (($run['cycle'] ?? '') !== 'monthly' || ! $run['plan']->stripe_price_yearly) {
        continue;
    }
    $counts['monthly']++;
    if ($s->onGracePeriod()) {
        continue;
    }
    $counts['not set to end']++;
    if (DB::table('plan_changes')->where('user_id', $s->user_id)->where('status', 'scheduled')->exists()) {
        continue;
    }
    $counts['no change waiting']++;
    $paid = Payment::query()->where('user_id', $s->user_id)->whereIn('method', ['card', 'apple_pay', 'google_pay', 'link'])
        ->whereColumn('refunded_minor', '<', 'amount_minor')->count();
    if ($paid < 2) {
        continue;
    }
    $counts['paid twice+']++;
    $byPlan[$run['plan']->slug] = ($byPlan[$run['plan']->slug] ?? 0) + 1;
}
echo 'card subscriptions, step by step: ', json_encode($counts), "\n";
echo 'would be invited, by plan: ', json_encode($byPlan), "\n";
$manual = DB::table('subscriptions')->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
    ->where('subscriptions.status', 'active')->where('plans.price_cents', '>', 0)
    ->where('subscriptions.billing_payment_state', 'manual_override')
    ->where(fn ($q) => $q->whereNull('subscriptions.current_period_end')->orWhere('subscriptions.current_period_end', '>', now()))->count();
echo "members on a plan paid by hand now: $manual\n";
echo 'pay-by-hand payments approved, monthly / yearly: ', json_encode(DB::table('manual_payment_requests')->where('status', 'approved')
    ->selectRaw('billing_cycle, count(*) n')->groupBy('billing_cycle')->pluck('n', 'billing_cycle')), "\n";
