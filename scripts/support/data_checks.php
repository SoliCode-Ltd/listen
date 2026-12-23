<?php

/*
 * One-off, read-only (23 Dec 2026): replays a sign-up rule on the real sign-ups since
 * 20 November, to choose its number. The rule: an email sign-up whose network block (256
 * neighbouring addresses) already made K email accounts in the last 24 hours that had not
 * confirmed gets no automatic confirmation link (the member presses "send me a link"
 * instead). Counts only; no address is printed. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$users = DB::table('users')->where('created_at', '>=', '2026-11-20')->whereNull('google_id')->whereNull('phone_verified_at')->whereNull('firebase_uid')
    ->where(fn ($w) => $w->whereNull('auth_provider')->orWhere('auth_provider', '!=', 'phone'))
    ->when(Schema::hasColumn('users', 'apple_id'), fn ($x) => $x->whereNull('apple_id'))
    ->orderBy('created_at')->orderBy('id')->get(['id', 'registration_ip', 'created_at', 'email_verified_at', 'stripe_id']);
$block = fn ($ip) => str_contains((string) $ip, ':') ? implode(':', array_slice(explode(':', (string) $ip), 0, 4)) : implode('.', array_slice(explode('.', (string) $ip), 0, 3));
$rows = $users->map(fn ($u) => ['id' => $u->id, 'ip' => (string) $u->registration_ip, 'b' => $block($u->registration_ip), 't' => strtotime((string) $u->created_at), 'v' => $u->email_verified_at ? strtotime((string) $u->email_verified_at) : null, 'day' => substr((string) $u->created_at, 0, 10), 'stripe' => $u->stripe_id !== null])->all();
$attackFrom = strtotime('2026-12-21 00:00:00');
$busy = collect($rows)->filter(fn ($r) => $r['t'] >= $attackFrom)->groupBy('ip')->filter(fn ($g) => $g->count() >= 4)->keys()->flip();
$byBlock = [];
$out = [];
foreach ($rows as $r) {
    $prior = 0; $priorSameIp = 0;
    foreach ($byBlock[$r['b']] ?? [] as $p) {
        if ($p['t'] > $r['t'] - 86400 && ($p['v'] === null || $p['v'] > $r['t'])) { $prior++; if ($p['ip'] === $r['ip']) { $priorSameIp++; } }
    }
    $byBlock[$r['b']][] = $r;
    $group = $r['t'] < $attackFrom ? 'before' : (isset($busy[$r['ip']]) ? 'script' : 'others');
    $out[] = $r + ['prior' => $prior, 'priorIp' => $priorSameIp, 'group' => $group];
}
$c = collect($out);
foreach (['before' => 'before the script (20 Nov to 20 Dec)', 'others' => 'since 21 Dec, not the busy addresses', 'script' => 'since 21 Dec, the busy addresses'] as $g => $title) {
    $s = $c->where('group', $g);
    echo "== {$title}: ", $s->count(), ' sign-ups, ', $s->whereNotNull('v')->count(), " confirmed ==\n";
    foreach ([1, 2, 3] as $k) {
        $held = $s->filter(fn ($r) => $r['prior'] >= $k);
        echo "  K={$k}: link withheld for ", $held->count(), ' (of them later confirmed: ', $held->whereNotNull('v')->count(), '); automatic links sent: ', $s->count() - $held->count(), "\n";
    }
    if ($g === 'script') {
        foreach ([1, 2] as $k) {
            echo "  K={$k}, automatic links sent per day: ", json_encode($s->filter(fn ($r) => $r['prior'] < $k)->groupBy('day')->map->count()), "\n";
        }
        echo '  made with a payment account ready (the pay-link route): ', $s->where('stripe', true)->count(), "\n";
    }
}
