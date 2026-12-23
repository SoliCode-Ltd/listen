<?php

/*
 * Read-only: what the generation errors look like on a server.
 *
 * Answers three things about a premium voice that failed:
 *   1. The latest errors, one by one: how long each ran before it failed, whether the
 *      same member got a voice in the next ten minutes, and whether other members'
 *      premium voices were being made in the five minutes either side (so: were the
 *      keys working at that moment).
 *   2. The pattern over the last days: errors by kind and by day against all premium
 *      voices made, which hours they fall in, and whether they come in bursts.
 *   3. The keys now: how many there are and how many are set aside (labels only).
 *
 * Prints one JSON document of counts, kinds and times. Never an error's own text, a
 * member's name, email or text, or any part of a key. On MySQL the session is switched
 * to READ ONLY before any query runs.
 *
 *   php scripts/stats/generation_errors.php
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/generation_errors.php
 */

use App\Services\Tts\GeminiKeyManager;
use App\Support\GeminiTtsModel;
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

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$daysBack = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now()->subDays($daysBack - 1)->startOfDay();
$recentCount = 15;

/** The kind of failure, read from the stored error on the server; only the kind is printed. */
$kindOf = function (?string $class, ?string $message): string {
    $class = (string) $class;
    $m = (string) $message;

    return match (true) {
        str_contains($class, 'KeysOut') || stripos($m, 'API key is out') !== false || stripos($m, 'keys exhausted') !== false => 'keys_out',
        str_contains($class, 'TextRefused') => 'text_refused',
        preg_match('/HTTP 503\b/', $m) === 1 || stripos($m, 'high demand') !== false || str_contains($m, 'UNAVAILABLE') => 'provider_overloaded_503',
        preg_match('/HTTP 5\d\d\b/', $m) === 1 => 'provider_server_error_5xx',
        preg_match('/HTTP 429\b/', $m) === 1 || str_contains($m, 'RESOURCE_EXHAUSTED') => 'rate_limit_429',
        stripos($m, 'no audio data') !== false || stripos($m, 'no candidates') !== false || stripos($m, 'no parts') !== false => 'empty_reply',
        str_contains($m, 'MAX_TOKENS') => 'output_limit',
        stripos($m, 'cURL error') !== false || stripos($m, 'timed out') !== false || stripos($m, 'timeout') !== false => 'network_or_timeout',
        stripos($m, 'daily') !== false && stripos($m, 'limit') !== false => 'site_daily_limit',
        default => 'other',
    };
};

$out = [
    'generated_at_utc' => Carbon::now()->utc()->toDateTimeString(),
    'app_timezone' => (string) config('app.timezone'),
    'days' => $daysBack,
    'since' => $since->toDateTimeString(),
    'model' => GeminiTtsModel::resolve(),
    'retry_settings' => [
        'transient_retries' => (int) config('services.gemini_tts.transient_retries'),
        'retry_pause_ms' => (int) config('services.gemini_tts.retry_pause_ms'),
        'retry_budget_seconds' => (int) config('services.gemini_tts.retry_budget_seconds'),
        'timeout_seconds' => (int) config('services.gemini_tts.timeout_seconds'),
    ],
];

if (! Schema::hasTable('generation_errors')) {
    $out['note'] = 'No generation_errors table on this server.';
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$hd = ['hd', 'premium'];
$premium = fn () => DB::table('audio_generations')->whereIn('voice_tier', $hd);

/* ── 1. Errors in the window ───────────────────────────────────────────────── */

$errors = DB::table('generation_errors')
    ->where('created_at', '>=', $since)
    ->orderBy('id')
    ->get(['id', 'source', 'severity', 'user_id', 'subject_type', 'subject_id', 'voice_tier', 'exception_class', 'message', 'context', 'occurrences', 'created_at', 'last_seen_at', 'resolved_at']);

$byKind = [];
$byDay = [];
$bySource = [];
$byHourUtc = array_fill(0, 24, 0);
$transient = ['provider_overloaded_503', 'provider_server_error_5xx', 'empty_reply', 'network_or_timeout'];
$rows = [];

foreach ($errors as $e) {
    $kind = $kindOf($e->exception_class, $e->message);
    $at = Carbon::parse($e->created_at);
    $n = max(1, (int) $e->occurrences);

    $byKind[$kind] = ($byKind[$kind] ?? 0) + $n;
    $bySource[$e->source] = ($bySource[$e->source] ?? 0) + $n;
    $day = $at->toDateString();
    $byDay[$day] ??= ['date' => $day, 'errors' => 0, 'kinds' => []];
    $byDay[$day]['errors'] += $n;
    $byDay[$day]['kinds'][$kind] = ($byDay[$day]['kinds'][$kind] ?? 0) + $n;
    if (in_array($kind, $transient, true)) {
        $byHourUtc[(int) $at->copy()->utc()->format('G')] += $n;
    }

    $rows[] = ['e' => $e, 'kind' => $kind, 'at' => $at];
}

/* Bursts: a passing failure with another member's passing failure within two minutes. */
$passing = array_values(array_filter($rows, fn (array $r): bool => in_array($r['kind'], $transient, true)));
$inBurst = 0;
foreach ($passing as $i => $r) {
    foreach ($passing as $j => $o) {
        if ($i !== $j && $o['e']->user_id !== $r['e']->user_id && abs($o['at']->diffInSeconds($r['at'], false)) <= 120) {
            $inBurst++;
            break;
        }
    }
}

/* What the member did next, for every passing failure of a generation. */
$next = function (object $e, Carbon $at): array {
    if ($e->user_id === null) {
        return ['member_known' => false];
    }
    $later = DB::table('audio_generations')
        ->where('user_id', $e->user_id)
        ->where('created_at', '>', $at)
        ->where('created_at', '<=', $at->copy()->addMinutes(10))
        ->orderBy('created_at')
        ->get(['status', 'created_at']);
    $done = $later->firstWhere('status', 'done');

    return [
        'member_known' => true,
        'tries_in_next_10_min' => $later->count(),
        'got_a_voice_in_next_10_min' => $done !== null,
        'seconds_until_that_voice' => $done ? (int) abs($at->diffInSeconds(Carbon::parse($done->created_at))) : null,
    ];
};

$recovered = 0;
$retried = 0;
$members = [];
foreach ($passing as $r) {
    if ($r['e']->user_id === null) {
        continue;
    }
    $members[$r['e']->user_id] = true;
    $after = $next($r['e'], $r['at']);
    $retried += ($after['tries_in_next_10_min'] ?? 0) > 0 ? 1 : 0;
    $recovered += ! empty($after['got_a_voice_in_next_10_min']) ? 1 : 0;
}

/* ── 2. All premium voices in the window, per day ──────────────────────────── */

$made = [];
$premium()->where('created_at', '>=', $since)
    ->orderBy('id')
    ->select(['id', 'status', 'created_at'])
    ->chunk(5000, function ($chunk) use (&$made): void {
        foreach ($chunk as $g) {
            $day = substr((string) $g->created_at, 0, 10);
            $made[$day] ??= ['done' => 0, 'failed' => 0, 'other' => 0];
            $made[$day][in_array($g->status, ['done', 'failed'], true) ? $g->status : 'other']++;
        }
    });

$totalDone = array_sum(array_column($made, 'done'));
$totalFailed = array_sum(array_column($made, 'failed'));
ksort($byDay);
foreach ($byDay as $day => &$d) {
    $d['premium_done'] = $made[$day]['done'] ?? 0;
    $d['premium_failed'] = $made[$day]['failed'] ?? 0;
}
unset($d);

$passingTotal = array_sum(array_intersect_key($byKind, array_flip($transient)));
arsort($byKind);

$out['window'] = [
    'error_records' => count($rows),
    'errors_counting_repeats' => array_sum($byKind),
    'by_kind' => $byKind,
    'by_source' => $bySource,
    'premium_voices_done' => $totalDone,
    'premium_voices_failed' => $totalFailed,
    'failed_share_percent' => $totalDone + $totalFailed > 0 ? round($totalFailed / ($totalDone + $totalFailed) * 100, 2) : null,
    'passing_failures' => $passingTotal,
    'passing_failures_per_1000_premium_voices' => $totalDone + $totalFailed > 0 ? round($passingTotal / ($totalDone + $totalFailed) * 1000, 2) : null,
    'passing_failure_records' => count($passing),
    'of_those_within_2_min_of_another_members' => $inBurst,
    'members_hit_by_a_passing_failure' => count($members),
    'records_where_the_member_tried_again_in_10_min' => $retried,
    'records_where_the_member_got_a_voice_in_10_min' => $recovered,
    'passing_failures_by_hour_utc' => array_filter($byHourUtc),
    'days_with_errors' => array_values($byDay),
    'busiest_premium_day' => $made === [] ? null : (function () use ($made): array {
        $best = array_key_first($made);
        foreach ($made as $day => $m) {
            if ($m['done'] + $m['failed'] > $made[$best]['done'] + $made[$best]['failed']) {
                $best = $day;
            }
        }

        return ['date' => $best] + $made[$best];
    })(),
];

/* ── 3. The latest errors, one by one ──────────────────────────────────────── */

$out['latest'] = [];
foreach (array_slice(array_reverse($rows), 0, $recentCount) as $r) {
    $e = $r['e'];
    $at = $r['at'];
    $ctx = is_string($e->context) ? (json_decode($e->context, true) ?: []) : [];
    preg_match('/HTTP (\d{3})\b/', (string) $e->message, $http);

    $row = [
        'error_id' => (int) $e->id,
        'at' => $at->toDateTimeString(),
        'kind' => $r['kind'],
        'http_status' => isset($http[1]) ? (int) $http[1] : null,
        'source' => $e->source,
        'severity' => $e->severity,
        'voice_tier' => $e->voice_tier,
        'times_seen' => (int) $e->occurrences,
        'resolved' => $e->resolved_at !== null,
        'job_attempt' => $ctx['attempt'] ?? null,
        'job_max_attempts' => $ctx['max_attempts'] ?? null,
        'chars' => $ctx['chars'] ?? null,
        'is_dialogue' => $ctx['is_dialogue'] ?? null,
    ];

    if ($e->subject_type === 'audio_generation' && $e->subject_id) {
        $g = DB::table('audio_generations')->where('id', $e->subject_id)->first(['id', 'status', 'created_at', 'updated_at']);
        $row['generation_id'] = (int) $e->subject_id;
        if ($g) {
            $started = Carbon::parse($g->created_at);
            $row['generation_status_now'] = $g->status;
            // How long it ran before the error was written: a few seconds means the engine
            // refused at once and there was time to try again; near the retry budget means not.
            $row['seconds_from_start_to_error'] = (int) abs($started->diffInSeconds($at));
        }
        if (Schema::hasTable('tts_logs')) {
            $row['speech_log_rows'] = DB::table('tts_logs')->where('audio_generation_id', $e->subject_id)
                ->get(['status', 'latency_ms'])->map(fn ($l): array => ['status' => $l->status, 'latency_ms' => $l->latency_ms])->all();
        }
    }

    $row['member_next'] = $next($e, $at);

    // Other members' premium voices in the five minutes either side.
    $around = $premium()
        ->where('created_at', '>=', $at->copy()->subMinutes(5))
        ->where('created_at', '<=', $at->copy()->addMinutes(5))
        ->when($e->user_id !== null, fn ($q) => $q->where('user_id', '!=', $e->user_id))
        ->get(['status', 'user_id']);
    $row['other_members_within_5_min'] = [
        'premium_done' => $around->where('status', 'done')->count(),
        'premium_failed' => $around->where('status', 'failed')->count(),
        'members' => $around->pluck('user_id')->unique()->count(),
    ];

    $out['latest'][] = $row;
}

/* ── 4. The keys now (labels and counters; never a key's value) ────────────── */

try {
    $manager = app(GeminiKeyManager::class);
    $model = GeminiTtsModel::resolve();
    $keys = [];
    foreach ($manager->getAllKeys() as $k) {
        $stats = $manager->getKeyStats($k['name']);
        $keys[] = [
            'label' => 'key '.$k['index'],
            'set_aside_now' => $manager->isOutForToday($k['name'], $model),
            'requests_today' => $stats['rpd_used'],
            'requests_this_minute' => $stats['rpm_used'],
        ];
    }
    $out['keys'] = [
        'count' => count($keys),
        'set_aside_now' => count(array_filter($keys, fn (array $k): bool => $k['set_aside_now'])),
        'limits_per_key' => [
            'requests_a_minute' => (int) config('services.gemini_tts.rpm_limit'),
            'requests_a_day' => (int) config('services.gemini_tts.rpd_limit'),
        ],
        'each' => $keys,
    ];
} catch (\Throwable $t) {
    $out['keys'] = ['unreadable' => get_class($t)];
}

/* ── 5. The log: refusals the members never saw (retried and passed) ───────── */

$log = ['files_read' => 0, 'bytes_read' => 0, 'by_day' => []];
$budget = 400 * 1024 * 1024;
$files = glob(storage_path('logs/laravel*.log')) ?: [];
usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
$needles = [
    'retried' => 'Gemini TTS transient failure, retrying',
    'server_error' => 'Gemini TTS API returned a server error',
    'key_rotated' => 'Gemini TTS key hit 429, rotating',
    'premium_failed' => 'Premium voice failed; the request fails',
];
$sinceDay = $since->toDateString();

foreach ($files as $file) {
    if (filemtime($file) < $since->getTimestamp() || $log['bytes_read'] >= $budget) {
        continue;
    }
    $h = @fopen($file, 'rb');
    if (! $h) {
        continue;
    }
    $log['files_read']++;
    while (($line = fgets($h)) !== false) {
        $log['bytes_read'] += strlen($line);
        if ($log['bytes_read'] >= $budget) {
            $log['stopped_at_budget'] = true;
            break;
        }
        if (! str_contains($line, 'Gemini TTS') && ! str_contains($line, 'Premium voice failed')) {
            continue;
        }
        if (preg_match('/^\[(\d{4}-\d{2}-\d{2}) /', $line, $m) !== 1 || $m[1] < $sinceDay) {
            continue;
        }
        foreach ($needles as $name => $needle) {
            if (str_contains($line, $needle)) {
                $log['by_day'][$m[1]] ??= ['date' => $m[1]] + array_fill_keys(array_keys($needles), 0) + ['status' => []];
                $log['by_day'][$m[1]][$name]++;
                if ($name === 'server_error' && preg_match('/"status":(\d{3})/', $line, $s) === 1) {
                    $log['by_day'][$m[1]]['status'][$s[1]] = ($log['by_day'][$m[1]]['status'][$s[1]] ?? 0) + 1;
                }
            }
        }
    }
    fclose($h);
}
ksort($log['by_day']);
$log['by_day'] = array_values($log['by_day']);
$log['totals'] = [];
foreach (array_keys($needles) as $name) {
    $log['totals'][$name] = array_sum(array_column($log['by_day'], $name));
}
$log['megabytes_read'] = round($log['bytes_read'] / 1048576, 1);
unset($log['bytes_read']);
$out['log'] = $log;

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
