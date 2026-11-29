<?php

/*
 * One-off, read-only (Stripe GET only): why member #5712's paid invoice for the period now
 * running was not found (what the switch to yearly takes the unused credits off), and which
 * prices the members on older monthly prices are on, with their amounts. Amounts and dates only.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BillingSubscription;
use App\Services\Billing\StripePricePlans;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$stripe = Cashier::stripe();
$s = BillingSubscription::query()->where('user_id', 5712)->where('type', 'default')->latest('id')->first();
$live = $stripe->subscriptions->retrieve($s->stripe_id, []);
$item = $live->items->data[0];
echo 'status ', $live->status, ', price ', $item->price->id, ' ', $item->price->unit_amount, ', period ', date('Y-m-d H:i', $item->current_period_start), ' to ', date('Y-m-d H:i', $item->current_period_end), ', created ', date('Y-m-d H:i', $live->created), "\n";
foreach ($stripe->invoices->all(['subscription' => $s->stripe_id, 'limit' => 10])->data as $inv) {
    echo '  invoice ', $inv->status, ' ', $inv->billing_reason, ' total ', $inv->total, ' paid ', $inv->amount_paid, ' created ', date('Y-m-d H:i', $inv->created), "\n";
    foreach ($inv->lines->data as $l) {
        echo '    line ', $l->amount, ' proration ', json_encode((bool) ($l->proration ?? $l->parent->subscription_item_details->proration ?? false)), ' period ', date('Y-m-d H:i', $l->period->start), ' to ', date('Y-m-d H:i', $l->period->end), "\n";
    }
}

echo "\n== monthly prices members are on ==\n";
$prices = app(StripePricePlans::class);
$by = [];
foreach (BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')->get() as $b) {
    if (! $b->valid() || $b->onTrial()) {
        continue;
    }
    $p = trim((string) $b->stripe_price);
    $run = $prices->planFor($p);
    if (($run['cycle'] ?? '') !== 'monthly') {
        continue;
    }
    $by[$p] = ($by[$p] ?? ['plan' => $run['plan']->slug, 'today' => $p === $run['plan']->stripe_price_monthly, 'n' => 0]);
    $by[$p]['n']++;
}
foreach ($by as $id => $x) {
    $pr = $stripe->prices->retrieve($id);
    echo '  ', $x['plan'], ' ', $x['today'] ? "today's" : 'older', ' price ', strtoupper($pr->currency), ' ', $pr->unit_amount / 100, ': ', $x['n'], " members\n";
}
