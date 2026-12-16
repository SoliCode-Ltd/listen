<?php

/*
 * Read-only: agents' written replies that carry Arabic letters inside an English reply.
 *
 * For chats of the last N days (default 7): every agent reply, by model and by whether the agent
 * is one of Listen's own; how many are English replies (mostly English letters) that still carry
 * Arabic letters, and how many of those carry the agent's own name. Counts only: never a reply's
 * text, a customer's words, a name or a number.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=7 php' < scripts/stats/agent_name_letters.php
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

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$days = max(1, min(60, (int) (getenv('STATS_DAYS') ?: 7)));
$since = Carbon::now()->subDays($days);
$out = ['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days];
if (! Schema::hasTable('agent_conversations')) {
    echo json_encode($out + ['error' => 'no agent_conversations']), "\n";
    exit(0);
}

$agents = DB::table('agents')->get(['id', 'name', 'settings'])->keyBy('id');
$isHouse = function ($agent): bool {
    $settings = json_decode((string) ($agent->settings ?? ''), true);

    return is_array($settings) && ! empty($settings['house']);
};

$rows = [];
$examples = [];
DB::table('agent_conversations')->where('updated_at', '>=', $since)->whereNotNull('transcript')
    ->orderBy('id')->select(['id', 'agent_id', 'channel', 'transcript'])
    ->chunk(300, function ($chunk) use (&$rows, &$examples, $agents, $isHouse) {
        foreach ($chunk as $c) {
            $turns = json_decode((string) $c->transcript, true);
            if (! is_array($turns)) {
                continue;
            }
            $agent = $agents->get($c->agent_id);
            $name = trim((string) ($agent->name ?? ''));
            $house = $agent ? $isHouse($agent) : false;
            foreach ($turns as $t) {
                if (($t['role'] ?? '') !== 'agent' || ! isset($t['model']) || ! is_string($t['text'] ?? null)) {
                    continue;
                }
                $text = (string) $t['text'];
                $latin = preg_match_all('/[A-Za-z]/u', $text);
                $arabic = preg_match_all('/\p{Arabic}/u', $text);
                $english = $latin > 3 * max(1, $arabic);
                $key = ($house ? 'listen_own' : 'members').' | '.((string) $t['model'] ?: 'unknown').' | '.(string) ($c->channel ?: '?');
                $rows[$key] ??= ['replies' => 0, 'english_replies' => 0, 'english_with_arabic_letters' => 0, 'english_with_name_in_arabic' => 0, 'thinking_aloud' => 0];
                $rows[$key]['replies']++;
                // The model's own deliberation written into the reply ("The customer wrote in English, so I reply...").
                if (preg_match('/\\b(the customer (wrote|writes|is writing) in|so I (will )?(reply|answer|respond) in|I should (reply|answer|respond)|no prior (assistant )?message)\\b/i', $text)) {
                    $rows[$key]['thinking_aloud']++;
                }
                if (! $english) {
                    continue;
                }
                $rows[$key]['english_replies']++;
                if ($arabic > 0) {
                    $rows[$key]['english_with_arabic_letters']++;
                }
                if ($name !== '' && preg_match('/\p{Arabic}/u', $name) && mb_strpos($text, $name) !== false) {
                    $rows[$key]['english_with_name_in_arabic']++;
                    $examples[] = ['conversation' => (int) $c->id, 'at' => (string) ($t['at'] ?? ''), 'model' => (string) $t['model'], 'house' => $house,
                        'fallback' => isset($t['fallback']) ? (is_string($t['fallback']) ? mb_substr($t['fallback'], 0, 60) : 'yes') : null];
                }
            }
        }
    });
ksort($rows);
$out['replies'] = $rows;
$out['english_with_name_in_arabic'] = array_slice($examples, -20);

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
