<?php

/*
 * Read-only: where the sign-ups that came from Google Ads are, by campaign and country,
 * and how many of them went on to make a voice. It shows which countries a campaign's
 * sign-ups really come from before its targeting is changed.
 *
 * Prints one JSON document of counts. Never a member's id, name or email.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/ad_signups_by_country.php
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

$daysBack = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now()->subDays($daysBack - 1)->startOfDay();

if (! Schema::hasTable('member_sources')) {
    echo json_encode(['error' => 'no member_sources table']), "\n";
    exit(0);
}

$rows = DB::table('users as u')
    ->join('member_sources as m', 'm.user_id', '=', 'u.id')
    ->where('u.created_at', '>=', $since)
    ->where('m.channel', 'google_ads')
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
    ->get(['u.id', 'u.created_at', 'u.country_code', 'm.campaign']);

$made = DB::table('audio_generations')->where('status', 'done')->whereIn('user_id', $rows->pluck('id')->all() ?: [0])
    ->distinct()->pluck('user_id')->flip();

// A free member's voices are the free demo's (demo_voice_generations), kept apart from the studio's.
$demo = Schema::hasTable('demo_voice_generations') && Schema::hasColumn('demo_voice_generations', 'user_id')
    ? DB::table('demo_voice_generations')->whereIn('user_id', $rows->pluck('id')->all() ?: [0])
        ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->get()->pluck('n', 'user_id')
    : collect();

$out = [];
foreach ($rows as $r) {
    $campaign = trim((string) ($r->campaign ?? '')) ?: 'not recorded';
    $country = strtoupper((string) ($r->country_code ?? '')) ?: '??';
    $day = substr((string) $r->created_at, 0, 10);
    // Each day on its own from the re-split of the campaigns (14 Dec, late); the days before it together.
    $period = $day >= '2026-12-15' ? $day : ($day >= '2026-12-12' ? '12_to_14_dec' : 'before_12_dec');
    $out[$campaign][$period][$country] ??= ['signups' => 0, 'made_a_voice' => 0, 'made_a_free_voice' => 0, 'free_voices' => 0];
    if (isset($demo[$r->id])) {
        $out[$campaign][$period][$country]['made_a_free_voice']++;
        $out[$campaign][$period][$country]['free_voices'] += (int) $demo[$r->id];
    }
    $out[$campaign][$period][$country]['signups']++;
    if (isset($made[$r->id])) {
        $out[$campaign][$period][$country]['made_a_voice']++;
    }
}
foreach ($out as &$periods) {
    foreach ($periods as &$countries) {
        uasort($countries, fn ($a, $b) => $b['signups'] <=> $a['signups']);
    }
}
unset($periods, $countries);

echo json_encode(['generated_at' => Carbon::now()->toIso8601String(), 'since' => $since->toDateString(), 'signups' => $rows->count(), 'by_campaign' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
