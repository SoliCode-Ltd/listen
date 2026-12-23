<?php

/*
 * One-off, read-only (23 Dec 2026): figures to set a sign-up limit that stops a script and no
 * real member. How real sign-ups share network addresses, whether the recorded address is the
 * visitor's own (not Cloudflare's), how the script's addresses are spread, and since when.
 * Counts only: no address of a member, no network address. Writes nothing.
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
$cf = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22'];
$inCf = function (?string $ip) use ($cf): bool {
    $l = $ip ? ip2long($ip) : false;
    if ($l === false) { return false; }
    foreach ($cf as $range) { [$net, $bits] = explode('/', $range); if ((($l ^ ip2long($net)) >> (32 - (int) $bits)) === 0) { return true; } }
    return false;
};
$email = fn ($q) => $q->whereNull('google_id')->whereNull('phone_verified_at')->whereNull('firebase_uid')
    ->where(fn ($w) => $w->whereNull('auth_provider')->orWhere('auth_provider', '!=', 'phone'))
    ->when(Schema::hasColumn('users', 'apple_id'), fn ($x) => $x->whereNull('apple_id'));

echo "== Is the recorded address the visitor's own? (all sign-ups since 1 Dec) ==\n";
$all = DB::table('users')->where('created_at', '>=', '2026-12-01')->get(['id', 'registration_ip', 'google_id', 'created_at', 'email_verified_at', 'country_code']);
$g = $all->whereNotNull('google_id');
echo '  Google sign-ups: ', $g->count(), ', distinct addresses ', $g->pluck('registration_ip')->filter()->unique()->count(), ', none recorded ', $g->whereNull('registration_ip')->count(),
    ', IPv6 ', $g->filter(fn ($u) => str_contains((string) $u->registration_ip, ':'))->count(), ', inside Cloudflare ranges ', $g->filter(fn ($u) => $inCf($u->registration_ip))->count(), "\n";
echo '  the busiest addresses among Google sign-ups gave: ', json_encode($g->groupBy('registration_ip')->map->count()->sortDesc()->take(8)->values()), "\n";

$em = $email(DB::table('users')->where('created_at', '>=', '2026-11-20'))->get(['id', 'registration_ip', 'created_at', 'email_verified_at', 'country_code']);
echo '== Email sign-ups since 20 Nov: ', $em->count(), ", IPv6 ", $em->filter(fn ($u) => str_contains((string) $u->registration_ip, ':'))->count(), ', inside Cloudflare ranges ', $em->filter(fn ($u) => $inCf($u->registration_ip))->count(), " ==\n";
$before = $em->filter(fn ($u) => (string) $u->created_at < '2026-12-21');
$perIpDay = $before->groupBy(fn ($u) => $u->registration_ip.'|'.substr((string) $u->created_at, 0, 10))->map->count();
echo '  before the script (20 Nov to 20 Dec), ', $before->count(), ' sign-ups: one address in one day gave 1 sign-up ', $perIpDay->filter(fn ($n) => $n === 1)->count(), ' times, 2: ', $perIpDay->filter(fn ($n) => $n === 2)->count(), ', 3: ', $perIpDay->filter(fn ($n) => $n === 3)->count(), ', 4 or more: ', $perIpDay->filter(fn ($n) => $n >= 4)->count(), ' (', json_encode($perIpDay->filter(fn ($n) => $n >= 4)->values()), ")\n";
$multi = $perIpDay->filter(fn ($n) => $n >= 2)->keys()->map(fn ($k) => explode('|', $k));
$conf = 0; $tot = 0;
foreach ($multi as [$ip, $day]) { $rows = $before->filter(fn ($u) => $u->registration_ip === $ip && substr((string) $u->created_at, 0, 10) === $day); $tot += $rows->count(); $conf += $rows->whereNotNull('email_verified_at')->count(); }
echo '  of those shared-address sign-ups (', $tot, '), confirmed: ', $conf, "\n";
$n24 = fn ($ip) => implode('.', array_slice(explode('.', (string) $ip), 0, 3));
$per24Day = $before->filter(fn ($u) => ! str_contains((string) $u->registration_ip, ':'))->groupBy(fn ($u) => $n24($u->registration_ip).'|'.substr((string) $u->created_at, 0, 10))->map->count();
echo '  same, by address block of 256 in one day: 1: ', $per24Day->filter(fn ($n) => $n === 1)->count(), ', 2: ', $per24Day->filter(fn ($n) => $n === 2)->count(), ', 3: ', $per24Day->filter(fn ($n) => $n === 3)->count(), ', 4+: ', json_encode($per24Day->filter(fn ($n) => $n >= 4)->values()), "\n";

echo "== The script (email sign-ups since 21 Dec) ==\n";
$since = $em->filter(fn ($u) => (string) $u->created_at >= '2026-12-21');
$byIp = $since->groupBy('registration_ip')->map->count()->sortDesc();
$busy = $byIp->filter(fn ($n) => $n >= 4)->keys();
echo '  addresses with 4 or more sign-ups: ', $busy->count(), ' giving ', $byIp->filter(fn ($n) => $n >= 4)->sum(), ' of ', $since->count(), "; counts ", json_encode($byIp->filter(fn ($n) => $n >= 4)->values()), "\n";
echo '  those addresses: inside Cloudflare ranges ', $busy->filter(fn ($ip) => $inCf($ip))->count(), ', IPv6 ', $busy->filter(fn ($ip) => str_contains((string) $ip, ':'))->count(), ', distinct blocks of 256: ', $busy->map($n24)->unique()->count(), ', countries ', json_encode($since->whereIn('registration_ip', $busy)->groupBy('country_code')->map->count()), "\n";
echo '  first two numbers of the busiest blocks: ', json_encode($since->whereIn('registration_ip', $busy)->groupBy(fn ($u) => implode('.', array_slice(explode('.', (string) $u->registration_ip), 0, 2)))->map->count()->sortDesc()), "\n";
echo '  confirmed among them: ', $since->whereIn('registration_ip', $busy)->whereNotNull('email_verified_at')->count(), '; the rest (', $since->whereNotIn('registration_ip', $busy)->count(), ' sign-ups from ', $byIp->filter(fn ($n) => $n < 4)->count(), ' addresses) confirmed: ', $since->whereNotIn('registration_ip', $busy)->whereNotNull('email_verified_at')->count(), "\n";
echo '  the same busy addresses before 21 Dec: ', $before->whereIn('registration_ip', $busy)->count(), ' sign-ups; Google sign-ups from them since 1 Dec: ', $g->whereIn('registration_ip', $busy)->count(), "\n";
$gaps = [];
foreach ($busy as $ip) { $t = $since->where('registration_ip', $ip)->pluck('created_at')->map(fn ($c) => strtotime((string) $c))->sort()->values(); for ($i = 1; $i < $t->count(); $i++) { $gaps[] = $t[$i] - $t[$i - 1]; } }
sort($gaps);
echo '  seconds between one busy address\'s sign-ups: shortest ', json_encode(array_slice($gaps, 0, 12)), ', middle ', $gaps ? $gaps[intdiv(count($gaps), 2)] : '-', "\n";
echo '  busy-address sign-ups per hour today (UTC): ', json_encode($since->whereIn('registration_ip', $busy)->filter(fn ($u) => (string) $u->created_at >= '2026-12-23')->groupBy(fn ($u) => substr((string) $u->created_at, 11, 2))->map->count()->sortKeys()), "\n";
echo '  sign-ups today not from busy addresses: ', $since->whereNotIn('registration_ip', $busy)->filter(fn ($u) => (string) $u->created_at >= '2026-12-23')->count(), "\n";
$ids = $since->whereIn('registration_ip', $busy)->pluck('id');
echo '  did they come back? sign-ins recorded after sign-up: ', Schema::hasColumn('users', 'last_login_at') ? DB::table('users')->whereIn('id', $ids)->whereNotNull('last_login_at')->whereColumn('last_login_at', '>', DB::raw('DATE_ADD(created_at, INTERVAL 5 MINUTE)'))->count() : 'n/a', "\n";
