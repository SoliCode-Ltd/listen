<?php

/*
 * Read-only: does the studio's starting dialect decide what members get?
 *
 * The studio opens with a dialect already chosen (App\Support\TtsStudioConfig::defaultDialect:
 * Egyptian unless the site setting says otherwise), and a script is rewritten into the chosen
 * dialect before it is spoken unless "Keep my words exactly" is on. This prints the site's
 * starting choices, then, for the Arabic studio voices of the last days, which dialect and voice
 * they were made in beside the country their member is in, and one line for each voice a member
 * rated down saying how it was made.
 *
 * Counts, codes and yes/no only. Never a member's text, instruction, note, name or email.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/dialect_defaults.php
 */

use App\Models\SiteSetting;
use App\Support\ArabicDialects;
use App\Support\TtsStudioConfig;
use App\Support\VoiceRatingStats;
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

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$daysBack = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now()->subDays($daysBack - 1)->startOfDay();
$staff = VoiceRatingStats::staffIds() ?: [0];

$setting = fn (string $key) => rescue(fn () => SiteSetting::get($key), null, false);
$out = [
    'generated_at' => Carbon::now()->toIso8601String(),
    'since' => $since->toDateString(),
    'starting_choices' => [
        'dialect_setting' => $setting('tts_default_dialect_ar'),
        'dialect_in_effect' => rescue(fn () => TtsStudioConfig::defaultDialect('ar'), null, false),
        'voice_setting' => $setting('tts_default_voice_ar'),
        'voice_in_effect' => rescue(fn () => TtsStudioConfig::defaultVoiceName('ar'), null, false),
        'style_setting' => $setting('tts_default_performance_style_ar'),
        'emotion_setting' => $setting('tts_default_emotion_ar'),
        'tts_mode' => $setting('tts_mode'),
        'dialect_rewrite_on' => (bool) config('services.gemini_tts.dialect_rewrite', true),
    ],
];

/* Where a member is: the groups the business looks at. */
$place = function (?string $code): string {
    $code = strtoupper((string) $code);

    return match (true) {
        $code === 'SA' => 'saudi',
        in_array($code, ['KW', 'QA', 'AE', 'BH', 'OM'], true) => 'gulf',
        $code === 'EG' => 'egypt',
        $code === 'IQ' => 'iraq',
        in_array($code, ['LB', 'SY', 'JO', 'PS'], true) => 'levant',
        in_array($code, ['MA', 'DZ', 'TN', 'LY', 'MR'], true) => 'maghreb',
        $code === '' => 'unknown',
        default => 'elsewhere',
    };
};
/* A system voice's own id (never a member's name for their own voice). */
$voice = fn (?string $name): string => preg_match('/^(ar|en)-[A-Za-z0-9-]+$/', (string) $name) === 1 ? (string) $name : ((string) $name === '' ? 'none' : 'own or other');
$kind = function (?string $dialect): string {
    $d = strtoupper(trim((string) $dialect));

    return match (true) {
        $d === '' => 'auto',
        $d === 'AR-EG' => 'egyptian_cairene',
        str_starts_with($d, 'AR-EG') => 'egyptian_other',
        str_starts_with($d, 'AR-XA') => 'fusha',
        default => 'other_dialect',
    };
};

/* Arabic studio voices of the period, premium, made on the site or the apps (no developer key). */
$columns = ['g.id', 'g.user_id', 'g.dialect', 'g.voice_name', 'g.voice_tier', 'g.settings_snapshot', 'g.performance_style', 'g.emotion', 'u.country_code'];
$rows = DB::table('audio_generations as g')->join('users as u', 'u.id', '=', 'g.user_id')
    ->where('g.status', 'done')->where('g.created_at', '>=', $since)
    ->whereIn('g.target_language', ['ar', 'ar-XA', 'ar-xa'])
    ->whereNotIn('g.user_id', $staff)
    ->when(Schema::hasColumn('audio_generations', 'api_key_id'), fn ($q) => $q->whereNull('g.api_key_id'))
    ->where(fn ($q) => $q->where('g.is_dialogue', false)->orWhereNull('g.is_dialogue'))
    ->get($columns);

$byPlace = [];
$byDialect = [];
$byVoice = [];
$members = [];
$total = 0;
foreach ($rows as $r) {
    $snapshot = json_decode((string) $r->settings_snapshot, true);
    $snapshot = is_array($snapshot) ? $snapshot : [];
    $hd = in_array(strtolower((string) $r->voice_tier), ['hd', 'premium'], true);
    if (! $hd) {
        continue;
    }
    $total++;
    $where = $place($r->country_code);
    $what = $kind($r->dialect);
    $fahad = str_contains((string) $r->voice_name, 'Iapetus');
    $onDefault = is_array($snapshot['on_default'] ?? null) ? $snapshot['on_default'] : [];
    $untouched = $what === 'egyptian_cairene' && $fahad && in_array('performance_style', $onDefault, true) && in_array('emotion', $onDefault, true);
    $byPlace[$where] ??= ['voices' => 0, 'members' => [], 'auto' => 0, 'egyptian_cairene' => 0, 'egyptian_other' => 0, 'fusha' => 0, 'other_dialect' => 0,
        'voice_fahad' => 0, 'egyptian_cairene_with_fahad' => 0, 'all_starting_choices_untouched' => 0, 'keep_my_words_on' => 0];
    $byPlace[$where]['voices']++;
    $byPlace[$where]['members'][$r->user_id] = true;
    $byPlace[$where][$what]++;
    $byPlace[$where]['voice_fahad'] += $fahad ? 1 : 0;
    $byPlace[$where]['egyptian_cairene_with_fahad'] += ($what === 'egyptian_cairene' && $fahad) ? 1 : 0;
    $byPlace[$where]['all_starting_choices_untouched'] += $untouched ? 1 : 0;
    $byPlace[$where]['keep_my_words_on'] += ($snapshot['keep_words'] ?? false) === true ? 1 : 0;
    $code = trim((string) $r->dialect) === '' ? 'auto' : (string) $r->dialect;
    $byDialect[$code] = ($byDialect[$code] ?? 0) + 1;
    $byVoice[$voice($r->voice_name)] = ($byVoice[$voice($r->voice_name)] ?? 0) + 1;
    $members[$r->user_id] = true;
}
foreach ($byPlace as &$p) {
    $p['members'] = count($p['members']);
}
unset($p);
uasort($byPlace, fn ($a, $b) => $b['voices'] <=> $a['voices']);
arsort($byDialect);
arsort($byVoice);
$out['arabic_premium_studio_voices'] = [
    'voices' => $total,
    'members' => count($members),
    'by_where_the_member_is' => $byPlace,
    'top_dialects' => array_slice($byDialect, 0, 15, true),
    'top_voices' => array_slice($byVoice, 0, 8, true),
];

/* Each voice a member rated down: how it was made. */
$down = [];
if (Schema::hasTable('voice_ratings')) {
    $ratings = DB::table('voice_ratings')->where('rating', 'down')->whereNotIn('user_id', $staff)->orderBy('rated_at')
        ->get(['clip_kind', 'clip_id', 'user_id', 'reason', 'dialect', 'voice_name', 'rated_at']);
    $countries = DB::table('users')->whereIn('id', $ratings->pluck('user_id')->unique()->all() ?: [0])->pluck('country_code', 'id');
    foreach ($ratings as $r) {
        $line = ['clip' => $r->clip_kind.' #'.$r->clip_id, 'reason' => $r->reason ?? 'none', 'member_in' => $place($countries[$r->user_id] ?? null),
            'dialect' => trim((string) $r->dialect) === '' ? 'auto' : $r->dialect, 'voice' => $voice($r->voice_name)];
        if ($r->clip_kind === 'audio') {
            $g = DB::table('audio_generations')->where('id', $r->clip_id)->first(['input_text', 'settings_snapshot', 'performance_style', 'emotion', 'speed', 'style_prompt', 'translate', 'duration_seconds', 'created_at']);
            if ($g) {
                $snapshot = json_decode((string) $g->settings_snapshot, true);
                $snapshot = is_array($snapshot) ? $snapshot : [];
                $line += [
                    'left_on_default' => is_array($snapshot['on_default'] ?? null) ? array_values($snapshot['on_default']) : null,
                    'style' => $g->performance_style, 'emotion' => $g->emotion, 'speed' => (float) $g->speed,
                    'own_instruction' => trim((string) $g->style_prompt) !== '',
                    'keep_my_words' => ($snapshot['keep_words'] ?? false) === true,
                    'translated' => (bool) $g->translate,
                    'text_characters' => mb_strlen((string) $g->input_text),
                    'text_has_everyday_dialect_words' => ArabicDialects::looksColloquial((string) $g->input_text),
                    'seconds' => (int) $g->duration_seconds,
                    'pieces' => (int) ($snapshot['pieces_check']['pieces'] ?? 1),
                    'made' => substr((string) $g->created_at, 0, 16),
                ];
            } else {
                $line['gone'] = true;
            }
        } elseif (Schema::hasTable('demo_voice_generations')) {
            $g = DB::table('demo_voice_generations')->where('id', $r->clip_id)->first();
            if ($g) {
                $meta = json_decode((string) ($g->metadata ?? ''), true);
                $meta = is_array($meta) ? $meta : [];
                $line += [
                    'left_on_default' => is_array($meta['on_default'] ?? null) ? array_values($meta['on_default']) : null,
                    'style' => $g->performance_style ?? null, 'emotion' => $g->emotion ?? null,
                    'keep_my_words' => ($meta['keep_words'] ?? false) === true,
                    'translated' => (bool) ($g->translate ?? false),
                    'text_characters' => mb_strlen((string) ($g->input_text ?? '')),
                    'text_has_everyday_dialect_words' => ArabicDialects::looksColloquial((string) ($g->input_text ?? '')),
                    'made' => substr((string) ($g->created_at ?? ''), 0, 16),
                ];
            } else {
                $line['gone'] = true;
            }
        }
        $down[] = $line;
    }
}
$out['rated_down'] = $down;
$out['note'] = 'The page does not record whether the dialect or the voice was picked or left as it opened; "all_starting_choices_untouched" is Egyptian (Cairene) with the starting voice and both style and emotion left on Default. text_has_everyday_dialect_words is a rough word check and can be wrong either way.';

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
