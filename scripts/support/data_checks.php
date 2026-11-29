<?php

/*
 * One-off, read-only: how often a speech request failed to reach the speech engine at all
 * (a connection or timeout error) in the saved generation errors and the app logs, by day,
 * next to how many audios were made. Counts only: no member data. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n== generation errors, last 30 days ==\n";
$cols = DB::getSchemaBuilder()->getColumnListing('generation_errors');
$msg = in_array('error_message', $cols, true) ? 'error_message' : (in_array('message', $cols, true) ? 'message' : (in_array('error', $cols, true) ? 'error' : null));
$when = in_array('last_seen_at', $cols, true) ? 'last_seen_at' : 'created_at';
echo '  columns: ', implode(',', $cols), "\n";
if ($msg) {
    $rows = DB::table('generation_errors')->where($when, '>=', now()->subDays(30))->get([$msg, $when]);
    $kinds = [];
    foreach ($rows as $r) {
        $m = (string) $r->{$msg};
        $kind = preg_match('/cURL error (\d+)/', $m, $mm) ? 'cURL error '.$mm[1].(str_contains($m, 'SSL connection timeout') ? ' (SSL connection timeout)' : '') : mb_substr(preg_replace('/\d{3,}/', 'N', $m), 0, 70);
        $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
    }
    arsort($kinds);
    echo '  total rows: ', count($rows), "\n";
    foreach (array_slice($kinds, 0, 15, true) as $k => $c) {
        echo "  {$c}x {$k}\n";
    }
}
echo "== app logs: 'Gemini TTS API call failed' by day and kind ==\n";
$by = [];
foreach (glob(storage_path('logs/*.log')) as $file) {
    $fh = fopen($file, 'r');
    while (($line = fgets($fh)) !== false) {
        if (! str_contains($line, 'Gemini TTS API call failed') || ! preg_match('/^\[(\d{4}-\d\d-\d\d)/', $line, $d)) {
            continue;
        }
        $kind = preg_match('/cURL error (\d+): ([A-Za-z ]{0,40})/', $line, $mm) ? 'cURL '.$mm[1].' '.trim($mm[2]) : 'other';
        $by[$d[1]][$kind] = ($by[$d[1]][$kind] ?? 0) + 1;
    }
    fclose($fh);
}
ksort($by);
foreach (array_slice($by, -14, null, true) as $day => $kinds) {
    $made = DB::table('audio_generations')->whereDate('created_at', $day)->count();
    echo "  {$day}: ", json_encode($kinds), "  (audios made that day: {$made})\n";
}
if (! $by) {
    echo "  none in the logs kept on the server\n";
}
echo 'log files kept: ', count(glob(storage_path('logs/*.log'))), "\n";
