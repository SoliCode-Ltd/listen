<?php

/*
 * Read-only: what the free demo's voices lead to.
 *
 * For members who joined in the last N days (default 60): how many made a free voice, how many
 * voices each and how long they are, how many came back on another day, how many used up the
 * free allowance, and how many then paid and how soon after their first free voice. And, for
 * members whose first payment fell in the window, how many had made a free voice first.
 * Counts only: never a member's id, name, email or text.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=60 php' < scripts/stats/demo_funnel.php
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

$days = max(1, min(365, (int) (getenv('STATS_DAYS') ?: getenv('DAYS') ?: 60)));
$since = Carbon::now()->subDays($days);
$out = ['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days];

if (! Schema::hasTable('demo_voice_generations') || ! Schema::hasColumn('demo_voice_generations', 'user_id')) {
    echo json_encode($out + ['error' => 'no demo voices by member']), "\n";
    exit(0);
}

$members = DB::table('users')->where('created_at', '>=', $since)
    ->where(fn ($q) => $q->where('is_admin', false)->orWhereNull('is_admin'))->pluck('created_at', 'id');
$out['members_joined'] = $members->count();
$ids = $members->keys()->all() ?: [0];

// Each member's free voices: how many, on how many days, the first one, the least allowance left.
$demo = collect();
foreach (array_chunk($ids, 2000) as $chunk) {
    $demo = $demo->merge(DB::table('demo_voice_generations')->whereIn('user_id', $chunk)
        ->selectRaw('user_id, count(*) as n, count(distinct date(created_at)) as days, min(created_at) as first_at, min(quota_remaining_chars) as least_left, max(quota_limit_chars) as allowance')
        ->groupBy('user_id')->get());
}
$demo = $demo->keyBy('user_id');
$out['made_a_free_voice'] = $demo->count();
$bucket = fn (int $n): string => match (true) { $n === 1 => '1', $n <= 3 => '2-3', $n <= 6 => '4-6', default => '7+' };
$out['free_voices_each'] = $demo->countBy(fn ($r) => $bucket((int) $r->n))->all();
$out['came_back_another_day'] = $demo->filter(fn ($r) => (int) $r->days >= 2)->count();
$out['used_up_the_allowance'] = $demo->filter(fn ($r) => $r->least_left !== null && (int) $r->least_left <= 20)->count();
$out['allowance_chars'] = $demo->countBy(fn ($r) => (string) (int) $r->allowance)->sortDesc()->take(4)->all();

// How long the free voices are.
$lengths = ['up to 10s' => 0, '11-30s' => 0, '31-60s' => 0, 'over 60s' => 0, 'unknown' => 0];
$seconds = [];
foreach (array_chunk($ids, 2000) as $chunk) {
    foreach (DB::table('demo_voice_generations')->whereIn('user_id', $chunk)->pluck('duration_seconds') as $d) {
        if ($d === null) {
            $lengths['unknown']++;

            continue;
        }
        $d = (int) $d;
        $seconds[] = $d;
        $lengths[$d <= 10 ? 'up to 10s' : ($d <= 30 ? '11-30s' : ($d <= 60 ? '31-60s' : 'over 60s'))]++;
    }
}
sort($seconds);
$out['free_voices'] = array_sum($lengths);
$out['free_voice_lengths'] = $lengths;
$out['free_voice_median_seconds'] = $seconds ? $seconds[intdiv(count($seconds), 2)] : null;

// Who paid, and how soon after the first free voice.
$firstPaid = collect();
if (Schema::hasTable('payments')) {
    foreach (array_chunk($ids, 2000) as $chunk) {
        $firstPaid = $firstPaid->merge(DB::table('payments')->whereIn('user_id', $chunk)->whereNotNull('paid_at')
            ->whereRaw('amount_minor > coalesce(refunded_minor, 0)')
            ->selectRaw('user_id, min(paid_at) as first_paid')->groupBy('user_id')->get());
    }
}
$firstPaid = $firstPaid->pluck('first_paid', 'user_id');
$out['paid'] = $firstPaid->count();
$soon = ['before any free voice' => 0, 'within 1 hour' => 0, 'same day (1-24h)' => 0, '1-7 days' => 0, 'after 7 days' => 0];
$paidWithDemo = 0;
foreach ($firstPaid as $userId => $paidAt) {
    $row = $demo->get($userId);
    if (! $row) {
        continue;
    }
    $paidWithDemo++;
    $hours = (Carbon::parse($paidAt)->getTimestamp() - Carbon::parse($row->first_at)->getTimestamp()) / 3600;
    $soon[match (true) { $hours < 0 => 'before any free voice', $hours <= 1 => 'within 1 hour', $hours <= 24 => 'same day (1-24h)', $hours <= 168 => '1-7 days', default => 'after 7 days' }]++;
}
$out['paid_who_made_a_free_voice'] = $paidWithDemo;
$out['paid_with_no_free_voice'] = $firstPaid->count() - $paidWithDemo;
$out['paid_how_soon_after_first_free_voice'] = $soon;
// Paying by how many free voices they had made: does trying more go with buying?
$byVoices = [];
foreach ($demo as $userId => $row) {
    $b = $bucket((int) $row->n);
    $byVoices[$b] ??= ['members' => 0, 'paid' => 0];
    $byVoices[$b]['members']++;
    $byVoices[$b]['paid'] += $firstPaid->has($userId) ? 1 : 0;
}
ksort($byVoices);
$out['paid_by_free_voices_made'] = $byVoices;
$out['paid_among_those_who_used_up_the_allowance'] = $demo->filter(fn ($r) => $r->least_left !== null && (int) $r->least_left <= 20)->keys()->filter(fn ($id) => $firstPaid->has($id))->count();
$out['paid_among_those_who_came_back_another_day'] = $demo->filter(fn ($r) => (int) $r->days >= 2)->keys()->filter(fn ($id) => $firstPaid->has($id))->count();

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
