<?php

/*
 * One-off, read-only (Stripe is only read: GET requests), before the yearly invitation goes
 * live, after Basic went back to $4. For each plan on sale: its monthly and yearly prices in Stripe, and whether the yearly
 * price is the monthly one x 12 less the yearly discount. For each member the email would
 * reach (a card subscription in Stripe, active, on a monthly price): the price they are on
 * (today's or an older one), what they really pay a month, any discount on the subscription,
 * whether the switch would find the paid invoice of the month (the unused-credits deduction),
 * and whether "50% less" and "a year for the price of 6 months" are true for them. Prints
 * member ids only for cases that need a look.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\Billing\StripePricePlans;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$stripe = Cashier::stripe();
$pct = SiteSetting::yearlyDiscountPercent();
echo "yearly discount: {$pct}%\n\n== plans on sale ==\n";
$yearlyOf = [];
foreach (Plan::query()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get() as $plan) {
    if ($plan->isPack()) {
        continue;
    }
    try {
        $m = $plan->stripe_price_monthly ? $stripe->prices->retrieve($plan->stripe_price_monthly) : null;
        $y = $plan->stripe_price_yearly ? $stripe->prices->retrieve($plan->stripe_price_yearly) : null;
    } catch (Throwable $e) {
        echo "  {$plan->slug}: could not read its prices (".substr($e->getMessage(), 0, 80).")\n";
        continue;
    }
    $mAmt = (int) ($m->unit_amount ?? 0);
    $yAmt = (int) ($y->unit_amount ?? 0);
    $expected = (int) round($mAmt * 12 * (100 - $pct) / 100);
    $yearlyOf[$plan->id] = $yAmt;
    printf("  %-11s site \$%.2f | Stripe monthly %s %.2f (%s, active %s) | yearly %s %.2f (%s, active %s) | expected yearly %.2f -> %s\n",
        $plan->slug, $plan->price_cents / 100, strtoupper((string) ($m->currency ?? '?')), $mAmt / 100, $m->recurring->interval ?? '?', json_encode($m->active ?? null),
        strtoupper((string) ($y->currency ?? '?')), $yAmt / 100, $y->recurring->interval ?? '?', json_encode($y->active ?? null),
        $expected / 100, abs($yAmt - $expected) <= 1 && $mAmt === (int) $plan->price_cents ? 'OK' : 'CHECK');
}

echo "\n== members the email would reach ==\n";
$prices = app(StripePricePlans::class);
$c = ['reached' => 0, 'today_price' => 0, 'older_price' => 0, 'discount_on_sub' => 0, 'cancel_asked' => 0, 'invoice_found' => 0, 'invoice_missing' => 0, 'claim_true' => 0, 'claim_not_true' => 0, 'stripe_differs' => 0];
$look = [];
foreach (BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')->orderByDesc('id')->get()->unique('user_id') as $s) {
    if (! $s->valid() || $s->onTrial() || trim((string) $s->stripe_id) === '') {
        continue;
    }
    $price = trim((string) $s->stripe_price) ?: trim((string) ($s->items()->latest('id')->value('stripe_price') ?? ''));
    $run = $price !== '' ? $prices->planFor($price) : null;
    if (($run['cycle'] ?? '') !== 'monthly') {
        continue;
    }
    $plan = $run['plan'];
    if ($plan->isPack() || ! $plan->is_active || $plan->price_cents <= 0 || ! $plan->stripe_price_yearly) {
        continue;
    }
    $c['reached']++;
    $price === $plan->stripe_price_monthly ? $c['today_price']++ : $c['older_price']++;
    $todayRule = $price === $plan->stripe_price_monthly;
    try {
        $live = $stripe->subscriptions->retrieve($s->stripe_id, ['expand' => ['discounts']]);
    } catch (Throwable $e) {
        $look[] = "#{$s->user_id}: subscription not read";

        continue;
    }
    $item = $live->items->data[0] ?? null;
    $livePrice = (string) ($item->price->id ?? '');
    if ($livePrice !== $price || ($live->status ?? '') !== 'active') {
        $c['stripe_differs']++;
        $look[] = "#{$s->user_id}: Stripe says {$live->status} on {$livePrice}, the site {$price}";
    }
    $monthly = (int) ($item->price->unit_amount ?? 0);
    // The branch's rule: invited only when paying today's price or more, in dollars.
    $invited = $todayRule || (strtolower((string) ($item->price->currency ?? '')) === 'usd' && $monthly > 0 && $monthly >= (int) $plan->price_cents);
    if (! $invited) {
        $c['left_out_cheaper_older_price'] = ($c['left_out_cheaper_older_price'] ?? 0) + 1;

        continue;
    }
    $c['invited'] = ($c['invited'] ?? 0) + 1;
    if (! empty($live->discounts) || ! empty($live->discount)) {
        $c['discount_on_sub']++;
    }
    if ($live->cancel_at_period_end ?? false) {
        $c['cancel_asked']++;
    }
    // What the switch reads to take the unused credits off: the paid invoice of this period.
    $start = (int) ($item->current_period_start ?? 0);
    $found = null;
    foreach ($stripe->invoices->all(['subscription' => $s->stripe_id, 'status' => 'paid', 'limit' => 10])->data as $inv) {
        foreach ($inv->lines->data as $line) {
            $proration = (bool) ($line->proration ?? false) || (bool) ($line->parent->subscription_item_details->proration ?? false);
            if ((int) $line->amount > 0 && ! $proration && abs((int) ($line->period->start ?? 0) - $start) <= 300) {
                $found = (int) $line->amount;
                break 2;
            }
        }
    }
    $found !== null ? $c['invoice_found']++ : $c['invoice_missing']++;
    if ($found === null) {
        $look[] = "#{$s->user_id}: no paid invoice for this period (nothing would be taken off)";
    }
    // "50% less / a year for the price of 6 months" against what they really pay a month.
    $yearly = $yearlyOf[$plan->id] ?? 0;
    $pays = $monthly;
    $saving = $pays > 0 ? 100 - ($yearly * 100 / ($pays * 12)) : 0;
    if ($saving >= $pct - 0.5) {
        $c['claim_true']++;
    } else {
        $c['claim_not_true']++;
        $look[] = sprintf('#%d on %s: pays %.2f a month, yearly %.2f saves %.1f%%, not %d%%', $s->user_id, $plan->slug, $pays / 100, $yearly / 100, $saving, $pct);
    }
}
echo json_encode($c), "\n";
echo "need a look:\n  ".implode("\n  ", $look ?: ['none'])."\n";
