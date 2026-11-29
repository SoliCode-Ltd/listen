<?php

/*
 * One-off, read-only: each paid plan as members see it (price, yearly price, credits,
 * voice minutes, main features), what it can cost at full use and after card fees,
 * how many members are on it and on which price, and how much of their allowance
 * paying members really used in November. Counts and averages only.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plan;
use App\Support\Credits;
use App\Support\PlanCostEstimate;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'credits per voice minute: ', Credits::PER_MINUTE, '; cost per premium minute now $', round(PlanCostEstimate::costPerMinute(), 4),
    ', from Jan 2027 $', round(PlanCostEstimate::costPerMinute(\Illuminate\Support\Carbon::create(2027, 1, 1)), 4), "\n";
echo 'yearly discount setting: ', \App\Models\SiteSetting::get('yearly_discount_percent', '?'), "\n\n";

$plans = Plan::query()->orderBy('price_cents')->get();
foreach ($plans as $p) {
    $price = $p->price_cents / 100;
    echo "== {$p->name} ({$p->slug}) ", $p->is_active ? 'on sale' : 'NOT on sale', ", kind {$p->kind}: \$", number_format($price, 2), "/month\n";
    echo '   credits a month: ', number_format((int) $p->monthly_chars), ' = ', $p->monthly_chars > 0 ? floor($p->monthly_chars / Credits::PER_MINUTE) : 0, " voice minutes\n";
    echo '   voice tier ', $p->voice_tier, '; cloning ', $p->voice_cloning_enabled ? 'yes' : 'no', '; dialogue ', $p->dialogue_enabled ? 'yes' : 'no',
        '; commercial use ', $p->commercial_use_allowed ? 'yes' : 'no', '; max chars per request ', $p->max_chars_per_request, "\n";
    if ($price > 0 && $p->monthly_chars > 0) {
        $e = PlanCostEstimate::fullUse((int) $p->monthly_chars, $price);
        echo '   full use costs us $', $e['cost_now'], ' now / $', $e['cost'], ' from Jan 2027; after card fees $', $e['net'],
            '; profit at full use (2027 prices) $', $e['profit'], ' (', $e['percent'], "%)\n";
    }
    $subs = DB::table('subscriptions')->where('plan_id', $p->id)->where('status', 'active')
        ->where(fn ($q) => $q->whereNull('current_period_end')->orWhere('current_period_end', '>', now()));
    $members = (clone $subs)->distinct()->count('user_id');
    echo "   members on it now: $members\n";
    if ($price > 0) {
        $byPrice = DB::table('billing_subscriptions')->where('type', 'default')->whereIn('stripe_status', ['active', 'trialing', 'past_due'])
            ->whereIn('stripe_price', array_filter([$p->stripe_price_monthly, $p->stripe_price_yearly]))
            ->selectRaw("CASE WHEN stripe_price = ? THEN 'monthly (current)' ELSE 'yearly (current)' END k, count(*) n", [$p->stripe_price_monthly])
            ->groupBy('k')->pluck('n', 'k')->all();
        echo '   card subscriptions on its current prices: ', json_encode($byPrice), "\n";
        $ids = (clone $subs)->pluck('user_id');
        if ($ids->isNotEmpty() && $p->monthly_chars > 0) {
            $used = DB::table('usage_counters')->whereIn('user_id', $ids)->where('period_ym', '2026-11')->pluck('total_chars', 'user_id');
            $shares = $ids->map(fn ($id) => min(1.5, ((int) ($used[$id] ?? 0)) / $p->monthly_chars))->sort()->values();
            $n = $shares->count();
            printf("   November use of the allowance: average %.0f%%, median %.0f%%, used 80%%+ : %d of %d, used nothing: %d\n",
                $shares->avg() * 100, $shares[intdiv($n, 2)] * 100, $shares->filter(fn ($s) => $s >= 0.8)->count(), $n, $shares->filter(fn ($s) => $s == 0)->count());
        }
    }
    echo "\n";
}
// Card subscriptions on older prices (kept when a price changed).
$current = $plans->flatMap(fn ($p) => [$p->stripe_price_monthly, $p->stripe_price_yearly])->filter()->all();
echo 'card subscriptions on older prices: ', DB::table('billing_subscriptions')->where('type', 'default')
    ->whereIn('stripe_status', ['active', 'trialing', 'past_due'])->whereNotIn('stripe_price', $current)->count(), "\n";
