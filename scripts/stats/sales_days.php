<?php

/*
 * Read-only: the last days' sales and where the buyers came from.
 *
 * For each of the last STATS_DAYS days (Saudi time): the subscriptions started (website
 * card payments), the InstaPay / Vodafone Cash requests, the members who signed up, and the
 * newsletters sent. For each subscription started: how its member found the site
 * (MemberSource: last place before signing up, first visit, first page), where they signed up
 * (website or an app), their country and how long after signing up they paid.
 *
 * Totals only: sales of one day, plan, country and source are counted together, with no line per
 * buyer, because the job's log is public. Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=21 php' < scripts/stats/sales_days.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$zone = 'Asia/Riyadh';
$days = max(1, min(60, (int) (getenv('STATS_DAYS') ?: 21)));
$since = Carbon::now($zone)->subDays($days - 1)->startOfDay()->utc();
$day = fn ($at): ?string => $at === null ? null : Carbon::parse($at, 'UTC')->setTimezone($zone)->toDateString();
$time = fn ($at): ?string => $at === null ? null : Carbon::parse($at, 'UTC')->setTimezone($zone)->format('m-d H:i');
$has = fn (string $table): bool => Schema::hasTable($table);
$notAdmin = fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin');

$out = ['zone' => $zone, 'since' => $since->copy()->setTimezone($zone)->toDateTimeString(), 'days' => []];
$bump = function (string $date, string $key, int $by = 1) use (&$out): void {
    $out['days'][$date][$key] = ($out['days'][$date][$key] ?? 0) + $by;
};

// Subscriptions started (Stripe), with where each member came from.
$sources = $has('member_sources');
$query = DB::table('billing_subscriptions as s')
    ->join('users as u', 'u.id', '=', 's.user_id')
    ->where('s.created_at', '>=', $since)
    ->where($notAdmin)
    ->orderBy('s.created_at');
if ($sources) {
    $query->leftJoin('member_sources as m', 'm.user_id', '=', 'u.id');
}
$columns = ['s.created_at as started', 's.stripe_status', 's.stripe_price', 'u.created_at as joined', 'u.stripe_id'];
// A Google ad click the site kept on the account later (mostly at checkout): read for a member nothing was kept for when they joined.
$columns[] = Schema::hasColumn('users', 'ads_click_id') ? DB::raw("case when u.ads_click_id is not null and u.ads_click_id <> '' then 1 else 0 end as ad_click_kept") : DB::raw('0 as ad_click_kept');
foreach (['country_code'] as $column) {
    if (Schema::hasColumn('users', $column)) {
        $columns[] = 'u.'.$column;
    }
}
if ($sources) {
    array_push($columns, 'm.signed_up_in', 'm.channel', 'm.detail', 'm.campaign', 'm.landing_path', 'm.referrer_host',
        'm.first_channel', 'm.first_detail', 'm.first_landing_path', 'm.first_referrer_host');
}
$prices = [];
if ($has('plans')) {
    foreach (DB::table('plans')->get() as $plan) {
        foreach ((array) $plan as $column => $value) {
            if (is_string($value) && str_starts_with($value, 'price_')) {
                $prices[$value] = $plan->slug.' '.(str_contains($column, 'year') || str_contains($column, 'annual') ? 'yearly' : 'monthly');
            }
        }
    }
}
$out['subscriptions'] = [];
foreach ($query->get($columns) as $row) {
    $date = $day($row->started);
    $bump($date, 'subscriptions');
    $out['subscriptions'][] = [
        'started' => $time($row->started),
        'status' => $row->stripe_status,
        'plan' => $prices[$row->stripe_price] ?? null,
        'customer' => $row->stripe_id ? substr((string) $row->stripe_id, -6) : null,
        'country' => $row->country_code ?? null,
        'joined' => $time($row->joined),
        'hours_from_joining' => round(Carbon::parse($row->joined)->diffInMinutes(Carbon::parse($row->started)) / 60, 1),
        'signed_up_in' => $row->signed_up_in ?? null,
        // As the admin's pages read them (SourceReport::place): nothing kept when they joined and a Google ad click kept later is Google Ads.
        'came_from' => ! $sources ? null : (in_array((string) ($row->channel ?? 'unknown'), ['unknown', ''], true) && (int) $row->ad_click_kept === 1
            ? 'google_ads / Google Ads (seen at checkout)'
            : trim(($row->channel ?? '-').' / '.($row->detail ?? '-').($row->campaign ? ' / '.$row->campaign : ''))),
        'landing' => $row->landing_path ?? null,
        'referrer' => $row->referrer_host ?? null,
        'first_visit' => $sources ? trim(($row->first_channel ?? '-').' / '.($row->first_detail ?? '-')) : null,
        'first_landing' => $row->first_landing_path ?? null,
    ];
}

// InstaPay / Vodafone Cash.
if ($has('manual_payment_requests')) {
    $out['manual_payments'] = [];
    $rows = DB::table('manual_payment_requests as r')
        ->leftJoin('plans as p', 'p.id', '=', 'r.plan_id')
        ->where(fn ($q) => $q->where('r.created_at', '>=', $since)->orWhere('r.reviewed_at', '>=', $since))
        ->orderBy('r.created_at')
        ->get(['r.created_at', 'r.submitted_at', 'r.reviewed_at', 'r.status', 'r.payment_method', 'r.billing_cycle', 'r.expected_amount_minor', 'r.currency', 'r.country_code', 'p.slug']);
    foreach ($rows as $row) {
        if ($row->status === 'approved' && $row->reviewed_at !== null) {
            $bump($day($row->reviewed_at), 'manual_approved');
        }
        $out['manual_payments'][] = [
            'asked' => $time($row->created_at), 'sent_proof' => $time($row->submitted_at), 'reviewed' => $time($row->reviewed_at),
            'status' => $row->status, 'method' => $row->payment_method, 'plan' => $row->slug.' '.$row->billing_cycle,
            'amount' => round($row->expected_amount_minor / 100, 2).' '.$row->currency, 'country' => $row->country_code,
        ];
    }
}

// Sign-ups per day, by where they came from.
$signups = DB::table('users as u')->where('u.created_at', '>=', $since)->where($notAdmin);
if ($sources) {
    $signups->leftJoin('member_sources as m', 'm.user_id', '=', 'u.id');
}
foreach ($signups->get($sources ? ['u.created_at', 'm.channel', 'm.signed_up_in'] : ['u.created_at']) as $row) {
    $date = $day($row->created_at);
    $bump($date, 'signups');
    if ($sources) {
        $bump($date, 'signups_from_'.($row->channel ?? 'not_recorded'));
        if (($row->signed_up_in ?? 'web') !== 'web') {
            $bump($date, 'signups_in_'.$row->signed_up_in);
        }
    }
}

// Newsletters sent.
if ($has('newsletters')) {
    $out['newsletters'] = DB::table('newsletters')->where('sent_at', '>=', $since->copy()->subDays(3))->orderBy('sent_at')
        ->get(['name', 'audience', 'sent_at', 'sent_count'])
        ->map(fn ($n) => ['name' => $n->name, 'audience' => $n->audience, 'sent' => $time($n->sent_at), 'count' => $n->sent_count])->all();
}
if ($has('newsletter_deliveries')) {
    foreach (DB::table('newsletter_deliveries')->where('sent_at', '>=', $since)->get(['sent_at']) as $row) {
        $bump($day($row->sent_at), 'emails_sent');
    }
}

// The job's log can be read by anyone: totals only, no line per buyer.
$totals = fn (array $rows, array $keys): array => collect($rows)
    ->map(fn (array $r): array => ['day' => substr((string) reset($r), 0, 5)] + array_intersect_key($r, array_flip($keys)))
    ->groupBy(fn (array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE))
    ->map(fn ($same): array => $same->first() + ['count' => $same->count()])->values()->all();
$out['subscriptions'] = $totals($out['subscriptions'], ['status', 'plan', 'country', 'came_from']);
if (isset($out['manual_payments'])) {
    $out['manual_payments'] = $totals($out['manual_payments'], ['status', 'plan', 'country']);
}

ksort($out['days']);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
