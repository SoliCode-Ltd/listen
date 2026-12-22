<?php

/*
 * Read-only: one member's recent voices, and where a word they wrote to support about sits in them.
 *
 * For a support message such as "the word X was read wrong": the member is named by the SHA-256
 * of their lower-cased email (STATS_EMAIL_SHA256), so no address is kept in the repository. For
 * their voices of the last N days: the settings each was made with (voice, dialect, style, speed),
 * what it was charged, whether the automatic readings and "keep my words" applied, and, only for
 * the voices that hold the word (STATS_WORD, matched without its tashkeel), the few words around
 * it, and what the dialect rewrite made of a short text (up to 120 letters), from the saved copy
 * the site keeps for 7 days (read only: nothing is asked again). Never a long text; the email is masked.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_EMAIL_SHA256=<hash> STATS_WORD_HEX=<hex> php' < scripts/stats/member_word_voices.php
 */

use App\Models\AudioGeneration;
use App\Models\User;
use App\Services\VoiceCloningService;
use App\Support\GeminiVocalTags;
use App\Support\Tashkeel\AutoReadings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$hash = strtolower(trim((string) getenv('STATS_EMAIL_SHA256')));
$word = (string) @hex2bin(trim((string) getenv('STATS_WORD_HEX')));
$days = max(1, min(60, (int) (getenv('STATS_DAYS') ?: 7)));
$out = ['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days];
if (! preg_match('/^[0-9a-f]{64}$/', $hash) || $word === '' || ! mb_check_encoding($word, 'UTF-8')) {
    echo json_encode($out + ['error' => 'needs STATS_EMAIL_SHA256 and STATS_WORD_HEX']), "\n";
    exit(0);
}

$user = User::query()->whereRaw('SHA2(LOWER(TRIM(email)), 256) = ?', [$hash])->first();
if (! $user) {
    echo json_encode($out + ['error' => 'no member with that email']), "\n";
    exit(0);
}

$bare = static fn (string $t): string => (string) preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $t);
[$local, $domain] = array_pad(explode('@', (string) $user->email, 2), 2, '');
$out['member'] = [
    'id' => (int) $user->id,
    'email' => mb_substr($local, 0, 2).'***@'.$domain,
    'joined' => (string) $user->created_at,
    'auto_readings_mode' => AutoReadings::mode(),
    'auto_readings_for_member' => AutoReadings::allowsMember((int) $user->id),
    'own_pronunciations' => Schema::hasTable('pronunciations') ? DB::table('pronunciations')->where('user_id', $user->id)->count() : null,
];

$needle = $bare($word);
$letters = preg_split('//u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$marked = '/[^\s\p{P}]*'.implode('[\x{064B}-\x{0652}\x{0670}\x{0640}]*', array_map(static fn (string $c): string => preg_quote($c, '/'), $letters)).'[^\s\p{P}]*/u';

// What the dialect rewrite made of the text, from its saved copy (VoiceCloningService::speakableText):
// the voice reads this, not the text kept with the voice.
$instructionFor = new ReflectionMethod(VoiceCloningService::class, 'rewriteInstruction');
$rewritten = static function (string $text, ?string $dialect, array $keep) use ($instructionFor): ?string {
    if (mb_strlen($text) > 120 || trim((string) $dialect) === '') {
        return null;
    }
    try {
        $text = trim(GeminiVocalTags::normalizeMarkup(trim($text)));
        $instruction = (string) $instructionFor->invoke(app(VoiceCloningService::class), $dialect);
        $kept = Cache::get('listen:clone-dialect:v3:'.sha1($instruction.'|'.$text.($keep !== [] ? '|keep:'.json_encode(array_values($keep), JSON_UNESCAPED_UNICODE) : '')));

        return is_string($kept) ? $kept : '(no saved copy)';
    } catch (Throwable $e) {
        return '('.get_class($e).')';
    }
};
$out['dialect_rewrite_on'] = (bool) config('services.gemini_tts.dialect_rewrite', true);

$voices = [];
foreach (AudioGeneration::query()->where('user_id', $user->id)->where('created_at', '>=', Carbon::now()->subDays($days))->orderByDesc('id')->limit(60)->get() as $g) {
    $text = (string) $g->input_text;
    $plain = $bare($text);
    $snapshot = is_array($g->settings_snapshot) ? $g->settings_snapshot : [];
    $row = [
        'id' => (int) $g->id,
        'at' => (string) $g->created_at,
        'status' => (string) $g->status,
        'voice' => (string) $g->voice_name,
        'tier' => (string) $g->voice_tier,
        'language' => (string) $g->target_language,
        'dialect' => $g->dialect,
        'emotion' => $g->emotion,
        'style' => $g->performance_style,
        'has_style_prompt' => trim((string) $g->style_prompt) !== '',
        'speed' => $g->speed,
        'translate' => (bool) $g->translate,
        'dialogue' => (bool) $g->is_dialogue,
        'model' => $g->tts_model,
        'letters' => mb_strlen($text),
        'has_tashkeel' => $plain !== $text,
        'charged_letters' => $g->billable_chars,
        'seconds' => $g->duration_seconds,
        'keep_words' => $snapshot['keep_words'] ?? null,
        'auto_readings' => $snapshot['auto_readings'] ?? null,
        'error' => $g->error_message ? mb_substr((string) $g->error_message, 0, 120) : null,
    ];
    $at = mb_strpos($plain, $needle);
    if ($at !== false) {
        $row['around_the_word'] = [];
        $from = 0;
        while (($at = mb_strpos($plain, $needle, $from)) !== false && count($row['around_the_word']) < 3) {
            $row['around_the_word'][] = trim(mb_substr($plain, max(0, $at - 45), 45 + mb_strlen($needle) + 45));
            $from = $at + mb_strlen($needle);
        }
        preg_match_all($marked, $text, $found);
        $row['as_written'] = array_values(array_unique($found[0]));
        // What the voice read, when the member's saved words or a dialect spelling changed it.
        $spokenText = (string) ($snapshot['spoken_text'] ?? '');
        $row['voice_read'] = $spokenText === '' ? null : (static function () use ($spokenText, $marked): array {
            preg_match_all($marked, $spokenText, $m);

            return array_values(array_unique($m[0]));
        })();
        $row['saved_words_applied'] = $snapshot['pronounce'] ?? null;
        $row['dialect_spellings'] = $snapshot['dialect_spellings'] ?? null;
        $row['after_dialect_rewrite'] = $rewritten($spokenText !== '' ? $spokenText : $text, $g->dialect, (array) ($snapshot['pronounce'] ?? []));
    }
    $voices[] = $row;
}
$out['voices'] = $voices;

// The free demo's voices (a member's first voices are made there), and a voice named by a piece
// of its file's name (STATS_FILE), whoever made it.
$around = static function (string $text) use ($bare, $needle, $marked): ?array {
    $plain = $bare($text);
    if (mb_strpos($plain, $needle) === false) {
        return null;
    }
    $near = [];
    $from = 0;
    while (($at = mb_strpos($plain, $needle, $from)) !== false && count($near) < 3) {
        $near[] = trim(mb_substr($plain, max(0, $at - 45), 45 + mb_strlen($needle) + 45));
        $from = $at + mb_strlen($needle);
    }
    preg_match_all($marked, $text, $found);

    return ['around_the_word' => $near, 'as_written' => array_values(array_unique($found[0]))];
};
$file = (string) preg_replace('/[^A-Za-z0-9_]/', '', (string) getenv('STATS_FILE'));
$demo = [];
if (Schema::hasTable('demo_voice_generations')) {
    $rows = DB::table('demo_voice_generations')
        ->where(function ($q) use ($user, $file): void {
            $q->where('user_id', $user->id);
            if (strlen($file) >= 8) {
                $q->orWhere('audio_path', 'like', '%'.$file.'%');
            }
        })
        ->where('created_at', '>=', Carbon::now()->subDays($days))->orderByDesc('id')->limit(40)->get();
    foreach ($rows as $g) {
        $input = (string) $g->input_text;
        $speech = (string) ($g->speech_text ?? '');
        $demo[] = [
            'id' => (int) $g->id,
            'at' => (string) $g->created_at,
            'same_member' => (int) ($g->user_id ?? 0) === (int) $user->id,
            'is_the_file' => strlen($file) >= 8 && str_contains((string) $g->audio_path, $file),
            'voice' => (string) $g->voice_name,
            'tier' => (string) $g->voice_tier,
            'language' => (string) $g->target_language,
            'dialect' => $g->dialect,
            'emotion' => $g->emotion,
            'style' => $g->performance_style,
            'has_style_prompt' => trim((string) $g->style_prompt) !== '',
            'speed' => $g->speed,
            'translate' => (bool) $g->translate,
            'model' => $g->tts_model,
            'letters' => mb_strlen($input),
            'has_tashkeel' => $bare($input) !== $input,
            'speech_text_differs' => $speech !== '' && $speech !== $input,
            'charged_letters' => $g->billable_chars,
            'left_after' => $g->quota_remaining_chars,
            'of' => $g->quota_limit_chars,
            'seconds' => $g->duration_seconds,
            'in_what_they_wrote' => $around($input),
            'in_what_was_sent_to_the_voice' => $speech !== '' ? $around($speech) : null,
            'metadata_keys' => array_keys((array) json_decode((string) ($g->metadata ?? ''), true)),
        ];
    }
}
$out['demo_voices'] = $demo;
if (strlen($file) >= 8) {
    $out['studio_voice_with_that_file'] = AudioGeneration::query()->where('audio_path', 'like', '%'.$file.'%')->limit(3)->get()
        ->map(fn (AudioGeneration $g): array => ['id' => (int) $g->id, 'member' => (int) $g->user_id, 'same_member' => (int) $g->user_id === (int) $user->id, 'at' => (string) $g->created_at, 'voice' => (string) $g->voice_name, 'dialect' => $g->dialect, 'style' => $g->performance_style, 'emotion' => $g->emotion, 'model' => $g->tts_model, 'letters' => mb_strlen((string) $g->input_text), 'seconds' => $g->duration_seconds, 'charged_letters' => $g->billable_chars, 'keep_words' => ($g->settings_snapshot ?? [])['keep_words'] ?? null, 'auto_readings' => ($g->settings_snapshot ?? [])['auto_readings'] ?? null] + ($around((string) $g->input_text) ?? []))->all();
}
$out['voices_with_the_word'] = count(array_filter($voices, static fn (array $v): bool => isset($v['around_the_word'])));

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
