<?php

/*
 * Read-only: what the site's own records say the speech providers cost, month by month, to set
 * beside Google's bills. The admin dashboard's figures (App\Services\Analytics\ApiUsageStats:
 * members', admin and demo voices, Gemini and Google Cloud apart), then the costs kept on other
 * tables: voice agent calls and chats, speech to text, and video dubs where a cost is recorded.
 * Amounts and counts only. Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_MONTHS=12 php' < scripts/stats/api_costs.php
 */

use App\Services\Analytics\ApiUsageStats;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

$driver = DB::connection()->getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$months = max(1, min(36, (int) (getenv('STATS_MONTHS') ?: 12)));
$now = Carbon::now();
$since = $now->copy()->subMonths($months - 1)->startOfMonth();

$usage = (new ApiUsageStats($driver, $now, $since))->build();
$out = [
    'generated_at' => $now->toIso8601String(),
    'since' => $since->toDateString(),
    'voices_monthly' => $usage['monthly'],
    'voices_all_time' => $usage['totals_all_time'],
    'voices_by_model' => $usage['by_model_period'],
    'other' => [],
];

// Costs kept on other tables, by the month the work started (UTC).
$byMonth = function (string $table, string $at, string $cost, ?callable $scope = null) use ($since): ?array {
    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $cost) || ! Schema::hasColumn($table, $at)) {
        return null;
    }
    $rows = [];
    $query = DB::table($table)->where($at, '>=', $since)->whereNotNull($at);
    if ($scope) {
        $scope($query);
    }
    foreach ($query->orderBy($at)->cursor([$at, $cost]) as $row) {
        $month = Carbon::parse($row->{$at}, 'UTC')->format('Y-m');
        $rows[$month]['n'] = ($rows[$month]['n'] ?? 0) + 1;
        $rows[$month]['cost_usd'] = round(($rows[$month]['cost_usd'] ?? 0) + (float) $row->{$cost}, 4);
    }

    return $rows;
};

$chat = ['chat', 'chat_link'];
$out['other']['agent_calls'] = $byMonth('agent_conversations', 'started_at', 'cost_usd', fn ($q) => $q->whereNotIn('channel', $chat));
$out['other']['agent_chats'] = $byMonth('agent_conversations', 'started_at', 'cost_usd', fn ($q) => $q->whereIn('channel', $chat));
$out['other']['speech_to_text'] = $byMonth('transcriptions', 'created_at', 'cost_usd');
$out['other']['video_dubs'] = $byMonth('video_dubs', 'created_at', 'cost_usd');

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
