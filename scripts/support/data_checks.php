<?php
// One-off, read-only, counts only: different paying customers per Cairo day in November and
// December, how many of them bought for the first time, and how many came from Google Ads.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$tz = 'Africa/Cairo';
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->all();
$rows = DB::table('payments')->whereNotNull('user_id')->whereColumn('amount_minor', '>', 'refunded_minor')
    ->when($admins, fn ($q) => $q->whereNotIn('user_id', $admins))->orderBy('paid_at')->get(['user_id', 'paid_at', 'amount_minor', 'refunded_minor', 'currency']);
$src = DB::table('member_sources')->whereIn('user_id', $rows->pluck('user_id')->unique())->get(['user_id', 'channel', 'campaign'])->keyBy('user_id');
$seen = []; $days = [];
foreach ($rows as $r) {
    $d = \Carbon\Carbon::parse($r->paid_at, 'UTC')->setTimezone($tz)->format('Y-m-d D');
    $first = ! isset($seen[$r->user_id]);
    $seen[$r->user_id] = true;
    $days[$d]['customers'][$r->user_id] = true;
    if ($first) {
        $days[$d]['first'][$r->user_id] = true;
        $s = $src[$r->user_id] ?? null;
        if ($s && $s->channel === 'google_ads') {
            $days[$d]['ads'][$r->user_id] = true;
            $c = preg_replace('/\D+/', '', (string) $s->campaign);
            $days[$d]['camp'][$c] = ($days[$d]['camp'][$c] ?? 0) + 1;
        }
    }
}
echo "== different paying customers per Cairo day | first-time buyers | first-time buyers from Google Ads (by campaign id) ==\n";
foreach ($days as $d => $v) {
    if ($d < '2026-11-01') continue;
    echo "  {$d}: ".count($v['customers'] ?? []).' | '.count($v['first'] ?? []).' | '.count($v['ads'] ?? []).' '.json_encode($v['camp'] ?? [])."\n";
}
