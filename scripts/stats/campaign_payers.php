<?php

/*
 * Read-only: the members who paid in the last STATS_DAYS days and whose visits to the site came
 * from one Google Ads campaign (STATS_CAMPAIGN, the number in the ad link's gad_campaignid).
 *
 * The campaign is looked for wherever the site kept it (MemberSource): the last visit before
 * signing up, the first visit, and the kept visits themselves. For each member: where they signed
 * up, their country, which visit named the campaign and its page, their payments in the period
 * and their subscription now.
 *
 * Members from the UK, the EEA or Switzerland, or whose country was not known, have nothing kept
 * (VisitSources), and nor do members who joined before visits were kept: none of them can show.
 *
 * No emails or names: a Stripe customer only by the last six characters of its id. Nothing is
 * written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_CAMPAIGN=24399334695 STATS_DAYS=30 php' < scripts/stats/campaign_payers.php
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

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$campaign = (string) getenv('STATS_CAMPAIGN');
if (preg_match('/^\d{1,20}$/', $campaign) !== 1) {
    fwrite(STDERR, "STATS_CAMPAIGN must be the campaign's number.\n");
    exit(1);
}

$zone = 'Asia/Riyadh';
$days = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now($zone)->subDays($days)->utc();
$time = fn ($at): ?string => $at === null ? null : Carbon::parse($at, 'UTC')->setTimezone($zone)->format('Y-m-d H:i');

$out = [
    'campaign' => $campaign,
    'zone' => $zone,
    'payments_since' => $since->copy()->setTimezone($zone)->toDateTimeString(),
    'sources_kept_since' => null,
    'members_from_campaign' => 0,
    'payers' => [],
    'totals' => [],
];

if (! Schema::hasTable('member_sources') || ! Schema::hasTable('payments')) {
    $out['error'] = 'member_sources or payments is not there';
    echo json_encode($out, JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$out['sources_kept_since'] = $time(DB::table('member_sources')->min('created_at'));

$like = '%'.$campaign.'%';
$sources = DB::table('member_sources as m')
    ->join('users as u', 'u.id', '=', 'm.user_id')
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
    ->where(fn ($q) => $q->where('m.campaign', 'like', $like)
        ->orWhere('m.first_campaign', 'like', $like)
        ->orWhere('m.visits', 'like', $like))
    ->get(['m.*', 'u.created_at as joined', 'u.stripe_id', Schema::hasColumn('users', 'country_code') ? 'u.country_code' : DB::raw('null as country_code')]);

$out['members_from_campaign'] = $sources->count();

$payments = DB::table('payments')
    ->whereIn('user_id', $sources->pluck('user_id')->all() ?: [0])
    ->where('paid_at', '>=', $since)
    ->orderBy('paid_at')
    ->get(['user_id', 'paid_at', 'method', 'card_country', 'amount_minor', 'refunded_minor', 'currency', 'description'])
    ->groupBy('user_id');

$subscriptions = Schema::hasTable('billing_subscriptions')
    ? DB::table('billing_subscriptions')->whereIn('user_id', $payments->keys()->all() ?: [0])->orderBy('created_at')->get(['user_id', 'stripe_status', 'ends_at', 'created_at'])->groupBy('user_id')
    : collect();

foreach ($sources as $row) {
    $paid = $payments->get($row->user_id);
    if ($paid === null) {
        continue;
    }

    $visits = json_decode((string) ($row->visits ?? ''), true);
    $named = [];
    foreach (['last visit before signing up' => $row->campaign, 'first visit' => $row->first_campaign] as $which => $value) {
        if (is_string($value) && str_contains($value, $campaign)) {
            $named[] = $which;
        }
    }
    if ($named === [] && is_string($row->visits) && str_contains($row->visits, $campaign)) {
        $named[] = 'another kept visit';
    }

    $list = [];
    foreach ($paid as $payment) {
        $net = (int) $payment->amount_minor - (int) $payment->refunded_minor;
        $currency = strtoupper((string) ($payment->currency ?: 'USD'));
        $out['totals'][$currency] = ($out['totals'][$currency] ?? 0) + $net;
        $list[] = [
            'paid' => $time($payment->paid_at),
            'amount' => round($net / 100, 2).' '.$currency,
            'method' => $payment->method,
            'card_country' => $payment->card_country,
            'what' => $payment->description,
        ];
    }

    $latest = $subscriptions->get($row->user_id)?->last();
    $out['payers'][] = [
        'customer' => $row->stripe_id ? substr((string) $row->stripe_id, -6) : null,
        'country' => $row->country_code,
        'joined' => $time($row->joined),
        'signed_up_in' => $row->signed_up_in,
        'campaign_seen_in' => $named,
        'last_visit' => trim(($row->channel ?? '-').' / '.($row->campaign ?? '-').' / '.($row->landing_path ?? '-')),
        'first_visit' => trim(($row->first_channel ?? '-').' / '.($row->first_campaign ?? '-').' / '.($row->first_landing_path ?? '-')),
        'payments' => $list,
        'subscription_now' => $latest === null ? null : $latest->stripe_status.($latest->ends_at ? ', ends '.$time($latest->ends_at) : ''),
    ];
}

foreach ($out['totals'] as $currency => $minor) {
    $out['totals'][$currency] = round($minor / 100, 2);
}
$out['payers_count'] = count($out['payers']);

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
