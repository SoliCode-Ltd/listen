<?php
// One-off, read-only, counts only: signups by Cairo day and hour, where they came from, how they
// signed up, and errors in the log around signing up. Prints no member data.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$tz = 'Africa/Cairo';
$now = now()->setTimezone($tz);
$since = $now->copy()->subDays(10)->startOfDay()->setTimezone('UTC');
echo "now: ".$now->toDateTimeString()." Cairo\n";

$users = DB::table('users')->where('created_at', '>=', $since)
    ->select('id', 'created_at', 'google_id', 'apple_id', 'phone_number', 'auth_provider', 'email_verified_at')->get();
$src = DB::table('member_sources')->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');
$hourNow = (int) $now->format('G');
$byDay = []; $sameHours = []; $byChannel = []; $byMethod = []; $byIn = []; $byCampaign = []; $byHour = [];
foreach ($users as $u) {
    $t = \Carbon\Carbon::parse($u->created_at, 'UTC')->setTimezone($tz);
    $d = $t->format('Y-m-d D');
    $byDay[$d] = ($byDay[$d] ?? 0) + 1;
    if ((int) $t->format('G') < $hourNow || ((int) $t->format('G') === $hourNow && (int) $t->format('i') <= (int) $now->format('i'))) $sameHours[$d] = ($sameHours[$d] ?? 0) + 1;
    $s = $src[$u->id] ?? null;
    $ch = $s ? ($s->channel ?: '?') : '(no source row)';
    $byChannel[$d][$ch] = ($byChannel[$d][$ch] ?? 0) + 1;
    $m = $u->apple_id ? 'apple' : ($u->google_id ? 'google' : ($u->phone_number ? 'phone' : 'email'));
    $byMethod[$d][$m] = ($byMethod[$d][$m] ?? 0) + 1;
    $in = $s ? ($s->signed_up_in ?: '?') : '?';
    $byIn[$d][$in] = ($byIn[$d][$in] ?? 0) + 1;
    if ($s && $s->channel === 'paid' || ($s && str_contains((string) $s->channel, 'ad'))) { $c = mb_substr((string) $s->campaign, 0, 40); $byCampaign[$d][$c] = ($byCampaign[$d][$c] ?? 0) + 1; }
    if ($t->greaterThanOrEqualTo($now->copy()->subHours(60))) { $h = $t->format('m-d H:00'); $byHour[$h] = ($byHour[$h] ?? 0) + 1; }
}
ksort($byDay);
echo "\n== signups per Cairo day (full day | up to ".$now->format('H:i')." that day) ==\n";
foreach ($byDay as $d => $n) echo "  {$d}: {$n} | ".($sameHours[$d] ?? 0)."\n";
echo "\n== by channel ==\n";
foreach ($byDay as $d => $n) { arsort($byChannel[$d]); echo "  {$d}: ".json_encode($byChannel[$d])."\n"; }
echo "\n== by sign-up method ==\n";
foreach ($byDay as $d => $n) { arsort($byMethod[$d]); echo "  {$d}: ".json_encode($byMethod[$d])."\n"; }
echo "\n== web or app ==\n";
foreach ($byDay as $d => $n) { echo "  {$d}: ".json_encode($byIn[$d])."\n"; }
echo "\n== paid campaign (when channel is ads) ==\n";
foreach ($byDay as $d => $n) { if (isset($byCampaign[$d])) { arsort($byCampaign[$d]); echo "  {$d}: ".json_encode($byCampaign[$d], JSON_UNESCAPED_UNICODE)."\n"; } }
echo "\n== last 60 hours, per hour (Cairo) ==\n";
ksort($byHour); foreach ($byHour as $h => $n) echo "  {$h} ".str_repeat('#', $n)." {$n}\n";
echo "\n== channel values seen ==\n".json_encode(DB::table('member_sources')->where('created_at', '>=', $since)->selectRaw('channel, count(*) c')->groupBy('channel')->pluck('c', 'channel'))."\n";

// Errors in the log in the last 48 hours: counts per hour, and the most common messages (emails masked).
echo "\n== log errors, last 48h ==\n";
$files = glob(storage_path('logs/laravel*.log')) ?: [];
$cut = now()->subHours(48);
$perHour = []; $msgs = [];
foreach ($files as $f) {
    if (filemtime($f) < $cut->getTimestamp()) continue;
    $h = fopen($f, 'r');
    while (($line = fgets($h)) !== false) {
        if (! preg_match('/^\[(\d{4}-\d\d-\d\d \d\d):\d\d:\d\d\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.{0,160})/', $line, $m)) continue;
        if (\Carbon\Carbon::parse($m[1].':00') < $cut) continue;
        $perHour[$m[1]] = ($perHour[$m[1]] ?? 0) + 1;
        $msg = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', '<email>', $m[3]);
        $msg = preg_replace('/\d{3,}/', 'N', $msg);
        $msgs[$msg] = ($msgs[$msg] ?? 0) + 1;
    }
    fclose($h);
}
ksort($perHour); foreach ($perHour as $hh => $n) echo "  {$hh} UTC: {$n}\n";
arsort($msgs); foreach (array_slice($msgs, 0, 15, true) as $msg => $n) echo "  {$n} x {$msg}\n";
