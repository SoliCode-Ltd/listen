<?php

/*
 * Whether a business plan is needed: the facts from the site's own records.
 *
 *   - every active plan as it is (price, minutes, limits, API, agents, speech to text)
 *     and how many active subscriptions it has;
 *   - how full each paid plan's credits get (each paying member's last finished
 *     period and current one): how many use most of them, or all of them;
 *   - extra credits bought in the last 90 days, by the buyer's plan;
 *   - the developer API: keys, members using it, requests and audio in the last
 *     30 days, by plan;
 *   - how many enquiries in the last 90 days (contact form, and the contacts the
 *     site's own voice agents took) mention a company, the API or working together.
 *
 * Read-only (READ ONLY database session). Prints counts, plans and figures only:
 * never a member id, a name, an address or a text.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/business_plan_facts.php
 */

use App\Filament\Resources\AgentResource;
use App\Models\Plan;
use App\Support\Credits;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
ini_set('memory_limit', '1024M');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";

$minutes = fn (int|float $credits): string => number_format($credits / Credits::PER_MINUTE, 0);
$quantile = function (array $values, float $q): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);

    return (float) $values[(int) floor($q * (count($values) - 1))];
};

// 1. The plans.
$plans = Plan::query()->where('is_active', true)->orderBy('price_cents')->get();
$subs = DB::table('subscriptions')->where('status', 'active')->selectRaw('plan_id, count(*) as n')->groupBy('plan_id')->pluck('n', 'plan_id');
echo "\n== Active plans ==\n";
foreach ($plans as $plan) {
    $credits = (int) $plan->monthly_chars;
    $price = (int) $plan->price_cents;
    printf("  %s%s: \$%s/month | %s min/month (%s credits) | \$%s per minute | %s active subscriptions\n",
        $plan->slug, $plan->isPack() ? ' (pack)' : '', number_format($price / 100, 2), $minutes($credits), number_format($credits),
        $credits > 0 ? number_format($price / 100 / ($credits / Credits::PER_MINUTE), 3) : '-', (int) ($subs[$plan->id] ?? 0));
    printf("    voices %s | commercial use %s | %s a day | %s characters a request | API %s%s | agents %s | speech to text %s min | cloned voices %s | dubbing %s a month\n",
        (string) ($plan->voice_tier ?: '-'), $plan->commercial_use_allowed ? 'yes' : 'no',
        (int) $plan->daily_requests > 0 ? (int) $plan->daily_requests : 'unlimited', number_format((int) $plan->max_chars_per_request),
        $plan->api_access_enabled ? 'yes' : 'no',
        $plan->api_access_enabled ? ' ('.((int) $plan->api_requests_per_minute ?: 'default').'/min, '.((int) $plan->api_concurrency ?: 'default').' at once)' : '',
        $plan->agents_enabled ? ((int) $plan->agents_max).' agents, '.((int) $plan->agent_minutes_per_month).' min' : 'no',
        $plan->transcription_enabled ? (int) $plan->transcription_minutes_month : 'no',
        $plan->voice_cloning_enabled ? (int) $plan->voice_cloning_max_voices : 'no',
        $plan->video_dubbing_enabled ? (int) $plan->video_dubs_per_month : 'no');
}

// 2. Paying members and how full their credits get.
$paidPlans = $plans->filter(fn (Plan $p) => (int) $p->price_cents > 0 && ! $p->isPack())->keyBy('id');
$memberPlan = DB::table('subscriptions')->where('status', 'active')->whereIn('plan_id', $paidPlans->keys())
    ->orderBy('id')->get(['user_id', 'plan_id'])->pluck('plan_id', 'user_id');
echo "\n== How full paid plans' credits get (each paying member's last finished period, and the current one) ==\n";
$byPlan = [];
foreach ($memberPlan->chunk(500, true) as $chunk) {
    $rows = DB::table('usage_counters')->whereIn('user_id', $chunk->keys())->orderByDesc('id')->get(['user_id', 'total_chars', 'bonus_chars', 'extra_chars']);
    $seen = [];
    foreach ($rows as $row) {
        $n = $seen[$row->user_id] = ($seen[$row->user_id] ?? 0) + 1;
        if ($n > 2) {
            continue;
        }
        $plan = $paidPlans[$chunk[$row->user_id]];
        $allowance = max(1, (int) $plan->monthly_chars + (int) $row->bonus_chars);
        $byPlan[$plan->slug][$n === 1 ? 'current' : 'last'][] = [(int) $row->total_chars / $allowance, (int) $row->total_chars, (int) $row->extra_chars];
    }
}
foreach ($paidPlans as $plan) {
    $members = $memberPlan->filter(fn ($p) => (int) $p === (int) $plan->id)->count();
    foreach (['last' => 'last finished period', 'current' => 'current period'] as $key => $label) {
        $rows = $byPlan[$plan->slug][$key] ?? [];
        $shares = array_column($rows, 0);
        $used = array_column($rows, 1);
        printf("  %s (%d paying), %s: %d with usage | median %d%% of credits | 90th percentile %d%% | over 80%%: %d | all used (100%%+): %d | most used: %s min | extra credits on: %d\n",
            $plan->slug, $members, $label, count($rows), round(100 * $quantile($shares, .5)), round(100 * $quantile($shares, .9)),
            count(array_filter($shares, fn ($s) => $s >= .8)), count(array_filter($shares, fn ($s) => $s >= 1)),
            $used === [] ? '0' : $minutes(max($used)), count(array_filter(array_column($rows, 2), fn ($e) => $e > 0)));
    }
}

// 3. Extra credits bought.
echo "\n== Extra credits bought, last 90 days (paid) ==\n";
$extra = DB::table('char_pack_purchases')->where('kind', 'extra_credits')->where('status', 'paid')->where('paid_at', '>=', now()->subDays(90))
    ->selectRaw('plan_id, currency, count(*) as n, count(distinct user_id) as buyers, sum(amount_minor) as amount, sum(chars) as credits')
    ->groupBy('plan_id', 'currency')->get();
if ($extra->isEmpty()) {
    echo "  none\n";
}
foreach ($extra as $row) {
    printf("  %s: %d purchases by %d members, %s %s, %s min\n", $plans->firstWhere('id', $row->plan_id)?->slug ?? 'no plan', $row->n, $row->buyers,
        number_format($row->amount / 100, 2), $row->currency, $minutes((int) $row->credits));
}

// 4. The developer API.
echo "\n== Developer API ==\n";
$keys = DB::table('api_keys')->whereNull('revoked_at');
printf("  keys not revoked: %d, held by %d members (used in the last 30 days: %d keys)\n", (clone $keys)->count(), (clone $keys)->distinct()->count('user_id'),
    (clone $keys)->where('last_used_at', '>=', now()->subDays(30))->count());
if (Schema::hasTable('api_request_logs')) {
    $logs = DB::table('api_request_logs')->where('created_at', '>=', now()->subDays(30))
        ->selectRaw('user_id, count(*) as requests, sum(case when credits > 0 then 1 else 0 end) as charged, sum(credits) as credits')
        ->groupBy('user_id')->get();
    printf("  last 30 days: %d members called it, %d requests, %d of them made audio, %s min of audio\n",
        $logs->count(), $logs->sum('requests'), $logs->sum('charged'), $minutes((int) $logs->sum('credits')));
    $perPlan = [];
    foreach ($logs as $row) {
        $slug = isset($memberPlan[$row->user_id]) ? $paidPlans[$memberPlan[$row->user_id]]->slug : 'no paid plan now';
        $perPlan[$slug][] = (int) $row->credits;
    }
    foreach ($perPlan as $slug => $credits) {
        printf("    %s: %d members, %s min (the biggest one %s min)\n", $slug, count($credits), $minutes(array_sum($credits)), $minutes(max($credits)));
    }
}

// 5. Enquiries that mention a company, the API or working together.
// Words that point at a company or an integration (not "team": the agents' own notes say the team will call back).
$business = '/\b(api|business|company|enterprise|integrat\w*|partner\w*|invoice|agency|publisher)\b|شرك|مؤسس|تعاون|شراك|ربط|تكامل|فاتور|وكال|ناشر/iu';
echo "\n== Enquiries in the last 90 days ==\n";
$contacts = DB::table('contacts')->where('created_at', '>=', now()->subDays(90))->get(['subject', 'message']);
printf("  contact form: %d messages, %d mention a company, the API or working together\n", $contacts->count(),
    $contacts->filter(fn ($c) => preg_match($business, (string) $c->subject.' '.(string) $c->message) === 1)->count());
$house = rescue(fn () => DB::table('agents')->whereIn('public_id', AgentResource::houseAgentIds())->pluck('id'), collect(), false);
if ($house->isNotEmpty()) {
    $notes = rescue(fn () => DB::table('agent_contacts')->whereIn('agent_id', $house)->where('created_at', '>=', now()->subDays(90))->pluck('note'), collect(), false);
    printf("  the site's own voice agents: %d contacts taken, %d mention a company, the API or working together\n", $notes->count(),
        $notes->filter(fn ($n) => preg_match($business, (string) $n) === 1)->count());
}
