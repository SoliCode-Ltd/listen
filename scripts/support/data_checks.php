<?php
// One-off, read-only, no texts or addresses printed: member 11298's generations (API or studio,
// distinct texts by hash, failures), and other members' cancellation reasons and notes.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$id = 11298;
$g = DB::table('audio_generations')->where('user_id', $id)->orderBy('id')->get(['id', 'input_text', 'status', 'voice_name', 'api_key_id', 'duration_seconds', 'created_at']);
echo "== member {$id}: generations ==\n";
echo '  total: '.$g->count().', through the API: '.$g->whereNotNull('api_key_id')->count().', status: '.json_encode($g->countBy('status'))."\n";
echo '  API keys made: '.(Schema::hasTable('api_keys') ? DB::table('api_keys')->where('user_id', $id)->count() : 'n/a')."\n";
$hashes = $g->map(fn ($r) => md5(trim(preg_replace('/\s+/u', ' ', (string) $r->input_text))));
echo '  distinct texts: '.$hashes->unique()->count()."\n";
$counts = $hashes->countBy()->sortDesc()->take(8)->values();
echo '  most repeated text made this many times: '.json_encode($counts)."\n";
$len = $g->map(fn ($r) => mb_strlen((string) $r->input_text));
echo '  text length: min '.$len->min().', median '.$len->sort()->values()[intdiv($len->count(), 2)].', max '.$len->max()."\n";
echo '  voices used: '.json_encode($g->countBy('voice_name')->sortDesc()->take(8))."\n";
echo '  seconds of audio: '.$g->sum('duration_seconds')."\n";
// Consecutive near-identical texts (same first 20 characters): a sign of retrying a take.
$prev = null; $retry = 0;
foreach ($g as $r) { $k = mb_substr(trim((string) $r->input_text), 0, 20); if ($k === $prev) $retry++; $prev = $k; }
echo "  made again right after with the same opening: {$retry}\n";
echo '  downloads: '.(Schema::hasTable('audio_downloads') ? DB::table('audio_downloads')->where('user_id', $id)->count() : 'n/a')."\n";

echo "\n== all cancellations since the dialog asked why (28 Nov) ==\n";
$rows = DB::table('subscription_cancellations')->where('created_at', '>=', '2026-11-28')->orderBy('id')->get();
echo '  count: '.$rows->count().', by reason: '.json_encode($rows->countBy('reason'))."\n";
foreach ($rows as $r) {
    $firstPaid = DB::table('payments')->where('user_id', $r->user_id)->min('paid_at');
    $days = $firstPaid && $r->cancelled_at ? round((strtotime($r->cancelled_at) - strtotime($firstPaid)) / 86400, 1) : '?';
    echo "  #{$r->id} {$r->plan_name} reason={$r->reason} source={$r->source} days_after_first_payment={$days}".($r->resumed_at ? ' (resumed)' : '').' note: '.mb_substr(str_replace("\n", ' / ', (string) $r->note), 0, 200)."\n";
}
echo "\n== one-time pack purchases ever ==\n";
echo '  char_pack_purchases: '.DB::table('char_pack_purchases')->count().', pack plans: '.DB::table('plans')->where('kind', 'pack')->count()."\n";
foreach (DB::table('plans')->where('kind', 'pack')->get(['id', 'slug', 'price_cents', 'monthly_chars', 'pack_days', 'is_active', 'api_access_enabled', 'updated_at']) as $p) echo '  '.json_encode((array) $p)."\n";
