<?php

/*
 * For the "Server deploy" workflow's dialogue-check mode, on either site: why a dialogue came out
 * with one voice, or with its dialects mixed. Read-only (the database session is READ ONLY where
 * the server allows it).
 *
 * Over the last DAYS days (7 unless given): how many dialogues were made, in how many a speaker's
 * name never started a line (the first voice then reads both), in how many the main voice was the
 * member's own designed or cloned voice (it alone read the script), and each dialogue's shape: its
 * voices, dialects, and for every line only whose it is and how long it is.
 *
 * Counts, ids, voice ids and dialect codes only: never a word of a text, a speaker's name, or
 * anything that tells who the member is.
 *
 *   ssh user@host 'cd ~/public_html && DAYS=7 php' < scripts/support/dialogue_check.php
 */

use App\Models\AudioGeneration;
use App\Models\DesignedVoice;
use App\Services\Tts\GeminiKeyManager;
use App\Support\DialogueSpeakers;
use App\Support\KeepWords;
use App\Support\VoiceTier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(function (Throwable $e): void {
    // The class and the place only: a database error's message can carry values.
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().")\nFAILED\n");
    exit(1);
});

try {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
} catch (Throwable) {
    // Not a server that takes it: the script only reads all the same.
}

$days = max(1, min(90, (int) (getenv('DAYS') ?: 7)));

/** A line's owner: "1".."6", "+" for a line that goes on, or "?" and why a label did not count. */
$owner = function (string $line, array $names): string {
    foreach ($names as $i => $name) {
        if (str_starts_with($line, $name.':')) {
            return (string) ($i + 1);
        }
    }
    $bare = fn (string $s): string => mb_strtolower((string) preg_replace('/[\p{M}\p{Cf}\x{0640}*_"«»“”()\[\]\s]+/u', '', $s));
    if (preg_match('/^(.{1,60}?)\s*([:：׃∶\-–—])/u', $line, $m) !== 1) {
        return '+';
    }
    foreach ($names as $i => $name) {
        if ($bare($m[1]) === $bare($name)) {
            return '?'.($i + 1).($m[2] !== ':' ? 'sign' : (preg_match('/\p{Cf}/u', $m[0]) ? 'hidden' : (preg_match('/\s[:]$/u', $m[0]) ? 'space' : 'spelling')));
        }
    }

    return $m[2] === ':' && mb_strlen($m[1]) <= 30 ? '?other' : '+';
};

$sums = ['dialogues' => 0, 'a speaker never named' => 0, 'a label not recognised' => 0, 'a name inside a line' => 0, 'own voice as the main voice' => 0, 'one voice for both' => 0, 'two dialects' => 0, 'failed' => 0];
$rows = [];
AudioGeneration::query()->where('is_dialogue', true)->where('created_at', '>=', now()->subDays($days))
    ->orderBy('id')->chunkById(100, function ($chunk) use (&$sums, &$rows, $owner): void {
        foreach ($chunk as $g) {
            $sums['dialogues']++;
            $raw = array_values((array) (($g->dialogue_metadata ?? [])['speakers'] ?? []));
            $names = array_map(fn ($s): string => trim((string) data_get($s, 'name')), $raw);
            $speech = DialogueSpeakers::forSpeech($raw, (string) $g->target_language, VoiceTier::normalize((string) $g->voice_tier), $g->tts_provider);
            $lines = array_values(array_filter(array_map('trim', preg_split("/\r\n|\n|\r/", (string) $g->input_text) ?: []), fn (string $l): bool => $l !== ''));
            $shape = [];
            $seen = [];
            $inside = 0;
            foreach ($lines as $line) {
                $who = $owner($line, $names);
                ctype_digit($who) && $seen[$who] = true;
                $shape[] = $who.'/'.mb_strlen($line);
                foreach ($names as $name) {
                    $inside += $name !== '' && mb_strpos($line, $name.':', 1) !== false ? 1 : 0;
                }
            }
            $dialects = array_map(fn (array $s): string => (string) ($s['dialect'] ?? '') ?: 'main', $speech);
            $voices = array_column($speech, 'voice_name');
            $own = DesignedVoice::isKey($g->voice_name) ? 'designed' : (str_starts_with((string) $g->voice_name, 'cloned_') ? 'cloned' : 'stock');
            $sums['a speaker never named'] += count($seen) < count($names) ? 1 : 0;
            $sums['a label not recognised'] += preg_grep('/^\?/', $shape) !== [] ? 1 : 0;
            $sums['a name inside a line'] += $inside > 0 ? 1 : 0;
            $sums['own voice as the main voice'] += $own !== 'stock' ? 1 : 0;
            $sums['one voice for both'] += count(array_unique($voices)) < count($voices) ? 1 : 0;
            $sums['two dialects'] += count(array_unique($dialects)) > 1 ? 1 : 0;
            $sums['failed'] += $g->status === 'failed' ? 1 : 0;
            $rows[] = '  '.$g->id.' member '.($g->user_id ?? '-').' '.$g->created_at?->utc()->format('m-d H:i').' '.$g->status
                .' '.(int) $g->duration_seconds.'s main='.$own.' dialect='.($g->dialect ?: '-').(KeepWords::on($g) ? ' keep' : '').($g->translate ? ' translated' : '').($g->api_key_id ? ' api' : '')
                .' voices='.implode('+', $voices).' own dialects='.implode('+', $dialects).($inside ? ' names inside lines='.$inside : '')
                ."\n      lines ".implode(' ', array_slice($shape, 0, 40)).(count($shape) > 40 ? ' ... '.count($shape) : '');
        }
    });

echo "== How much can be read at once ==\n";
$limits = (array) config('services.gemini_tts');
echo '  keys '.count(app(GeminiKeyManager::class)->getAllKeys()).', a key a minute '.$limits['rpm_limit'].' requests and '.$limits['tpm_limit'].' tokens, a day '.$limits['rpd_limit']
    .'; at once '.$limits['max_parallel_requests'].' a key, '.$limits['max_parallel_total'].' in all; retry budget '.$limits['retry_budget_seconds']."s\n\n";

echo "== Dialogues of the last {$days} day(s) ==\n";
foreach ($sums as $what => $n) {
    echo '  '.str_pad($what, 32).$n."\n";
}
echo "\n== Each one, newest last (line: whose/length; + goes on; ? a label that did not count) ==\n";
echo implode("\n", array_slice($rows, -60))."\n";

echo "\n== Members with a designed voice who made a dialogue in these days ==\n";
$members = AudioGeneration::query()->where('is_dialogue', true)->where('created_at', '>=', now()->subDays($days))->whereNotNull('user_id')->distinct()->pluck('user_id');
foreach (DesignedVoice::query()->saved()->whereIn('user_id', $members)->orderBy('id')->get(['id', 'user_id', 'language', 'gender', 'kept_at']) as $voice) {
    echo '  member '.$voice->user_id.' designed voice '.$voice->id.' '.$voice->language.' '.($voice->gender ?: '-').' kept '.$voice->kept_at?->utc()->format('m-d H:i')."\n";
}
