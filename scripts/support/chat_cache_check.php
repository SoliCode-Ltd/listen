<?php

/*
 * For the "Server deploy" workflow's chat-cache-check mode, on staging only: the written chat's
 * instructions as they were (the date and time near the top) and as they are now (the date and
 * time last), each sent with the same customer messages to the chat model, the way a chat reply
 * asks it (GeminiClient::converse, the chat's tools, words only). Prints, for every reply, what the
 * model read, the part it read from its cache, what it wrote, the seconds, the cost now and from
 * the next price change, and the reply itself; then the totals of each layout. With an
 * ANTHROPIC_API_KEY on the server, the same messages also go to Claude Haiku 5.5 and Claude
 * Sonnet 5.5 (the long part of the instructions in their cache), priced the same way. Text only: no
 * audio is made. Writes nothing: no conversation, contact or credit is recorded, and the sample
 * clinic is never saved.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/chat_cache_check.php
 */

use App\Models\Agent;
use App\Services\Agents\ClaudeChat;
use App\Services\Agents\GeminiClient;
use App\Services\Agents\LiveSession;
use App\Support\Agents\AgentCost;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\DemoAgent;
use App\Support\Agents\HouseAgent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (filter_var(config('listen.live_actions'), FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "chat-cache-check runs on staging only (LISTEN_LIVE_ACTIONS is on here).\n");
    exit(1);
}

// The agents: Listen's own two, as they are on this server, and the demo's Arabic dental clinic.
$agents = [];
foreach (['ar', 'en'] as $locale) {
    $row = HouseAgent::for($locale);
    $agent = $row ? Agent::where('public_id', $row['agent'] ?? '')->first() : null;
    if ($agent) {
        $agents["house-{$locale}"] = $agent;
    } else {
        echo "(no house agent for {$locale} on this server)\n";
    }
}
$read = new ReflectionMethod(DemoAgent::class, 'preset');
$read->setAccessible(true);
$p = $read->invoke(null, 'clinic', 'ar');
$agents['clinic-ar'] = new Agent([
    'user_id' => 0, 'public_id' => 'agt_cachecheck_clinic', 'name' => $p['name'], 'business_name' => $p['business'],
    'business_type' => $p['type'], 'jobs' => $p['jobs'], 'language' => 'ar', 'dialect' => $p['dialect'],
    'live_voice' => $p['voice'], 'first_message' => $p['first'],
    'script' => ['identity' => $p['identity'], 'steps' => $p['steps'], 'never' => [], 'handoff' => ''],
    'knowledge' => $p['facts'], 'choices' => [], 'settings' => [], 'status' => Agent::LIVE, 'max_call_seconds' => 600,
]);

$questions = [
    'house-ar' => ['وش تاريخ اليوم؟ وأي يوم في الأسبوع؟', 'كم أسعار الباقات عندكم؟', 'فيه عرض شغال الحين؟', 'أقدر أجرب مجانًا؟', 'الوكيل يقدر يرد على العملاء في الشات بموقعي؟'],
    'house-en' => ['What is the date today, and what day of the week?', 'How much are your plans?', 'Is there an offer running right now?', 'Can I try it for free?', 'Can the agent answer customers in a chat on my website?'],
    'clinic-ar' => ['وش تاريخ اليوم؟ وأي يوم في الأسبوع؟', 'بكم تنظيف الأسنان؟', 'أبغى أحجز موعد بكرة العصر', 'متى تفتحون؟', 'عندكم خصم؟'],
];

// The instructions as they were before the date moved: "# Today" after the opening lines, and
// the date rule pointing "above". Rebuilt from today's, so nothing else differs.
$before = function (string $now): string {
    $at = strrpos($now, "\n\n# Today\n");
    $old = substr($now, 0, $at);
    // Only the heading and the date line: the language line after them is new (it closes the
    // chat's instructions now), and was not repeated there before.
    $date = substr($now, $at, strpos($now."\n\n", "\n\n", $at + 2) - $at);
    $manner = strpos($old, "\n\n# How you write\n");
    $old = $manner === false ? $old.$date : substr_replace($old, $date, $manner, 0);

    return str_replace('today\'s date (under "# Today", near the end).', 'today\'s date above.', $old);
};

// This server must build the new layout, or "before" and "after" are the same prompt.
$probe = AgentInstructions::build(reset($agents), true, AgentInstructions::SITE);
if (! str_contains($probe, '(under "# Today", near the end)')) {
    fwrite(STDERR, "This server still builds the old layout: deploy the change to it first.\n");
    exit(1);
}

$next = AgentCost::nextChatPriceChange();
$later = $next ? Carbon::parse($next['from'], 'UTC') : null;
$gemini = app(GeminiClient::class);
$totals = [];

// The second model, when this server has its key (services.anthropic): each question as the
// chat sends it to Claude (App\Services\Agents\ClaudeChat::body: the long part of the
// instructions kept in its cache and the date and time after it, the same tools in its own
// form, little or no thinking), here with no tool called; its cost at the prices in
// listen.agents.claude_chat.
$claudeKey = (string) config('services.anthropic.api_key');
$claudeModels = $claudeKey === '' ? [] : ['haiku' => 'claude-haiku-5-5', 'sonnet' => 'claude-sonnet-5-5'];
if ($claudeKey === '') {
    echo "(no ANTHROPIC_API_KEY on this server: the second model is left out)\n";
}
$claude = function (string $model, string $system, string $question, array $tools) use ($claudeKey): ?array {
    $body = ClaudeChat::body($model, $system, [['role' => 'user', 'content' => $question]], $tools, true);
    $response = Http::withHeaders(['x-api-key' => $claudeKey, 'anthropic-version' => (string) config('services.anthropic.version')])
        ->acceptJson()->asJson()->timeout(30)->post((string) config('services.anthropic.url'), $body);
    if (! $response->successful()) {
        echo '  (the second model said '.$response->status().' '.(string) data_get($response->json(), 'error.type', '').')'."\n";

        return null;
    }
    $text = collect((array) $response->json('content'))->where('type', 'text')->pluck('text')->implode('');
    $u = (array) $response->json('usage');
    $hit = (int) ($u['cache_read_input_tokens'] ?? 0);
    $write = (int) ($u['cache_creation_input_tokens'] ?? 0);
    $usage = ['in' => (int) ($u['input_tokens'] ?? 0) + $hit + $write, 'out' => (int) ($u['output_tokens'] ?? 0), 'cached' => $hit, 'written' => $write];

    return [
        'text' => trim($text) !== '' ? trim($text) : '(no words; stopped: '.$response->json('stop_reason').')',
        'usage' => ['in' => $usage['in'], 'out' => $usage['out'], 'thoughts' => 0, 'cached' => $hit, 'write' => $write],
        'cost' => ClaudeChat::cost($usage, $model),
        'model' => $model,
    ];
};

foreach ($agents as $key => $agent) {
    $tools = array_values(array_filter(LiveSession::tools($agent), fn (array $tool): bool => $tool['name'] !== 'end_call'));
    foreach (array_merge(['before', 'after'], array_keys($claudeModels)) as $layout) {
        echo "\n===== {$key}: {$layout} =====\n";
        foreach ($questions[$key] as $i => $question) {
            // A real customer writes again a minute or more later: the clock moves 2 minutes a
            // message, so the time in the instructions changes from one reply to the next.
            // Only while the instructions are built: the rest of the app keeps the real clock.
            Carbon::setTestNow(Carbon::now()->addMinutes(2 * ($i + 1)));
            $now = AgentInstructions::build($agent, true, AgentInstructions::SITE);
            Carbon::setTestNow();
            $system = $layout === 'before' ? $before($now) : $now;
            if ($i === 0) {
                $at = strrpos($system, "\n# Today\n");
                echo '(instructions: '.mb_strlen($system).' characters; "# Today" after character '.mb_strlen(substr($system, 0, (int) $at)).')'."\n";
            }
            $start = microtime(true);
            $r = isset($claudeModels[$layout])
                ? $claude($claudeModels[$layout], $system, $question, $tools)
                : $gemini->converse($system, [['role' => 'user', 'parts' => [['text' => $question]]]], $tools, 25, 600, true);
            $seconds = round(microtime(true) - $start, 1);
            if ($r === null) {
                echo 'Q'.($i + 1)." {$question}\n  no answer in time ({$seconds} s)\n";

                continue;
            }
            $u = $r['usage'];
            $wrote = $u['out'] + $u['thoughts'];
            // The second model's prices do not change on the first model's dated change.
            $cost = $r['cost'] ?? AgentCost::replyCost($u['in'], $wrote, $u['cached']);
            $costLater = isset($r['cost']) ? ($later ? $r['cost'] : null) : ($later ? AgentCost::replyCost($u['in'], $wrote, $u['cached'], $later) : null);
            $t = &$totals[$key][$layout];
            $t['replies'] = ($t['replies'] ?? 0) + 1;
            $t['in'] = ($t['in'] ?? 0) + $u['in'];
            $t['cached'] = ($t['cached'] ?? 0) + $u['cached'];
            $t['cost'] = ($t['cost'] ?? 0) + $cost;
            $t['later'] = ($t['later'] ?? 0) + ($costLater ?? 0);
            $t['seconds'] = ($t['seconds'] ?? 0) + $seconds;
            unset($t);
            printf("Q%d %s\n  read %d tokens, %d from the cache (%d%%), wrote %d, %.1f s, %s, $%.6f now%s\n  A: %s\n",
                $i + 1, $question, $u['in'], $u['cached'], $u['in'] ? round(100 * $u['cached'] / $u['in']) : 0, $wrote, $seconds, $r['model'], $cost,
                $costLater !== null ? sprintf(', $%.6f from %s', $costLater, $next['from']) : '',
                str_replace("\n", ' / ', Str::limit($r['text'], 500)));
            usleep(1_500_000);
        }
    }
}

echo "\n===== Totals (average per reply) =====\n";
foreach ($totals as $key => $layouts) {
    foreach ($layouts as $layout => $t) {
        $n = max(1, $t['replies']);
        printf("%-10s %-6s %d replies: read %d tokens, %d%% from the cache, $%.6f now%s, %.1f s\n",
            $key, $layout, $t['replies'], intdiv($t['in'], $n), $t['in'] ? round(100 * $t['cached'] / $t['in']) : 0, $t['cost'] / $n,
            $later ? sprintf(', $%.6f from %s', $t['later'] / $n, $next['from']) : '', $t['seconds'] / $n);
    }
}

// The same instructions, tools and messages, for a second model asked from elsewhere (the Claude
// leg run from the session when this server has no key): base64 JSON in lines of 3,000 characters.
$dump = [];
foreach ($agents as $key => $agent) {
    $dump[$key] = [
        'system' => AgentInstructions::build($agent, true, AgentInstructions::SITE),
        'tools' => array_values(array_filter(LiveSession::tools($agent), fn (array $tool): bool => $tool['name'] !== 'end_call')),
        'questions' => $questions[$key],
    ];
}
echo "\n===== PROMPTS BEGIN =====\n".implode("\n", str_split(base64_encode(json_encode($dump, JSON_UNESCAPED_UNICODE)), 3000))."\n===== PROMPTS END =====\n";
