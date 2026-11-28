<?php

/*
 * One-off, read-only, after deploying solicode-ltd/listen#419: the cancellations table is
 * there, and the log since the deploy has no error from the cancel flow. Prints log lines
 * only when they match the cancel flow or are errors, cut short, never secrets.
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
$t = DB::table('subscription_cancellations');
echo 'migration 2026_12_15 recorded: ', DB::table('migrations')->where('migration', '2026_12_15_090000_add_source_and_resumed_to_subscription_cancellations')->exists() ? 'yes' : 'NO', "\n";
echo 'rows by where: ', json_encode((clone $t)->selectRaw('source, count(*) n')->groupBy('source')->pluck('n', 'source')), "\n";
echo 'rows with no Stripe subscription: ', (clone $t)->whereNull('stripe_subscription_id')->count(), "\n";
$counted = fn () => DB::table('subscription_cancellations')->whereNotNull('cancelled_at')->whereNull('resumed_at');
echo 'counted, last 90 days: ', $counted()->where('cancelled_at', '>=', now()->subDays(90))->count(), '; last 30: ', $counted()->where('cancelled_at', '>=', now()->subDays(30))->count(), '; in all: ', $counted()->count(), "\n";
echo 'kept their plan: ', (clone $t)->whereNotNull('resumed_at')->count(), "\n";
echo 'subscriptions counted more than once: ', $counted()->whereNotNull('stripe_subscription_id')->selectRaw('stripe_subscription_id')->groupBy('stripe_subscription_id')->havingRaw('count(*) > 1')->get()->count(), "\n";
echo 'members with a dialog row and an imported row: ', DB::table('subscription_cancellations as a')->join('subscription_cancellations as b', 'a.user_id', '=', 'b.user_id')
    ->where('a.source', 'site')->where('b.source', 'import')->distinct()->count('a.user_id'), "\n";
$log = storage_path('logs/laravel.log');
echo "== log since 2026-11-28 12:56 UTC: errors, and anything from the cancel flow ==\n";
if (! is_file($log)) {
    echo "  no laravel.log\n";
} else {
    $size = filesize($log);
    $fh = fopen($log, 'r');
    fseek($fh, max(0, $size - 3000000));
    $chunk = stream_get_contents($fh);
    fclose($fh);
    $shown = 0; $errors = 0;
    foreach (preg_split('/\r?\n/', (string) $chunk) as $line) {
        if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $line, $m) || $m[1] < '2026-11-28 12:56:00') {
            continue;
        }
        $isError = preg_match('/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', $line);
        $isCancel = preg_match('/SubscriptionCancellation|subscription_cancellations|CancellationEmail|cancellation email|billing\/cancel|cancel Stripe subscription|manage-subscription/i', $line);
        $errors += $isError ? 1 : 0;
        if (($isError || $isCancel) && $shown < 25) {
            $line = preg_replace('/(password|secret|token|key)[^,}]{0,80}/i', '$1=[hidden]', $line);
            echo '  ', mb_substr($line, 0, 260), "\n";
            $shown++;
        }
    }
    echo '  errors since the deploy: ', $errors, "\n";
}
