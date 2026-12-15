<?php

/*
 * One-off, read-only (15 Dec 2026): which Google ad and keyword bring sales since 1 Dec 2026.
 * Members who signed up on or after 2026-12-01 and whose last source before signing up was
 * Google Ads (member_sources), grouped by campaign, keyword (utm_term), ad (utm_content) and
 * landing page, each with sign-ups, payers, payments and money net of refunds. Also, per
 * campaign, what members from it (signed up any day) paid since 1 Dec. Counts and sums only:
 * no member data. Writes nothing.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/data_checks.php
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
$since = '2026-12-01 00:00:00';
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "   sign-ups from: {$since}\n";
$names = ['23667570885' => 'Gulf', '24399334695' => 'Rest of world', '24404492078' => 'Europe/US'];
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->all() ?: [0];

$netSql = 'sum(case when amount_minor > refunded_minor then amount_minor - refunded_minor else 0 end)';
$paidAll = DB::table('payments')->whereNotIn('user_id', $admins)
    ->selectRaw("user_id, upper(currency) as cur, count(*) as n, {$netSql} as net")
    ->groupBy('user_id', DB::raw('upper(currency)'))->get()->groupBy('user_id');
$paidDec = DB::table('payments')->whereNotIn('user_id', $admins)->where('paid_at', '>=', $since)
    ->selectRaw("user_id, upper(currency) as cur, count(*) as n, {$netSql} as net")
    ->groupBy('user_id', DB::raw('upper(currency)'))->get()->groupBy('user_id');

$money = function (array $ids, $paid): array {
    $payers = 0; $n = 0; $sum = [];
    foreach ($ids as $id) {
        if (! isset($paid[$id])) continue;
        $payers++;
        foreach ($paid[$id] as $r) { $n += $r->n; $sum[$r->cur] = ($sum[$r->cur] ?? 0) + $r->net; }
    }
    ksort($sum);
    return [$payers, $n, implode(' + ', array_map(fn ($c, $m) => $c.' '.number_format($m / 100, 2), array_keys($sum), $sum)) ?: '-'];
};
$line = function (string $label, array $ids, $paid = null) use ($money, $paidAll): void {
    [$payers, $n, $sum] = $money($ids, $paid ?? $paidAll);
    echo '  ', str_pad(mb_substr($label, 0, 70), 72), ' signups ', str_pad((string) count($ids), 5), ' paid ', str_pad((string) $payers, 3), ' payments ', str_pad((string) $n, 3), ' money ', $sum, "\n";
};

$rows = DB::table('member_sources')->join('users', 'users.id', '=', 'member_sources.user_id')
    ->whereNotIn('member_sources.user_id', $admins)
    ->get(['member_sources.user_id', 'member_sources.channel', 'member_sources.campaign', 'member_sources.landing_path', 'member_sources.visits', 'users.created_at as joined']);
$field = function ($r, string $key): string {
    $v = json_decode((string) $r->visits, true) ?: [];
    $u = $v['l']['u'] ?? ($v['f']['u'] ?? []);
    $x = trim((string) ($u[$key] ?? ''));
    return $x === '' ? '-' : mb_strtolower(urldecode($x));
};
$campaignOf = function ($r) use ($field, $names): string {
    $id = $field($r, 'gad_campaignid');
    $id = $id !== '-' ? $id : (string) ($r->campaign ?? '');
    return ($names[$id] ?? 'other').' ('.($id !== '' ? $id : 'no id').')';
};

$recent = $rows->filter(fn ($r) => (string) $r->joined >= $since);
echo 'sign-ups since 1 Dec with a kept source: ', $recent->count(), "\n== by channel (last source before signing up) ==\n";
foreach ($recent->groupBy('channel')->sortKeys() as $ch => $g) {
    $line((string) $ch, $g->pluck('user_id')->all());
}

$google = $recent->where('channel', 'google_ads');
$sections = [
    'by campaign' => $campaignOf,
    'by keyword (utm_term)' => fn ($r) => $field($r, 'utm_term'),
    'by ad (utm_content)' => fn ($r) => $field($r, 'utm_content'),
    'by landing page' => fn ($r) => (string) ($r->landing_path ?? '-'),
    'by campaign | keyword' => fn ($r) => $campaignOf($r).' | '.$field($r, 'utm_term'),
];
foreach ($sections as $title => $key) {
    echo "== Google Ads sign-ups since 1 Dec, {$title} (most sign-ups first) ==\n";
    $groups = $google->groupBy($key)->sortByDesc(fn ($g) => $g->count());
    foreach ($groups as $k => $g) {
        $line((string) $k, $g->pluck('user_id')->all());
    }
}

echo "== per campaign: money paid since 1 Dec by members from it, whatever day they signed up ==\n";
foreach ($rows->where('channel', 'google_ads')->groupBy($campaignOf)->sortKeys() as $k => $g) {
    $line((string) $k, $g->pluck('user_id')->all(), $paidDec);
}
echo "== all members, money paid since 1 Dec (for scale) ==\n";
[$payers, $n, $sum] = $money(array_keys($paidDec->all()), $paidDec);
echo "  payers {$payers} payments {$n} money {$sum}\n";
