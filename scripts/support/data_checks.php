<?php

/*
 * One-off, read-only, before the yearly invitation goes live: whether credits follow the
 * plan's own dates here (what the card switch to yearly takes off depends on it), and how many
 * members the "Members on a monthly plan" audience would reach today, by way of paying, with
 * what is left out and why (the rules of App\Support\YearlyInvite on the branch). Counts only.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BillingSubscription;
use App\Models\ManualPaymentRequest;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Services\Billing\StripePricePlans;
use App\Support\CreditPeriod;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'credits follow the plan dates since: ', json_encode(CreditPeriod::switchedAt()?->toDateTimeString()), "\n";
echo 'yearly discount now: ', SiteSetting::yearlyDiscountPercent(), "%\n";
$prices = app(StripePricePlans::class);
$why = [];
$card = 0;
$cardIds = [];
foreach (BillingSubscription::query()->where('type', 'default')->orderByDesc('id')->get()->unique('user_id') as $s) {
    if (! $s->valid()) {
        continue;
    }
    $cardIds[$s->user_id] = true;
    if (strtolower((string) $s->stripe_status) !== 'active' || $s->onTrial()) {
        $why['card: trial or unpaid renewal ('.$s->stripe_status.')'] = ($why['card: trial or unpaid renewal ('.$s->stripe_status.')'] ?? 0) + 1;
        continue;
    }
    $price = trim((string) $s->stripe_price) ?: trim((string) ($s->items()->latest('id')->value('stripe_price') ?? ''));
    $run = $price !== '' ? $prices->planFor($price) : null;
    if (! $run) { $why['card: price not known'] = ($why['card: price not known'] ?? 0) + 1; continue; }
    if ($run['cycle'] !== 'monthly') { $why['card: already yearly'] = ($why['card: already yearly'] ?? 0) + 1; continue; }
    $p = $run['plan'];
    if ($p->isPack() || ! $p->is_active || $p->price_cents <= 0 || ! $p->stripe_price_yearly) { $why['card: plan not on sale or no yearly price ('.$p->slug.')'] = ($why['card: plan not on sale or no yearly price ('.$p->slug.')'] ?? 0) + 1; continue; }
    $card++;
}
$manual = 0;
foreach (Subscription::query()->where('status', 'active')->where('billing_payment_state', 'manual_override')->where('current_period_end', '>', now())->with('plan')->get() as $row) {
    if (isset($cardIds[$row->user_id])) {
        continue;
    }
    if ((int) Subscription::query()->where('user_id', $row->user_id)->max('id') !== (int) $row->id) { continue; }
    $paid = ManualPaymentRequest::query()->where('user_id', $row->user_id)->where('status', 'approved')
        ->where('approved_subscription_id', $row->id)->where('plan_id', $row->plan_id)->latest('id')->first();
    if (! $paid) { $why['manual: given by the team'] = ($why['manual: given by the team'] ?? 0) + 1; continue; }
    if (strtolower((string) $paid->billing_cycle) !== 'monthly') { $why['manual: already yearly'] = ($why['manual: already yearly'] ?? 0) + 1; continue; }
    $p = $row->plan;
    if (! $p || $p->isPack() || ! $p->is_active || $p->price_cents <= 0 || ! $p->stripe_price_yearly) { $why['manual: pack or plan not on sale'] = ($why['manual: pack or plan not on sale'] ?? 0) + 1; continue; }
    $manual++;
}
echo "would reach: by card $card, by manual payment $manual, in all ".($card + $manual)." (before the newsletter's own skips)\n";
echo 'left out: ', json_encode($why), "\n";
