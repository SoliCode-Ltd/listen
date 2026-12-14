<?php

/*
 * Read-only: what Google Ads cost each day, by campaign, as the site keeps it
 * (App\Support\Billing\AdSpendFeed: the script inside the Google Ads account sends it),
 * with each day's clicks and impressions. Set beside the sales-days report it shows what
 * a sign-up and a sale from the ads cost.
 *
 * Prints one JSON document of days, campaign names and amounts. Nothing about any member.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/ad_spend_days.php
 */

use App\Models\Expense;
use App\Support\Billing\AdSpendFeed;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

$daysBack = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now()->subDays($daysBack - 1)->startOfDay();

$rows = Expense::query()->where('source', Expense::SOURCE_GOOGLE_ADS)->whereDate('spent_on', '>=', $since->toDateString())
    ->orderBy('spent_on')->get(['spent_on', 'label', 'amount_minor', 'currency', 'meta']);

$days = [];
foreach ($rows as $r) {
    $day = Carbon::parse($r->spent_on)->toDateString();
    $meta = is_array($r->meta) ? $r->meta : [];
    $name = trim(str_replace('Google Ads ·', '', (string) $r->label)) ?: 'Google Ads';
    $days[$day] ??= ['spend' => 0.0, 'clicks' => 0, 'impressions' => 0, 'currency' => (string) $r->currency, 'campaigns' => []];
    $days[$day]['spend'] += $r->amount_minor / 100;
    $days[$day]['clicks'] += (int) ($meta['clicks'] ?? 0);
    $days[$day]['impressions'] += (int) ($meta['impressions'] ?? 0);
    $days[$day]['campaigns'][] = ['campaign' => $name, 'id' => (string) ($meta['campaign_id'] ?? ''), 'spend' => round($r->amount_minor / 100, 2),
        'clicks' => (int) ($meta['clicks'] ?? 0), 'impressions' => (int) ($meta['impressions'] ?? 0), 'conversions' => round((float) ($meta['conversions'] ?? 0), 1)];
}
foreach ($days as &$d) {
    $d['spend'] = round($d['spend'], 2);
}
unset($d);

echo json_encode(['generated_at' => Carbon::now()->toIso8601String(), 'since' => $since->toDateString(), 'last_received' => AdSpendFeed::lastReceived(), 'days' => $days], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
