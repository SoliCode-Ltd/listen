<?php

/*
 * For the "Server deploy" workflow's dialogue-test mode, on STAGING only: one real dialogue,
 * asked for exactly as the studio asks for it (DashboardController::queue(), so its checks, its
 * credits and its job, after the reply where it is long), for the admin email's account.
 *
 * DT says which (each in a process of its own):
 *   dry       nothing is made: the voices, the plan, and the keys' use as this server counts it.
 *   dialects  ten lines, a Saudi man and an Egyptian woman, both studio voices.
 *   designed  the same with the member's own designed voice as a speaker and as the main voice, its laugh and its one-word turn.
 *   beside    ten longer lines, a Saudi and an Egyptian in studio voices, with the member's designed voice
 *             left as the main voice and "Keep my words exactly" on.
 *   cloned    ten lines in two dialects with the member's own cloned voice as the Saudi. A person's voice:
 *             the recording is heard on the server and deleted at once, never kept with the run.
 *   details   a turn that is only a laugh, one-word turns, a mood in round brackets, a number and bold names.
 *   same      two studio voices in one dialect (they share a request), with a turn that is only a laugh.
 *   long      24 short turns with a designed voice: more than its one key takes in a minute.
 *   again     makes nothing: each recording kept from these is heard three more times, dialects only.
 *   clean     deletes the recordings these made.
 *
 * It prints each speech request (voice, answer, seconds of sound), then asks the text model to
 * listen: who says each line, in which dialect, and the words. The audio is left in
 * storage/app/listen-deploy/dialogue-test/ for the workflow to keep. The texts are this script's own.
 *
 * It uses the speech quota staging shares with live (a request for each turn), so it runs only
 * when the owner has said yes. It refuses to run on the live site.
 *
 *   ssh user@host 'cd ~/public_html && DT=dialects php' < scripts/support/dialogue_test.php
 */

use App\Http\Controllers\DashboardController;
use App\Models\AudioGeneration;
use App\Models\ClonedVoice;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\User;
use App\Services\Dubbing\VideoDubber;
use App\Services\PlanAccessService;
use App\Services\Tts\GeminiKeyManager;
use App\Support\LiveServer;
use App\Support\PlanFeatures;
use App\Support\VoiceCatalog;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_time_limit(0);

if (LiveServer::allowsCustomerActions() || str_contains(strtolower((string) config('app.url')), (string) config('listen.live_host', 'listenai.studio'))) {
    echo "This is the live site: dialogue-test runs on staging only.\n";
    exit(1);
}
$member = User::query()->where('email', VoiceCloningAccess::PREVIEW_EMAIL)->first();
if (! $member) {
    echo "No account with the admin email on this server.\n";
    exit(1);
}

$case = (string) getenv('DT');
$title = 'Dialogue test';
if ($case === 'clean') {
    $n = 0;
    foreach (AudioGeneration::query()->where('user_id', $member->id)->whereHas('textItem', fn ($q) => $q->where('title', 'like', $title.': %'))->get() as $made) {
        $made->deleteWithAudio();
        $n++;
    }
    echo "Deleted: {$n}\nDONE\n";
    exit(0);
}

// The listener is told nothing of the script: only what it hears counts.
$ask = 'Listen to this Arabic recording of two people talking. List every turn in the order you hear it: "voice" is male or female by the sound of the voice only; '
    .'"dialect" is saudi, egyptian, other or unclear, by the pronunciation and the words of that turn; "words" is exactly what is said, in Arabic letters '
    .'(write <laugh> for laughter without words). Say in "problems" anything wrong you hear: a name or an instruction read aloud, words in the wrong voice, a cut word, '
    .'a sudden change in loudness, a noise. An empty list when there is none.';
$listen = function (string $path, string $ask): ?array {
    foreach (app(GeminiKeyManager::class)->getAllKeys() as $key) {
        $response = Http::timeout(120)->withHeaders(['x-goog-api-key' => $key['key']])->post(rtrim((string) config('services.gemini_tts.endpoint', 'https://generativelanguage.googleapis.com/v1beta'), '/').'/models/'.VideoDubber::MODELS[0].':generateContent', [
            'contents' => [['role' => 'user', 'parts' => [['text' => $ask], ['inlineData' => ['mimeType' => str_ends_with($path, '.wav') ? 'audio/wav' : 'audio/mpeg', 'data' => base64_encode((string) file_get_contents($path))]]]]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => ['type' => 'OBJECT', 'required' => ['turns', 'problems'], 'properties' => [
                'turns' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'required' => ['voice', 'dialect', 'words'], 'properties' => ['voice' => ['type' => 'STRING'], 'dialect' => ['type' => 'STRING'], 'words' => ['type' => 'STRING']]]],
                'problems' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            ]]],
        ]);
        if ($response->ok()) {
            return json_decode((string) data_get($response->json(), 'candidates.0.content.parts.0.text'), true);
        }
    }

    return null;
};
if ($case === 'again') {
    foreach (glob(storage_path('app/listen-deploy/dialogue-test').'/*.mp3') ?: [] as $kept) {
        foreach ([1, 2, 3] as $time) {
            $heard = $listen($kept, $ask);
            echo basename($kept, '.mp3').' '.$time.': '.collect($heard['turns'] ?? [])->map(fn (array $t): string => ($t['voice'][0] ?? '?').'-'.$t['dialect'])->implode(' ')
                .(($heard['problems'] ?? []) === [] ? '' : ' | '.implode('; ', $heard['problems']))."\n";
        }
    }
    echo "DONE\n";
    exit(0);
}

// This run only, nothing saved: the member's plan reads as the dearest one, which has dialogues.
$real = app(PlanAccessService::class)->resolveAccessPlanForUserId((int) $member->id);
$dearest = Plan::query()->subscriptionPlans()->where('is_active', true)->where('dialogue_enabled', true)->orderByDesc('price_cents')->first();
if ($real !== null && $dearest !== null && ! $real->dialogue_enabled) {
    $lent = $dearest->only(['dialogue_enabled', 'voice_tier', 'tts_provider_policy', 'voice_design_enabled', 'monthly_minutes', 'monthly_chars', 'monthly_requests', 'daily_requests', 'max_chars_per_request']);
    Plan::retrieved(fn (Plan $read) => (int) $read->id === (int) $real->id ? $read->forceFill($lent) : null);
    Plan::saving(fn (): bool => false);
    echo 'Plan read as '.$dearest->slug." for this run\n";
}
$plan = app(PlanAccessService::class)->resolveAccessPlanForUserId((int) $member->id);
// Voices the studio's own check takes (DashboardController::normalizeVoiceSelection()).
$catalog = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd')
    ->filter(fn (array $v): bool => (bool) VoiceCatalog::nameFromKeyForLanguageAndProvider('ar', $v['key'], 'hd', VoiceCatalog::preferredProviderForTier('hd')));
$man = $catalog->firstWhere('gender', 'male');
$woman = $catalog->firstWhere('gender', 'female');
// The member's designed voice whose sex is known: chosen when it was designed, or one of the examples.
$examples = collect(VoiceDesign::examples('en'))->mapWithKeys(fn (array $e): array => [$e['description'] => preg_match('/\b(woman|grandmother|grandma|girl|her|she|female|lady)\b/i', $e['description']) ? 'female' : 'male']);
$sex = fn (DesignedVoice $v): ?string => strtolower((string) $v->gender) ?: $examples->get((string) $v->description);
$all = DesignedVoice::query()->ownedBy((int) $member->id)->saved()->where('language', 'ar')->latest('id')->get();
echo 'Designed Arabic voices: '.($all->map(fn (DesignedVoice $v): string => $v->id.' '.($sex($v) ?? '?'))->implode(', ') ?: 'none')."\n";
$own = $all->first(fn (DesignedVoice $v): bool => $sex($v) !== null);
$ownIsMan = $own !== null && $sex($own) !== 'female';
$designedKey = $own?->voiceKey();
echo 'Plan '.($plan?->slug ?? 'none').', dialogue '.(($plan?->dialogue_enabled || PlanFeatures::userHas($member, $plan, PlanFeatures::DIALOGUE)) ? 'on' : 'OFF')
    .', voice design '.(VoiceDesign::allows($member, $plan) ? 'on' : 'OFF').', designed voice '.($own ? $own->id.' ('.$sex($own).')' : 'NONE')."\n";
// The member's cloned voice, one this server can still speak with; its sex is heard from its own recording.
$clones = ClonedVoice::query()->ownedBy((int) $member->id)->ready()->latest('id')->get();
$heardHere = fn (ClonedVoice $v): bool => filled($v->source_audio_path) && Storage::disk('local')->exists((string) $v->source_audio_path);
echo 'Cloned voices: '.($clones->map(fn (ClonedVoice $v): string => $v->id.($heardHere($v) ? '' : ' (no recording here)').' key '.(data_get($v->metadata, 'key_name') ?? '?'))->implode(', ') ?: 'none')."\n";
$clone = $clones->first($heardHere);
echo 'Voices: '.($man['key'] ?? '?').' (man), '.($woman['key'] ?? '?').' (woman)'."\n";
if ($case === 'dry') {
    foreach (app(GeminiKeyManager::class)->getAllKeys() as $key) {
        $use = app(GeminiKeyManager::class)->getKeyStats($key['name']);
        echo '  key '.$key['index'].': '.$use['rpd_used'].' of '.$use['rpd_limit']." today on this server\n";
    }
    echo "DONE\n";
    exit(0);
}

// Speaker 1 is a Saudi man and speaker 2 an Egyptian woman, unless the case says otherwise.
$ten = [
    [1, 'هلا والله، كيف حالك اليوم؟ وش أخبار المشروع الجديد؟'], [2, 'أهلاً بيك! أنا كويسة الحمد لله، والمشروع ماشي زي الفل.'],
    [1, 'زين، أبغى أعرف متى تخلصون من التصميم.'], [2, 'إن شاء الله على آخر الأسبوع ده هنكون خلصنا كل حاجة.'],
    [1, 'ممتاز، وإذا احتجتوا شي علموني على طول.'], [2, 'ماشي، بس عايزين منك رأيك في الألوان عشان نبدأ.'],
    [1, 'أبشري، الحين أشوفها وأرد عليك.'], [2, 'تسلم يا سيدي، ربنا يخليك لينا.'],
    [1, 'الله يسلمك، يعطيكم العافية.'], [2, 'مع السلامة، أشوفك بكرة.'],
];
$write = fn (array $lines, array $names): string => implode("\n", array_map(fn (array $l): string => $names[$l[0]].': '.$l[1], $lines));
$names = [1 => 'سلطان', 2 => 'منى'];
$speakers = [
    ['name' => $names[1], 'voice' => $man['key'], 'dialect' => 'ar-SA'],
    ['name' => $names[2], 'voice' => $woman['key'], 'dialect' => 'ar-EG'],
];
$main = $man['key'];
$genders = [1 => 'male', 2 => 'female'];
switch ($case) {
    case 'dialects':
        $lines = $ten;
        $script = $write($lines, $names);
        break;
    case 'designed':
    case 'long':
        if ($own === null) {
            echo "This account has no designed Arabic voice: run voice-design-test first.\n";
            exit(1);
        }
        // The designed voice takes the part of its own gender, so the listener can tell the two apart.
        $part = $ownIsMan ? 1 : 2;
        $speakers[$part - 1]['voice'] = $designedKey;
        $main = $designedKey;
        $lines = $case === 'designed' ? [...array_slice($ten, 0, 6), [$part, '<laugh>'], [3 - $part, 'إيه اللي بيضحكك؟'], [$part, 'أبد.'], [3 - $part, 'طيب.']] : [];
        $counted = ['واحد', 'اثنين', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة', 'عشرة', 'إحدى عشر', 'اثنا عشر'];
        foreach ($case === 'long' ? $counted : [] as $n) {
            $lines[] = [1, 'عطني الرقم اللي بعد '.$n.'.'];
            $lines[] = [2, 'حاضر، خد بالك من رقم '.$n.'.'];
        }
        $script = $write($lines, $names);
        break;
    case 'cloned':
        if ($clone === null) {
            echo "This account has no cloned voice this server has the recording of.\n";
            exit(1);
        }
        $speakers[0]['voice'] = $clone->voiceKey();
        $main = $clone->voiceKey();
        $lines = $ten;
        $script = $write($lines, $names);
        break;
    case 'beside':
        if ($own === null) {
            echo "This account has no designed Arabic voice: run voice-design-test first.\n";
            exit(1);
        }
        $main = $designedKey;
        $keep = true;
        $lines = [
            [1, 'يا هلا والله ومرحبا بكم في حلقة جديدة، اليوم بنتكلم عن الذكاء الاصطناعي وكيف صار جزء من يومنا، ومعي منى من القاهرة.'],
            [2, 'أهلاً بيك وبكل اللي بيسمعونا، أنا مبسوطة جداً إني معاكم النهارده، والموضوع ده بالذات أنا بحبه أوي وعندي حاجات كتير عايزة أقولها.'],
            [1, 'زين، خلينا نبدأ من البداية، وش أول شي استخدمتي فيه هالأدوات؟ وهل كنتي متحمسة ولا خايفة منها في البداية؟'],
            [2, 'بصراحة كنت خايفة شوية، قلت دي هتاخد شغلنا كلنا، وبعدين جربتها في كتابة الإيميلات، ولقيت إنها بتوفر عليا ساعات طويلة كل أسبوع.'],
            [1, 'صدقتي والله، أنا بعد كنت أقول هذي موضة وتعدي، لين شفت ولدي يذاكر فيها ويفهم الدرس أحسن مني.'],
            [2, 'أيوة بالظبط، العيال دلوقتي بيتعلموا بسرعة رهيبة، بس لازم ناخد بالنا إنهم ما يعتمدوش عليها في كل حاجة، ولازم يفكروا بنفسهم كمان.'],
            [1, 'كلامك سليم، وش نصيحتك للي يبغى يبدأ الحين وما يدري من وين يبدأ؟ كثير ناس يسألوني هالسؤال كل يوم.'],
            [2, 'ابدأ بحاجة صغيرة بتعملها كل يوم، وجرب الأداة فيها أسبوع واحد بس، وشوف هي فرقت معاك ولا لأ قبل ما تدفع أي فلوس.'],
            [1, 'نصيحة من ذهب، ما قصرتي يا منى، وإن شاء الله لنا لقاء ثاني قريب نتكلم فيه عن الصوت والتعليق الصوتي.'],
            [2, 'إن شاء الله، شكراً ليك ولكل اللي سمعونا، ومع السلامة.'],
        ];
        $script = $write($lines, $names);
        break;
    case 'details':
        $lines = [[1, 'عندي لك نكتة جديدة، تبين تسمعينها؟'], [2, 'أيوة.'], [1, 'واحد راح للدكتور وقال له: أنا أنسى كل شي. قال له الدكتور: من متى؟ قال: متى إيش؟'], [2, '<laugh>'], [1, 'عجبتك؟'], [2, 'جداً، بس وطي صوتك شوية، الناس نايمة.'], [1, 'طيب.']];
        $script = "سلطان: {$lines[0][1]}\n**منى:** {$lines[1][1]}\n3. سلطان: {$lines[2][1]}\nمنى: [ضحكة]\nسلطان: {$lines[4][1]}\nمنى (بصوت منخفض): {$lines[5][1]}\nسلطان: {$lines[6][1]}";
        break;
    case 'same':
        $speakers[1]['dialect'] = 'ar-SA';
        $lines = [[1, 'تصدق إني نسيت مفتاح البيت داخل البيت؟'], [2, '<laugh>'], [1, 'لا تضحكين، والله إني واقف برا من ساعة.'], [2, 'طيب، الحين أجيك ومعي النسخة الثانية.']];
        $script = "سلطان: {$lines[0][1]}\nمنى: <laugh>\nسلطان: {$lines[2][1]}\nمنى: {$lines[3][1]}";
        break;
    default:
        echo "DT must be dry, dialects, designed, cloned, beside, details, same, long, again or clean.\n";
        exit(1);
}

$speech = [];
Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$speech): void {
    $body = $event->request->data();
    $url = $event->request->url();
    $config = $body['generationConfig']['speechConfig'] ?? null;
    if ($config === null && ! str_ends_with((string) parse_url($url, PHP_URL_PATH), '/interactions')) {
        return;
    }
    $speech[] = [
        'voice' => $config === null ? 'designed' : (isset($config['multiSpeakerVoiceConfig']) ? 'two together' : (data_get($config, 'voiceConfig.prebuiltVoiceConfig.voiceName') ?? 'one')),
        'status' => $event->response->status(),
        'day' => $event->response->status() === 429 && GeminiKeyManager::isDailyQuotaError(429, $event->response->body()) ? 'the day\'s limit' : '',
        'audio' => strlen($event->response->body()),
        'at' => microtime(true),
    ];
});

$request = Request::create('/ar/dashboard/generate', 'POST', [
    'title' => $title.': '.$case, 'content' => $script, 'target_language' => 'ar', 'translate' => 0, 'voice_tier' => 'hd', 'voice_key' => $main, 'dialect' => 'ar-SA',
    'performance_style' => '', 'emotion' => '', 'keep_words' => (int) ($keep ?? false), 'is_dialogue' => 1, 'dialogue_speakers' => $speakers,
], [], [], ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1']);
$request->setUserResolver(fn () => $member);
Auth::setUser($member);
$app->instance('request', $request);
$app->setLocale('ar');

$last = (int) AudioGeneration::query()->where('user_id', $member->id)->max('id');
$started = microtime(true);
try {
    $reply = $app->call([$app->make(DashboardController::class), 'queue'], ['request' => $request]);
} catch (ValidationException $e) {
    echo 'REFUSED: '.json_encode($e->errors(), JSON_UNESCAPED_UNICODE)."\n";
    exit(1);
}
$repliedIn = round(microtime(true) - $started, 1);
$app->terminate();
$took = round(microtime(true) - $started, 1);
$made = AudioGeneration::query()->where('user_id', $member->id)->where('id', '>', $last)->latest('id')->first();
echo "Case {$case}: ".count($lines).' lines; answered in '.$repliedIn.' s with '.$reply->getStatusCode().', made in '.$took.' s; status '.($made?->status ?? 'none').', '.(int) ($made?->duration_seconds ?? 0)." s of audio\n";
echo 'Speech requests: '.count($speech).' ('.collect($speech)->countBy(fn (array $s): string => $s['voice'].' '.$s['status'].($s['day'] !== '' ? ' '.$s['day'] : ''))->map(fn (int $n, string $k): string => $k.' x'.$n)->implode(', ').")\n";
if ($made === null || $made->status !== 'done') {
    echo 'Error: '.mb_substr((string) $made?->error_message, 0, 300)."\nFAILED\n";
    exit(1);
}
$checked = $made->settings_snapshot['pieces_check'] ?? null;
echo 'Takes checked: '.json_encode($checked, JSON_UNESCAPED_UNICODE)."\n";

$path = Storage::disk('public')->exists((string) $made->audio_path) ? Storage::disk('public')->path($made->audio_path) : Storage::disk('local')->path($made->audio_path);
$dir = storage_path('app/listen-deploy/dialogue-test');
@mkdir($dir, 0700, true);
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'mp3';
array_map('unlink', glob($dir.'/'.$case.'.*') ?: []);
if ($case !== 'cloned') {
    copy($path, $dir.'/'.$case.'.'.$ext);
}

$answer = $listen($path, $ask);
if ($case === 'cloned') {
    $made->deleteWithAudio();
    echo 'Recording deleted: '.(is_file($path) || AudioGeneration::query()->whereKey($made->id)->exists() ? 'NO' : 'yes')."\n";
    // Whose voice it is, is not known here: it has to sound like one and the same person throughout.
    $genders[1] = collect((array) ($answer['turns'] ?? []))->filter(fn (array $t, int $n): bool => ($lines[$n][0] ?? 0) === 1)->countBy('voice')->sortDesc()->keys()->first() ?? 'male';
    echo 'The cloned voice is heard as '.$genders[1]."\n";
}
echo "== Heard ==\n";
foreach ((array) ($answer['turns'] ?? []) as $n => $turn) {
    $wanted = $lines[$n] ?? null;
    echo '  '.($n + 1).'. '.$turn['voice'].', '.$turn['dialect'].($wanted === null ? ' (EXTRA)' : ($turn['voice'] === $genders[$wanted[0]] ? '' : ' (EXPECTED '.$genders[$wanted[0]].')')).': '.$turn['words']."\n";
}
echo '  turns heard '.count((array) ($answer['turns'] ?? [])).' of '.count($lines)."\n";
foreach ((array) ($answer['problems'] ?? []) as $problem) {
    echo '  problem: '.$problem."\n";
}
echo $answer === null ? "The listener did not answer.\nFAILED\n" : "DONE\n";
exit($answer === null ? 1 : 0);
