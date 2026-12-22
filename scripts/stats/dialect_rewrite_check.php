<?php

/*
 * Read-only, counts only: is the text the dialect rewrite gives the voice sound?
 *
 * For every member's premium Arabic voices of the last N days (7 at most: the saved copies are
 * kept 7 days), the rewrite's saved copy (VoiceCloningService::speakableText) is looked up and
 * checked for a marker left in it ([[0]]), and for a text that grew. No text, no name, no email.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/dialect_rewrite_check.php
 */

use App\Models\AudioGeneration;
use App\Services\VoiceCloningService;
use App\Support\GeminiVocalTags;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

$days = max(1, min(7, (int) (getenv('STATS_DAYS') ?: 7)));
$instructionFor = new ReflectionMethod(VoiceCloningService::class, 'rewriteInstruction');
$service = app(VoiceCloningService::class);
$instructions = [];
$sum = ['voices_with_a_dialect' => 0, 'saved_copy_found' => 0, 'marker_left_in' => 0, 'members_with_a_marker' => 0, 'unchanged' => 0,
    'words_added_20_percent' => 0, 'marker_by_dialect' => [], 'marker_by_length' => ['under_100' => 0, '100_to_500' => 0, 'over_500' => 0], 'found_by_length' => ['under_100' => 0, '100_to_500' => 0, 'over_500' => 0]];
$members = [];
$words = static fn (string $t): int => count(preg_split('/\s+/u', trim((string) preg_replace('/\[\[\s*\d+\s*\]\]/u', ' ', $t)), -1, PREG_SPLIT_NO_EMPTY) ?: []);

AudioGeneration::query()->select(['id', 'user_id', 'input_text', 'dialect', 'settings_snapshot'])
    ->where('created_at', '>=', Carbon::now()->subDays($days))->where('voice_tier', 'hd')->where('is_dialogue', false)
    ->where('dialect', 'like', 'ar-%')->where('status', 'done')
    ->chunkById(300, function ($rows) use (&$sum, &$members, &$instructions, $instructionFor, $service, $words): void {
        foreach ($rows as $g) {
            $sum['voices_with_a_dialect']++;
            $snapshot = is_array($g->settings_snapshot) ? $g->settings_snapshot : [];
            $text = trim(GeminiVocalTags::normalizeMarkup(trim((string) ($snapshot['spoken_text'] ?? '') ?: (string) $g->input_text)));
            $instructions[$g->dialect] ??= (string) $instructionFor->invoke($service, $g->dialect);
            $keep = array_values((array) ($snapshot['pronounce'] ?? []));
            $kept = rescue(fn () => Cache::get('listen:clone-dialect:v3:'.sha1($instructions[$g->dialect].'|'.$text.($keep !== [] ? '|keep:'.json_encode($keep, JSON_UNESCAPED_UNICODE) : ''))), null, false);
            if (! is_string($kept) || $kept === '') {
                continue;
            }
            $size = mb_strlen($text) < 100 ? 'under_100' : (mb_strlen($text) <= 500 ? '100_to_500' : 'over_500');
            $sum['saved_copy_found']++;
            $sum['found_by_length'][$size]++;
            $sum['unchanged'] += $kept === $text ? 1 : 0;
            $sum['words_added_20_percent'] += $words($kept) > $words($text) * 1.2 + 1 ? 1 : 0;
            if (preg_match('/\[\[\s*\d+\s*\]\]/u', $kept)) {
                $sum['marker_left_in']++;
                $sum['marker_by_length'][$size]++;
                $sum['marker_by_dialect'][$g->dialect] = ($sum['marker_by_dialect'][$g->dialect] ?? 0) + 1;
                $members[(int) $g->user_id] = true;
            }
        }
    });
$sum['members_with_a_marker'] = count($members);
arsort($sum['marker_by_dialect']);

echo json_encode(['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days] + $sum, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
