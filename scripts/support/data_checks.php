<?php
// One-off, read-only, counts only: members who came from search engines or AI assistants, by
// the page they landed on, the engine, and how many later paid. Prints no member data.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$payers = DB::table('payments')->whereNotNull('user_id')->whereColumn('amount_minor', '>', 'refunded_minor')->distinct()->pluck('user_id')->flip();
$rows = DB::table('member_sources')->whereIn('channel', ['search', 'ai'])->get(['user_id', 'channel', 'detail', 'landing_path', 'referrer_host', 'created_at', 'first_channel', 'first_landing_path']);
echo "== since ".DB::table('member_sources')->min('created_at')." ==\n";
echo "total from search: ".$rows->where('channel', 'search')->count().", from AI: ".$rows->where('channel', 'ai')->count()."\n";
$by = fn ($k) => $rows->groupBy($k)->map(fn ($g) => [$g->count(), $g->filter(fn ($r) => isset($payers[$r->user_id]))->count()])->sortByDesc(fn ($v) => $v[0]);
echo "\n== by engine (signups, paid) ==\n";
foreach ($by('detail')->take(15) as $k => $v) echo "  {$k}: {$v[0]}, {$v[1]}\n";
echo "\n== by referrer host ==\n";
foreach ($by('referrer_host')->take(15) as $k => $v) echo "  {$k}: {$v[0]}, {$v[1]}\n";
echo "\n== by landing page type (signups, paid) ==\n";
$type = function ($p) {
    $p = preg_replace('#^/(ar|en)(?=/|$)#', '', (string) $p) ?: '/';
    if (preg_match('#^/arabic-dialects/.+#', $p)) return '/arabic-dialects/*';
    if (preg_match('#^/english-accents/.+#', $p)) return '/english-accents/*';
    if (preg_match('#^/(talk|share)/#', $p)) return preg_replace('#^/(talk|share)/.*#', '/$1/*', $p);
    return strtok($p, '?');
};
$t = $rows->groupBy(fn ($r) => $type($r->landing_path))->map(fn ($g) => [$g->count(), $g->filter(fn ($r) => isset($payers[$r->user_id]))->count()])->sortByDesc(fn ($v) => $v[0]);
foreach ($t->take(30) as $k => $v) echo "  {$k}: {$v[0]}, {$v[1]}\n";
echo "\n== language of landing page ==\n";
foreach ($rows->groupBy(fn ($r) => preg_match('#^/(ar|en)#', (string) $r->landing_path, $m) ? $m[1] : 'other')->map->count() as $k => $v) echo "  {$k}: {$v}\n";
echo "\n== which dialect / accent pages (signups) ==\n";
foreach ($rows->filter(fn ($r) => preg_match('#/(arabic-dialects|english-accents)/#', (string) $r->landing_path))->countBy(fn ($r) => preg_replace('#^/(ar|en)#', '', strtok((string) $r->landing_path, '?')))->sortDesc()->take(20) as $k => $v) echo "  {$k}: {$v}\n";
echo "\n== search and AI signups per week ==\n";
foreach ($rows->groupBy(fn ($r) => date('o-\WW', strtotime($r->created_at)))->sortKeys() as $k => $g) echo "  {$k}: search ".$g->where('channel', 'search')->count().', ai '.$g->where('channel', 'ai')->count()."\n";
