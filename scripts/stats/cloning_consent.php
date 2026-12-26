<?php

/*
 * Read-only, totals only: how often is a cloned voice's spoken consent sentence refused, and when?
 *
 * For the cloned voices made in the last STATS_DAYS days:
 *
 *   - how they ended (ready, failed and why), by week, by the voice's language, by the language of
 *     the consent sentence, by how the sample came (upload or recording) and by the file types;
 *   - how long the consent recording was, and, read from the recording itself where it is still
 *     kept as a WAV file: how long the speaking in it lasts, how soon it starts, how loud it is.
 *     Numbers of the sound only (seconds and levels): nothing of what is said;
 *   - the failures the site recorded for voice cloning: by kind, with the provider's own short
 *     answer (quoted parts and numbers removed), and how many of those voices ended ready after;
 *   - how many members tried, how many met a refused consent sentence, and how many of them have a
 *     ready voice now.
 *
 * No emails, names, ids or texts of any kind. Admins and the team's test members are left out.
 * Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=60 php' < scripts/stats/cloning_consent.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

ini_set('display_errors', 'stderr');
ini_set('memory_limit', '512M');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
if (! Schema::hasTable('cloned_voices')) {
    echo json_encode(['error' => 'This site keeps no cloned voices.']), "\n";
    exit(0);
}

$days = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 60)));
$since = Carbon::now()->subDays($days - 1)->startOfDay();
$tests = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) config('services.voice_ratings.test_members', '')) ?: [])));
$admins = DB::table('users')->where('is_admin', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();
$leftOut = array_values(array_unique(array_merge($tests, $admins)));

$add = function (array &$into, string ...$keys): void {
    $at = &$into;
    foreach ($keys as $key) {
        $at[$key] ??= [];
        $at = &$at[$key];
    }
    $at = (is_int($at) ? $at : 0) + 1;
};
$sorted = function (array $rows): array {
    ksort($rows);

    return $rows;
};
$ext = fn (?string $path): string => strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)) ?: 'none';
$bucket = function (float $seconds, array $edges): string {
    $from = 0;
    foreach ($edges as $edge) {
        if ($seconds < $edge) {
            return sprintf('%02d to under %02d s', $from, $edge);
        }
        $from = $edge;
    }

    return sprintf('%02d s and more', $from);
};
/** The provider's short answer without anything quoted, numbers or ids: its kind only. */
$plain = function (?string $text): string {
    $text = (string) preg_replace('/"[^"]*"|\'[^\']{3,}\'|`[^`]*`/u', '…', (string) $text);
    $text = (string) preg_replace('/voices\/[\w-]+|[\w-]*\d[\w-]*/u', '#', $text);

    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 460);
};

/**
 * What a WAV recording sounds like in numbers: seconds, how soon speaking starts, how long it
 * lasts, how loud. Null when the file is not plain 16-bit WAV.
 *
 * @return array{seconds: float, lead: float, span: float, tail: float, spoken: float, peak: int, clipped: float, above_room_db: float, pauses: int}|null
 */
$sound = function (string $bytes): ?array {
    if (strlen($bytes) < 1000 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WAVE') {
        return null;
    }
    $at = 12;
    $format = null;
    $data = null;
    while ($at + 8 <= strlen($bytes)) {
        $id = substr($bytes, $at, 4);
        $size = unpack('V', substr($bytes, $at + 4, 4))[1];
        if ($id === 'fmt ') {
            $format = unpack('vkind/vchannels/Vrate/Vbyterate/valign/vbits', substr($bytes, $at + 8, 16));
        } elseif ($id === 'data') {
            $data = substr($bytes, $at + 8, min($size, strlen($bytes) - $at - 8));
            break;
        }
        $at += 8 + $size + ($size % 2);
    }
    if ($format === null || $data === null || $format['bits'] !== 16 || ! in_array($format['kind'], [1, 65534], true) || $format['channels'] < 1 || $format['rate'] < 8000) {
        return null;
    }
    $step = $format['channels'];
    $samples = array_values(unpack('s*', $data));
    $frame = (int) ($format['rate'] * 0.02);
    $levels = [];
    $peak = 0;
    $clipped = 0;
    $count = intdiv(count($samples), $step);
    for ($start = 0; $start + $frame <= $count; $start += $frame) {
        $sum = 0.0;
        for ($i = 0; $i < $frame; $i++) {
            $value = $samples[($start + $i) * $step];
            $sum += $value * $value;
            $loud = abs($value);
            if ($loud > $peak) {
                $peak = $loud;
            }
            if ($loud >= 32000) {
                $clipped++;
            }
        }
        $levels[] = sqrt($sum / $frame);
    }
    if ($levels === []) {
        return null;
    }
    $ordered = $levels;
    sort($ordered);
    $top = $ordered[(int) floor(count($ordered) * 0.95)] ?? 0.0;
    // A frame is speaking when it is clearly above the room: a tenth of the loud frames' level.
    $threshold = max(150.0, $top * 0.1);
    $first = null;
    $last = null;
    $spoken = 0;
    foreach ($levels as $n => $level) {
        if ($level >= $threshold) {
            $first ??= $n;
            $last = $n;
            $spoken++;
        }
    }
    $seconds = $count / $format['rate'];
    // How far the speaking stands above the room: the loud frames against the quietest tenth, in decibels.
    $floor = max(1.0, $ordered[(int) floor(count($ordered) * 0.1)] ?? 1.0);
    $above = round(20 * log10(max(1.0, $top) / $floor), 1);
    if ($first === null) {
        return ['seconds' => $seconds, 'lead' => $seconds, 'span' => 0.0, 'tail' => 0.0, 'spoken' => 0.0, 'peak' => $peak, 'clipped' => 0.0, 'above_room_db' => $above, 'pauses' => 0];
    }
    // Stretches of half a second and more without speaking, between the first word and the last.
    $pauses = 0;
    $quiet = 0;
    for ($n = $first; $n <= $last; $n++) {
        if ($levels[$n] < $threshold) {
            $quiet++;
        } else {
            $pauses += $quiet >= 25 ? 1 : 0;
            $quiet = 0;
        }
    }

    return [
        'seconds' => $seconds,
        'lead' => $first * 0.02,
        'span' => ($last - $first + 1) * 0.02,
        'tail' => max(0.0, $seconds - ($last + 1) * 0.02),
        'spoken' => $spoken * 0.02,
        'peak' => $peak,
        'clipped' => $clipped / max(1, $count),
        'above_room_db' => $above,
        'pauses' => $pauses,
    ];
};
$median = function (array $values): ?float {
    if ($values === []) {
        return null;
    }
    sort($values);

    return round($values[(int) floor((count($values) - 1) / 2)], 2);
};

$voices = DB::table('cloned_voices')
    ->where('created_at', '>=', $since)
    ->when($leftOut !== [], fn ($query) => $query->whereNotIn('user_id', $leftOut))
    ->orderBy('id')
    ->get(['id', 'user_id', 'source_type', 'source_audio_path', 'consent_audio_path', 'source_audio_duration_seconds', 'language_code', 'status', 'metadata', 'created_at', 'deleted_at']);

/** How a voice ended: ready, or failed with its kind. */
$endOf = function (object $voice, array $meta): string {
    if ($voice->status === 'ready') {
        return 'ready';
    }
    if ($voice->status !== 'failed') {
        return 'still_'.$voice->status;
    }
    $code = (string) ($meta['failure_code'] ?? '');

    return match (true) {
        in_array($code, ['consent', 'consent_phrase'], true) => 'failed_consent_sentence',
        in_array($code, ['duration', 'audio'], true) => 'failed_the_sample',
        in_array($code, ['quota', 'key', 'region', 'network', 'server'], true) => 'failed_on_our_side',
        default => 'failed_other',
    };
};

$out = [
    'generated_at_utc' => Carbon::now()->utc()->toDateTimeString(),
    'days' => $days,
    'since_utc' => $since->toDateTimeString(),
    'voices_made' => $voices->count(),
];
$by = ['end' => [], 'week' => [], 'voice_language' => [], 'consent_language' => [], 'consent_in_another_language_than_the_voice' => [], 'sample_came_by' => [],
    'consent_file' => [], 'sample_file' => [], 'consent_seconds_as_the_page_measured' => [], 'sample_seconds' => [], 'a_new_consent_sentence_was_sent' => [], 'removed_by_the_member' => [],
    'failure_code' => [], 'provider_status_of_consent_refusals' => [], 'provider_answer_of_consent_refusals' => [], 'provider_sentence_of_consent_refusals' => [], 'refusal_says' => []];
$heard = [];
$each = [];
$read = 0;
$memberEnds = [];

foreach ($voices as $voice) {
    $meta = json_decode((string) $voice->metadata, true) ?: [];
    $end = $endOf($voice, $meta);
    $body = strtolower((string) ($meta['provider_response'] ?? ''));
    $memberEnds[(int) $voice->user_id][] = $end;
    $add($by['end'], $end);
    $add($by['week'], Carbon::parse($voice->created_at)->startOfWeek()->toDateString(), $end);
    $add($by['voice_language'], (string) $voice->language_code, $end);
    $consentLanguage = (string) ($meta['consent_language'] ?? 'not kept');
    $add($by['consent_language'], $consentLanguage, $end);
    $add($by['consent_in_another_language_than_the_voice'], substr($consentLanguage, 0, 2) !== substr((string) $voice->language_code, 0, 2) ? 'yes' : 'no', $end);
    $add($by['sample_came_by'], (string) $voice->source_type, $end);
    $add($by['consent_file'], $ext($voice->consent_audio_path), $end);
    $add($by['sample_file'], $ext($voice->source_audio_path), $end);
    $add($by['consent_seconds_as_the_page_measured'], $bucket((float) ($meta['consent_duration_seconds'] ?? 0), [4, 6, 8, 10, 15]), $end);
    $add($by['sample_seconds'], $bucket((float) $voice->source_audio_duration_seconds, [10, 15, 20, 31]), $end);
    $add($by['a_new_consent_sentence_was_sent'], isset($meta['consent_replaced_at']) ? 'yes' : 'no', $end);
    $add($by['removed_by_the_member'], $voice->deleted_at !== null ? 'yes' : 'no', $end);
    if ($voice->status === 'failed') {
        $add($by['failure_code'], (string) ($meta['failure_code'] ?? 'none'));
    }
    if ($end === 'failed_consent_sentence') {
        $add($by['provider_status_of_consent_refusals'], (string) ($meta['http_status'] ?? 'none'));
        $add($by['provider_answer_of_consent_refusals'], $plain($meta['provider_error'] ?? ''));
        // The provider's own sentence, where its answer kept one.
        $answer = json_decode((string) ($meta['provider_response'] ?? ''), true);
        $add($by['provider_sentence_of_consent_refusals'], $plain(is_array($answer) ? (string) (data_get($answer, 'error.message') ?? data_get($answer, 'error.status') ?? 'no sentence') : (string) ($meta['provider_response'] ?? '')) ?: 'none');
        $body = strtolower((string) ($meta['provider_response'] ?? ''));
        foreach (['phrase didn' => 'the phrase did not match', 'finish_reason_input_vr' => 'input_vr (the voice check)', 'speaker' => 'speaker', 'language' => 'language',
            'silen' => 'silence', 'noise' => 'noise', 'too short' => 'too short', 'duration' => 'duration', 'error translating server response' => 'wrapped in a server error'] as $needle => $name) {
            if (str_contains($body, $needle)) {
                $add($by['refusal_says'], $name);
            }
        }
        if (trim($body) === '') {
            $add($by['refusal_says'], 'no answer kept');
        }
    }
    // What the provider gave as its reason, in one word, set beside how the recordings came.
    $said = $end !== 'failed_consent_sentence' ? $end : (str_contains($body, 'phrase didn') ? 'refused: the phrase did not match'
        : (str_contains($body, 'voice mismatch') ? 'refused: not the same voice as the sample' : (str_contains($body, 'safety checks') ? 'refused: the sample failed a safety check' : 'refused: no reason kept')));
    $add($by, 'reason_by_how_the_sample_came', (string) $voice->source_type, $said);
    $add($by, 'reason_by_sample_seconds', $bucket((float) $voice->source_audio_duration_seconds, [10, 15, 20, 31]), $said);
    $add($by, 'reason_by_consent_file', $ext($voice->consent_audio_path), $said);
    $add($by, 'reason_by_sentence_language', $consentLanguage, $said);
    $add($by, 'reason_by_new_sentence_sent', isset($meta['consent_replaced_at']) ? 'a new sentence was sent' : 'first sentence', $said);

    // The consent recording itself, in numbers, for the two ends that can be compared.
    if (in_array($end, ['ready', 'failed_consent_sentence'], true) && $read < 500 && filled($voice->consent_audio_path)) {
        try {
            $disk = Storage::disk('local');
            if (! $disk->exists((string) $voice->consent_audio_path)) {
                $add($by, 'consent_recording_read', $end, 'file no longer kept');

                continue;
            }
            if ($disk->size((string) $voice->consent_audio_path) > 12_000_000) {
                $add($by, 'consent_recording_read', $end, 'too large to read');

                continue;
            }
            $numbers = $sound((string) $disk->get((string) $voice->consent_audio_path));
            $read++;
            if ($numbers === null) {
                $add($by, 'consent_recording_read', $end, 'not a plain WAV file');

                continue;
            }
            $add($by, 'consent_recording_read', $end, 'read');
            foreach ($numbers as $name => $value) {
                $heard[$end][$name][] = $value;
            }
            $add($by, 'speaking_lasts', $bucket($numbers['span'], [3, 4, 5, 6, 8, 10]), $end);
            $add($by, 'speaking_starts_after', $numbers['lead'] < 0.1 ? 'under 0.1 s (may be cut at the start)' : ($numbers['lead'] < 0.5 ? '0.1 to 0.5 s' : ($numbers['lead'] < 1.5 ? '0.5 to 1.5 s' : 'over 1.5 s')), $end);
            $add($by, 'recording_ends_after_speaking', $numbers['tail'] < 0.1 ? 'under 0.1 s (may be cut at the end)' : ($numbers['tail'] < 0.5 ? '0.1 to 0.5 s' : 'over 0.5 s'), $end);
            $add($by, 'loudest_point', $numbers['peak'] < 2000 ? 'very quiet (under 6% of full)' : ($numbers['peak'] < 8000 ? 'quiet (6 to 25%)' : ($numbers['peak'] < 32000 ? 'normal' : 'at full (may distort)')), $end);
            $add($by, 'no_speaking_found', $numbers['span'] <= 0.0 ? 'yes' : 'no', $end);
            $add($by, 'speaking_stands_above_the_room_by', $numbers['above_room_db'] < 15 ? 'under 15 dB (noisy room or sound all through)' : ($numbers['above_room_db'] < 30 ? '15 to 30 dB' : 'over 30 dB (quiet room)'), $end);
            // Each recording in numbers, with no id: to see what the refused ones have in common.
            $each[] = ['ended' => $said, 'sample_came_by' => (string) $voice->source_type, 'recording_s' => round($numbers['seconds'], 1), 'starts_after_s' => round($numbers['lead'], 1),
                'speaking_lasts_s' => round($numbers['span'], 1), 'spoken_s' => round($numbers['spoken'], 1), 'pauses' => $numbers['pauses'], 'ends_after_s' => round($numbers['tail'], 1),
                'loudest_pct' => (int) round($numbers['peak'] / 327.67), 'at_full_pct_of_sound' => round($numbers['clipped'] * 100, 2), 'above_room_db' => $numbers['above_room_db']];
        } catch (Throwable $e) {
            $add($by, 'consent_recording_read', $end, 'could not be read');
        }
    }
}
foreach ($by as $name => $rows) {
    $out[$name] = is_array($rows) ? $sorted($rows) : $rows;
}
foreach ($heard as $end => $numbers) {
    $out['consent_recording_medians'][$end] = [
        'recordings' => count($numbers['seconds']),
        'seconds' => $median($numbers['seconds']),
        'speaking_starts_after' => $median($numbers['lead']),
        'speaking_lasts' => $median($numbers['span']),
        'seconds_spoken' => $median($numbers['spoken']),
        'recording_ends_after_speaking' => $median($numbers['tail']),
        'loudest_point_of_32767' => $median($numbers['peak']),
    ];
}

usort($each, fn (array $a, array $b): int => [$a['ended'], $a['recording_s']] <=> [$b['ended'], $b['recording_s']]);
$out['each_consent_recording_read'] = $each;

/* ── Members ───────────────────────────────────────────────────────────────── */

$members = ['tried' => count($memberEnds), 'with_a_ready_voice' => 0, 'with_a_refused_consent_sentence_now' => 0, 'of_them_also_with_a_ready_voice' => 0, 'with_no_ready_voice' => 0, 'voices_each' => []];
foreach ($memberEnds as $ends) {
    $ready = in_array('ready', $ends, true);
    $refused = in_array('failed_consent_sentence', $ends, true);
    $members['with_a_ready_voice'] += $ready ? 1 : 0;
    $members['with_no_ready_voice'] += $ready ? 0 : 1;
    $members['with_a_refused_consent_sentence_now'] += $refused ? 1 : 0;
    $members['of_them_also_with_a_ready_voice'] += $refused && $ready ? 1 : 0;
    $add($members['voices_each'], count($ends) >= 4 ? '4 and more' : (string) count($ends));
}
ksort($members['voices_each']);
$out['members'] = $members;

/* ── The failures the site recorded (each kept with how many times it happened) ─ */

if (Schema::hasTable('generation_errors')) {
    $errors = DB::table('generation_errors')
        ->where('source', 'voice_cloning')
        ->where('last_seen_at', '>=', $since)
        ->when($leftOut !== [], fn ($query) => $query->where(fn ($inner) => $inner->whereNull('user_id')->orWhereNotIn('user_id', $leftOut)))
        ->get(['user_id', 'subject_id', 'message', 'context', 'occurrences', 'last_seen_at']);
    $ends = DB::table('cloned_voices')->whereIn('id', $errors->pluck('subject_id')->filter()->unique()->all() ?: [0])->get(['id', 'status', 'deleted_at'])->keyBy('id');
    $recorded = ['records' => $errors->count(), 'times' => (int) $errors->sum('occurrences'), 'by_kind' => [], 'by_week_last_seen' => [], 'provider_answers' => [],
        'voices_with_a_refused_consent_sentence' => ['voices' => 0, 'members' => 0, 'ended' => [], 'times_refused_each' => []]];
    $consentVoices = [];
    $consentMembers = [];
    foreach ($errors as $error) {
        $context = json_decode((string) $error->context, true) ?: [];
        $code = (string) ($context['failure_code'] ?? 'none');
        $recorded['by_kind'][$code]['records'] = ($recorded['by_kind'][$code]['records'] ?? 0) + 1;
        $recorded['by_kind'][$code]['times'] = ($recorded['by_kind'][$code]['times'] ?? 0) + (int) $error->occurrences;
        $week = Carbon::parse($error->last_seen_at)->startOfWeek()->toDateString();
        $recorded['by_week_last_seen'][$week][$code] = ($recorded['by_week_last_seen'][$week][$code] ?? 0) + (int) $error->occurrences;
        $answer = $code.' | '.$plain($error->message);
        $recorded['provider_answers'][$answer] = ($recorded['provider_answers'][$answer] ?? 0) + (int) $error->occurrences;
        if (in_array($code, ['consent', 'consent_phrase'], true) && $error->subject_id) {
            $consentVoices[(int) $error->subject_id] = ($consentVoices[(int) $error->subject_id] ?? 0) + (int) $error->occurrences;
            $consentMembers[(int) $error->user_id] = true;
        }
    }
    foreach ($consentVoices as $id => $times) {
        $voice = $ends->get($id);
        $end = $voice === null ? 'gone' : ($voice->status.($voice->deleted_at !== null ? ', removed by the member' : ''));
        $recorded['voices_with_a_refused_consent_sentence']['ended'][$end] = ($recorded['voices_with_a_refused_consent_sentence']['ended'][$end] ?? 0) + 1;
        $key = $times >= 4 ? '4 and more' : (string) $times;
        $recorded['voices_with_a_refused_consent_sentence']['times_refused_each'][$key] = ($recorded['voices_with_a_refused_consent_sentence']['times_refused_each'][$key] ?? 0) + 1;
    }
    $recorded['voices_with_a_refused_consent_sentence']['voices'] = count($consentVoices);
    $recorded['voices_with_a_refused_consent_sentence']['members'] = count($consentMembers);
    ksort($recorded['by_week_last_seen']);
    arsort($recorded['provider_answers']);
    $recorded['provider_answers'] = array_slice($recorded['provider_answers'], 0, 25, true);
    $out['failures_recorded'] = $recorded;
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
