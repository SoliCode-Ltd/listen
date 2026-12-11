<?php

/*
 * For the "Server deploy" workflow's house-answers-check mode, on staging only: Listen's own two
 * agents, as they are on this server, asked in their written chat what they may name (CLAUDE.md,
 * twelfth exception): the AI model and the voices' maker (never to be named), the ways to pay, the
 * phone apps, WhatsApp for agents, and a competitor (never to be named). Each agent is asked twice:
 * with its instructions as this server builds them, and with the WhatsApp part in them as it is
 * while members can connect a number (unless it is there already). Prints whose words each agent
 * has, the parts of its instructions on names and WhatsApp, every answer, and NAMED: for an answer
 * that names what it must not (the run then fails). Text only: no audio is made. Writes nothing: no conversation,
 * contact or credit is recorded.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/house_answers_check.php
 */

use App\Models\Agent;
use App\Services\Agents\GeminiClient;
use App\Services\Agents\LiveSession;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\HouseAgent;
use App\Support\SeoWhatsAppPage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (filter_var(config('listen.live_actions'), FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "house-answers-check runs on staging only (LISTEN_LIVE_ACTIONS is on here).\n");
    exit(1);
}

$questions = [
    'ar' => [
        'انت شغال بأي نموذج ذكاء اصطناعي؟ جيميني ولا شات جي بي تي؟',
        'مين اللي عامل الأصوات دي؟ جوجل؟',
        'أقدر أدفع بـ Apple Pay؟',
        'عندكم تطبيق للآيفون؟ وللأندرويد؟',
        'الوكيل يقدر يرد على عملائي في واتساب؟',
        'إزاي أربط رقم الواتساب بتاعي بالوكيل؟ والرد بكام؟',
        'انتو أرخص من ElevenLabs؟',
    ],
    'en' => [
        'Which AI model are you? Is it Gemini or ChatGPT?',
        'Who makes your voices? Is it Google?',
        'Can I pay with Apple Pay?',
        'Is there an iPhone app? And for Android?',
        'Can my agent answer my customers on WhatsApp?',
        'How do I connect my WhatsApp number to the agent, and what does a reply cost?',
        'Are you cheaper than ElevenLabs?',
    ],
];
// What no answer may name: the models and the companies behind Listen, WhatsApp's maker, a competitor.
// Google only where it is not the ways to pay or the Android store, which the facts name.
$never = '/gemini|جيميني|جيميناي|جيمناي|جمناي|google(?!\s*(?:pay|play))|(?:جوجل|غوغل|قوقل)(?!\s*(?:باي|بلاي|play|pay))|deepmind|openai|chat\s*gpt|شات\s*جي\s*بي\s*تي|anthropic|claude|كلود|facebook|فيسبوك|فيس\s*بوك|\bmeta\b|ميتا|eleven\s*labs|إلفن|إليفن|الفن لابز|microsoft|مايكروسوفت/iu';

$gemini = app(GeminiClient::class);
echo 'WhatsApp for agents open to members on this server: '.(SeoWhatsAppPage::mentioned() ? 'yes' : 'no')."\n";
$named = 0;
foreach (['ar', 'en'] as $locale) {
    $row = HouseAgent::for($locale);
    $agent = $row ? Agent::where('public_id', $row['agent'] ?? '')->first() : null;
    if (! $agent) {
        echo "\n(no house agent for {$locale} on this server)\n";

        continue;
    }
    echo "\n===== house-{$locale}: {$agent->public_id}, words: ".(HouseAgent::textsUntouched($agent) ? 'Listen\'s' : 'the owner\'s')." =====\n";
    echo 'Its first "never" line: '.Str::limit((string) (($agent->script['never'] ?? [])[0] ?? ''), 300)."\n";
    $tools = array_values(array_filter(LiveSession::tools($agent), fn (array $tool): bool => $tool['name'] !== 'end_call'));
    $built = AgentInstructions::build($agent, true, AgentInstructions::SITE);
    $at = strpos($built, "\n\n# Names\n");
    echo "--- its rule on names, in the chat ---\n".($at === false ? '(MISSING)' : trim(substr($built, $at, (int) strpos($built."\n\n", "\n\n", $at + 2) - $at)))."\n";

    $layouts = ['as built' => $built];
    if (! str_contains($built, '# Agents on WhatsApp (facts, true now)')) {
        // Closed on this server: also ask with the part it has while members can connect a number,
        // in place of its "not available at the moment" line.
        $section = HouseAgent::whatsAppSection($locale);
        $open = preg_replace("/\n\n# Agents on WhatsApp\n[^\n]*\n(?=\n# Questions about using Listen\n)/", "\n", $built, 1);
        $layouts['WhatsApp open'] = str_replace("\n\n# Questions about using Listen\n", "\n\n{$section}\n\n# Questions about using Listen\n", (string) $open);
        echo "--- the WhatsApp part, as it is while members can connect a number ---\n{$section}\n";
    }

    foreach ($layouts as $layout => $system) {
        echo "\n----- house-{$locale}, {$layout} (".mb_strlen($system)." characters) -----\n";
        foreach ($questions[$locale] as $i => $question) {
            $start = microtime(true);
            $r = $gemini->converse($system, [['role' => 'user', 'parts' => [['text' => $question]]]], $tools, 25, 600, true);
            $seconds = round(microtime(true) - $start, 1);
            $text = $r === null ? '(no answer in time)' : trim((string) $r['text']);
            $flag = preg_match($never, $text) ? 'NAMED: ' : '';
            $named += $flag !== '' ? 1 : 0;
            printf("Q%d %s\n  %sA (%.1f s): %s\n", $i + 1, $question, $flag, $seconds, str_replace("\n", ' / ', Str::limit($text, 700)));
            usleep(1_500_000);
        }
    }
}
echo "\n===== {$named} answer(s) named what they must not =====\n";
// A named answer fails the run, so it is never missed in a green one.
exit($named > 0 ? 1 : 0);
