<?php

/*
 * Read-only: why members' voices failed on a server, and who would be owed an apology.
 *
 * Every voice marked "failed" keeps the sentence its member was shown. This sorts the
 * failed voices of the last days by that sentence (which kind of failure it was: ours,
 * the text's, a translation), and counts the members who failed twice within a day on a
 * failure of ours and made no voice afterwards: the members an apology email is for.
 *
 * Prints one JSON document of counts and kinds. Never a member's id, name, email or
 * text, and never an error's own words. On MySQL the session is switched to READ ONLY
 * before any query runs.
 *
 *   php scripts/stats/failed_voices.php
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/failed_voices.php
 */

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

/* The sentence a failed voice keeps, to its kind. */
$kinds = [
    'ui.backend.dashboard_voice_generation_failed_try_again' => 'ours_try_again',
    'ui.backend.premium_voices_busy' => 'ours_busy',
    'ui.backend.premium_voices_our_limit' => 'ours_limit',
    'ui.backend.cloned_voices_our_limit' => 'ours_limit_cloned',
    'ui.backend.designed_voices_our_limit' => 'ours_limit_designed',
    'ui.backend.generation_stuck_refunded' => 'ours_took_too_long',
    'ui.backend.premium_text_refused' => 'text_not_read_by_premium',
    'ui.backend.generation_content_refused' => 'text_refused_by_listen',
    'ui.backend.translation_failed' => 'translation_failed',
    'ui.backend.cloned_voice_daily_limit' => 'ours_limit_cloned',
];
$sentences = [
    'Voice generation took too long and was stopped. No credits were charged; please try again.' => 'ours_took_too_long',
    'Voice generation could not be started. Please try again.' => 'ours_try_again',
    'Voice generation failed. Please try again.' => 'ours_try_again',
];
foreach ($kinds as $key => $kind) {
    foreach (['en', 'ar'] as $locale) {
        $sentences[trim((string) trans($key, [], $locale))] = $kind;
    }
}
$kindOf = function (?string $message) use ($sentences): string {
    $message = trim((string) $message);

    return $message === '' ? 'no_sentence_kept' : ($sentences[$message] ?? 'another_sentence');
};
$isOurs = fn (string $kind): bool => str_starts_with($kind, 'ours_');
$classOf = fn (?string $class): string => $class ? (string) substr((string) strrchr('\\'.$class, '\\'), 1) : 'none';
/** A refusal of the text, read from the stored error; only the answer is used. */
$refusal = fn (?string $class, ?string $message): bool => preg_match('/TextRefused|ContentRefused|TranslationFailed/', (string) $class) === 1
    || preg_match('/blocked the prompt|refused the text|INVALID_ARGUMENT|HTTP 400\b/i', (string) $message) === 1;

$out = [
    'generated_at_utc' => Carbon::now()->utc()->toDateTimeString(),
    'days' => $daysBack,
    'since' => $since->toDateTimeString(),
];

/* ── 1. Failed voices by the sentence they keep ────────────────────────────── */

$failed = DB::table('audio_generations')
    ->where('status', 'failed')
    ->where('created_at', '>=', $since)
    ->orderBy('id')
    ->get(['id', 'user_id', 'api_key_id', 'voice_tier', 'voice_name', 'error_message', 'created_at', 'updated_at']);

$errorRows = Schema::hasTable('generation_errors')
    ? DB::table('generation_errors')
        ->where('subject_type', 'audio_generation')
        ->whereIn('subject_id', $failed->pluck('id')->all() ?: [0])
        ->get(['subject_id', 'exception_class', 'message'])
        ->keyBy('subject_id')
    : collect();

$byKind = [];
$byKindTier = [];
$byKindWho = [];
$tryAgainClasses = [];
$tryAgainLooksLikeText = 0;
$touchedLater = 0;
$voiceKind = fn (?string $name): string => str_starts_with((string) $name, 'cloned_') ? 'cloned' : (str_starts_with((string) $name, 'designed_') ? 'designed' : 'studio');
$byVoiceKind = [];
$memberFailures = [];

foreach ($failed as $row) {
    $kind = $kindOf($row->error_message);
    $who = $row->api_key_id ? 'developer_api_or_ai_app' : 'member';
    $byKind[$kind] = ($byKind[$kind] ?? 0) + 1;
    $byKindTier[$kind][(string) $row->voice_tier] = ($byKindTier[$kind][(string) $row->voice_tier] ?? 0) + 1;
    $byKindWho[$kind][$who] = ($byKindWho[$kind][$who] ?? 0) + 1;
    $byVoiceKind[$voiceKind($row->voice_name)] = ($byVoiceKind[$voiceKind($row->voice_name)] ?? 0) + 1;

    $error = $errorRows->get($row->id);
    $looksLikeText = $error !== null && $refusal($error->exception_class, $error->message);
    if ($kind === 'ours_try_again') {
        $class = $error ? $classOf($error->exception_class) : 'no_error_record';
        $tryAgainClasses[$class] = ($tryAgainClasses[$class] ?? 0) + 1;
        $tryAgainLooksLikeText += $looksLikeText ? 1 : 0;
    }
    // Saved again long after it was made: its "last changed" time is not when it failed.
    if (Carbon::parse($row->updated_at)->diffInMinutes(Carbon::parse($row->created_at), true) > 60) {
        $touchedLater++;
    }

    if ($who === 'member' && $row->user_id && $isOurs($kind) && ! $looksLikeText) {
        $memberFailures[(int) $row->user_id][] = Carbon::parse($row->created_at);
    }
}
ksort($byKind);

$out['failed_voices'] = [
    'total' => $failed->count(),
    'by_kind' => $byKind,
    'by_kind_and_who' => $byKindWho,
    'by_kind_and_tier' => $byKindTier,
    'by_voice' => $byVoiceKind,
    'with_an_error_record' => $errorRows->count(),
    'try_again_kind_by_error_class' => $tryAgainClasses,
    'try_again_kind_that_looks_like_the_text' => $tryAgainLooksLikeText,
    'saved_again_more_than_an_hour_after_they_were_made' => $touchedLater,
];

/* ── 2. Who would be owed an apology ───────────────────────────────────────── */

$episodes = 0;
$members = [];
$noVoiceAfter = 0;
$voiceWithin30Min = 0;
$voiceWithinDay = 0;
$membersEmailed = [];
$failuresInEpisode = [];
$gapSeconds = [];

foreach ($memberFailures as $userId => $times) {
    usort($times, fn (Carbon $a, Carbon $b): int => $a <=> $b);
    $coveredUntil = null;
    $quietUntil = null;
    for ($i = 1; $i < count($times); $i++) {
        $second = $times[$i];
        $first = $times[$i - 1];
        if ($coveredUntil !== null && $first->lessThanOrEqualTo($coveredUntil)) {
            continue;
        }
        if ($first->diffInHours($second, true) > 24) {
            continue;
        }
        // The failures that follow within the half hour belong to the same episode.
        $last = $second;
        $count = 2;
        for ($j = $i + 1; $j < count($times) && $last->diffInMinutes($times[$j], true) <= 30; $j++) {
            $last = $times[$j];
            $count++;
        }
        $coveredUntil = $last;
        $i = $j - 1;

        $episodes++;
        $members[$userId] = true;
        $failuresInEpisode[] = $count;
        $gapSeconds[] = (int) $first->diffInSeconds($second, true);

        $next = DB::table('audio_generations')
            ->where('user_id', $userId)
            ->where('status', 'done')
            ->where('created_at', '>', $last)
            ->where('created_at', '<=', $last->copy()->addDay())
            ->min('created_at');
        $nextDemo = Schema::hasTable('demo_voice_generations')
            ? DB::table('demo_voice_generations')->where('user_id', $userId)->where('created_at', '>', $last)->where('created_at', '<=', $last->copy()->addDay())->min('created_at')
            : null;
        $next = collect([$next, $nextDemo])->filter()->min();

        if ($next === null) {
            $noVoiceAfter++;
        } elseif (Carbon::parse($next)->diffInMinutes($last, true) <= 30) {
            $voiceWithin30Min++;
        } else {
            $voiceWithinDay++;
        }

        // The email: no voice in the half hour after, and not one in the week before.
        $gotVoiceSoon = $next !== null && Carbon::parse($next)->diffInMinutes($last, true) <= 30;
        if (! $gotVoiceSoon && ($quietUntil === null || $last->greaterThan($quietUntil))) {
            $membersEmailed[$userId] = ($membersEmailed[$userId] ?? 0) + 1;
            $quietUntil = $last->copy()->addDays(7);
        }
    }
}
sort($gapSeconds);

$out['apology'] = [
    'what_counts' => 'a member (not a developer key) with two failures of ours within 24 hours',
    'episodes' => $episodes,
    'members' => count($members),
    'failures_in_an_episode_most' => $failuresInEpisode === [] ? 0 : max($failuresInEpisode),
    'seconds_between_the_two_failures_median' => $gapSeconds === [] ? null : $gapSeconds[intdiv(count($gapSeconds), 2)],
    'then_made_a_voice_within_30_minutes' => $voiceWithin30Min,
    'then_made_a_voice_later_that_day' => $voiceWithinDay,
    'then_made_no_voice_for_a_day' => $noVoiceAfter,
    'emails_it_would_have_sent' => array_sum($membersEmailed),
    'members_it_would_have_written_to' => count($membersEmailed),
];

/* ── 3. The free demo ──────────────────────────────────────────────────────── */

if (Schema::hasTable('generation_errors')) {
    $demo = DB::table('generation_errors')
        ->where('source', 'demo')
        ->where('last_seen_at', '>=', $since)
        ->get(['user_id', 'exception_class', 'message', 'occurrences', 'created_at', 'last_seen_at']);

    $demoClasses = [];
    $demoText = 0;
    $demoTwice = [];
    foreach ($demo as $row) {
        $class = $classOf($row->exception_class);
        $demoClasses[$class] = ($demoClasses[$class] ?? 0) + max(1, (int) $row->occurrences);
        if ($refusal($row->exception_class, $row->message)) {
            $demoText += max(1, (int) $row->occurrences);

            continue;
        }
        if ($row->user_id) {
            $day = $row->user_id.'|'.Carbon::parse($row->last_seen_at)->toDateString();
            $demoTwice[$day] = ($demoTwice[$day] ?? 0) + max(1, (int) $row->occurrences);
        }
    }

    $out['free_demo'] = [
        'error_records' => $demo->count(),
        'failures_counting_repeats' => (int) $demo->sum(fn ($row): int => max(1, (int) $row->occurrences)),
        'by_error_class' => $demoClasses,
        'that_look_like_the_text' => $demoText,
        'member_days_with_two_or_more_of_ours' => count(array_filter($demoTwice, fn (int $n): bool => $n >= 2)),
    ];
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
