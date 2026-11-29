<?php

/*
 * One-off, read-only, after the yearly invitation went live: the saved draft's state (never
 * sent) and the app log's errors since the deploy (08:29 UTC), grouped by message, with no
 * member data. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n== newsletter 7 ==\n";
$n = DB::table('newsletters')->where('id', 7)->first();
if ($n) {
    foreach (['name', 'status', 'audience', 'language', 'excluded_emails', 'custom_emails', 'sent_at', 'scheduled_at', 'created_at'] as $k) {
        if (property_exists($n, $k)) {
            echo "  {$k}: ", var_export($n->{$k}, true), "\n";
        }
    }
} else {
    echo "  missing\n";
}
echo 'deliveries for it: ', DB::getSchemaBuilder()->hasTable('newsletter_deliveries') ? DB::table('newsletter_deliveries')->where('newsletter_id', 7)->count() : 'no table', "\n";
echo 'newsletters sending now: ', DB::table('newsletters')->where('status', 'sending')->count(), "\n";

echo "== log errors since 2026-11-29 08:29 UTC ==\n";
$since = '2026-11-29 08:29:00';
$counts = [];
foreach (glob(storage_path('logs/*.log')) as $file) {
    if (filemtime($file) < strtotime($since.' UTC')) {
        continue;
    }
    $fh = fopen($file, 'r');
    while (($line = fgets($fh)) !== false) {
        if (! preg_match('/^\[(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)[^\]]*\]\s+\w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):\s*(.{0,140})/', $line, $m)) {
            continue;
        }
        if (strtotime($m[1].' UTC') < strtotime($since.' UTC')) {
            continue;
        }
        $msg = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/', '<email>', $m[3]);
        $msg = preg_replace('/\d{3,}/', 'N', $msg);
        $key = basename($file).' | '.$m[2].' | '.$msg;
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    fclose($fh);
}
arsort($counts);
foreach ($counts as $k => $c) {
    echo "  {$c}x {$k}\n";
}
if (! $counts) {
    echo "  none\n";
}
