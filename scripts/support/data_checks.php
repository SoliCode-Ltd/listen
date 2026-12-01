<?php

/*
 * One-off, read-only: which Google ads bring sales. Members whose last source before signing up was
 * Google Ads (member_sources, kept since 20 Nov 2026), by campaign, landing page, and the ad / keyword
 * fields of the link when it carried them (utm_content, utm_term), with how many paid and what they
 * paid (payment ledger, net of refunds). Also the older Google ad clicks the site kept at checkout
 * (users.ads_click_id, Google Ads purchases). Counts and sums only: no member data. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->all();
$paid = Payment::query()->whereNotIn('user_id', $admins ?: [0])
    ->selectRaw('user_id, upper(currency) as cur, count(*) as n, sum(case when amount_minor > refunded_minor then amount_minor - refunded_minor else 0 end) as net')
    ->groupBy('user_id', DB::raw('upper(currency)'))->get()->groupBy('user_id');
$money = function (array $ids) use ($paid): array {
    $payers = 0; $n = 0; $sum = [];
    foreach ($ids as $id) {
        if (! isset($paid[$id])) continue;
        $payers++;
        foreach ($paid[$id] as $r) { $n += $r->n; $sum[$r->cur] = ($sum[$r->cur] ?? 0) + $r->net; }
    }
    return [$payers, $n, implode(' + ', array_map(fn ($c, $m) => $c.' '.number_format($m / 100, 2), array_keys($sum), $sum)) ?: '-'];
};
$line = function (string $label, array $ids) use ($money): void {
    [$payers, $n, $sum] = $money($ids);
    echo '  ', str_pad(mb_substr($label, 0, 70), 72), ' signups ', str_pad((string) count($ids), 4), ' paid ', str_pad((string) $payers, 3), ' payments ', str_pad((string) $n, 3), ' money ', $sum, "\n";
};

$all = DB::table('member_sources')->whereNotIn('user_id', $admins ?: [0])->get(['user_id', 'channel', 'detail', 'campaign', 'landing_path', 'visits', 'first_channel', 'first_campaign', 'created_at']);
echo 'member sources kept: ', $all->count(), ' (since ', $all->min('created_at'), ")\n== by channel (last source before signing up) ==\n";
foreach ($all->groupBy('channel') as $ch => $rows) {
    $line($ch, $rows->pluck('user_id')->all());
}
$google = $all->where('channel', 'google_ads');
echo "== Google Ads, by campaign ==\n";
foreach ($google->groupBy(fn ($r) => $r->campaign ?? '(no campaign named)') as $c => $rows) {
    $line($c, $rows->pluck('user_id')->all());
}
echo "== Google Ads, by landing page ==\n";
foreach ($google->groupBy(fn ($r) => $r->landing_path ?? '-') as $p => $rows) {
    $line($p, $rows->pluck('user_id')->all());
}
echo "== Google Ads, by ad / keyword fields in the link (utm_content | utm_term | gad_campaignid) ==\n";
foreach ($google->groupBy(function ($r) {
    $v = json_decode((string) $r->visits, true) ?: [];
    $u = $v['l']['u'] ?? ($v['f']['u'] ?? []);
    return ($u['utm_content'] ?? '-').' | '.($u['utm_term'] ?? '-').' | '.($u['gad_campaignid'] ?? '-');
}) as $k => $rows) {
    $line($k, $rows->pluck('user_id')->all());
}
echo "== Google Ads as the FIRST source (any later last source) ==\n";
$line('first came from Google Ads', $all->where('first_channel', 'google_ads')->pluck('user_id')->all());

echo "== older trace: a Google ad click seen at checkout (users.ads_click_id) ==\n";
if (DB::getSchemaBuilder()->hasColumn('users', 'ads_click_id')) {
    $ids = DB::table('users')->whereNotNull('ads_click_id')->where('ads_click_id', '!=', '')->whereNotIn('id', $admins ?: [0])->pluck('id')->all();
    $line('members with a Google ad click', $ids);
    $byMonth = DB::table('users')->whereNotNull('ads_click_id')->where('ads_click_id', '!=', '')->whereNotIn('id', $admins ?: [0])
        ->selectRaw('substr(ads_click_at, 1, 7) as ym, count(*) as n')->groupBy('ym')->orderBy('ym')->pluck('n', 'ym');
    echo '  clicks by month: ', json_encode($byMonth), "\n";
}
if (DB::getSchemaBuilder()->hasTable('ads_purchases')) {
    $rows = DB::table('ads_purchases')->selectRaw('source, upper(currency) as cur, count(*) as n, sum(value_minor) as v')->groupBy('source', DB::raw('upper(currency)'))->get();
    foreach ($rows as $r) echo "  ads purchases sent to {$r->source}: {$r->n}, {$r->cur} ".number_format($r->v / 100, 2)."\n";
}
if (DB::getSchemaBuilder()->hasColumn('billing_trials', 'gclid')) {
    echo '  trials with a Google ad click: ', DB::table('billing_trials')->whereNotNull('gclid')->where('gclid', '!=', '')->count(), "\n";
}
