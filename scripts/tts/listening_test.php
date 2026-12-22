<?php

/*
 * For the "Listening test" workflow, on STAGING only: makes each case the way
 * a member's studio voice is made, through the studio's own Generate request
 * (its checks, the directions, the pieces of a long text and their joins,
 * loudness, the sound environment and the MP3 members download), as a test
 * member with no Stripe customer on the dearest plan, and prints one JSON
 * line per case with the recording. It uses the speech quota staging shares
 * with live, so it runs by hand only. Refuses to run on the live site.
 *
 *   ssh user@host 'cd ~/public_html && php' < listen.php   (the workflow puts the cases in)
 */

use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voice;
use App\Models\VoiceSample;
use App\Services\PlanAccessService;
use App\Support\VoiceCatalog;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

$cases = json_decode(base64_decode('__CASES__'), true, 512, JSON_THROW_ON_ERROR);

require $root.'/vendor/autoload.php';

// The third way ("sound"): each marked letter's sound told in the direction, for this run only.
// The site's own class is loaded with that one line changed; no file on the site is touched.
$GLOBALS['tell_sounds'] = false;
$GLOBALS['directions'] = [];
$source = (string) file_get_contents($root.'/app/Support/Pronunciations.php');
$from = "'even where the dialect or accent asked for would say '";
if (substr_count($source, $from) !== 1) {
    fwrite(STDERR, "The direction's wording has changed: no voice made.\n");
    exit(1);
}
eval('?>'.str_replace($from, "wordtest_sounds(\$here).".$from, $source));
function wordtest_sounds(array $words): string
{
    if (! $GLOBALS['tell_sounds']) {
        $GLOBALS['directions'][] = 'marks: '.implode(' ', $words);

        return '';
    }
    $names = ["\u{064E}" => 'a short "a" (fatha)', "\u{064F}" => 'a short "u" (damma)', "\u{0650}" => 'a short "i" (kasra)', "\u{0652}" => 'no vowel (sukun)', "\u{0651}" => 'doubled (shadda)'];
    $told = [];
    foreach ($words as $word) {
        preg_match_all('/(\p{L})(\p{Mn}*)/u', $word, $letters, PREG_SET_ORDER);
        $of = [];
        foreach ($letters as [, $letter, $marks]) {
            $said = array_map(fn (string $m): ?string => $names[$m] ?? null, mb_str_split($marks));
            if (array_filter($said)) {
                $of[] = "its {$letter} is ".implode(' and ', array_map(fn (string $x): string => str_starts_with($x, 'doubled') ? $x : 'said with '.$x, array_filter($said)));
            }
        }
        $told[] = "in «{$word}» ".implode(', ', $of);
    }

    $GLOBALS['directions'][] = 'sounds: '.implode(' ', $words);

    return 'that is, '.implode('; ', $told).'; ';
}
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Request::create('/en'));
$kernel->bootstrap();

if (str_contains(strtolower((string) config('app.url')), 'listenai.studio')) {
    fwrite(STDERR, "This is the live site: the listening test runs on staging only.\n");
    exit(1);
}

// The test's own requests, one after another: past the form token and the studio's rate limit.
$app->instance(PreventRequestForgery::class, new class($app, $app['encrypter']) extends PreventRequestForgery
{
    public function handle($request, Closure $next)
    {
        return $next($request);
    }
});
$app->instance(ThrottleRequests::class, new class($app->make(Illuminate\Cache\RateLimiter::class)) extends ThrottleRequests
{
    public function handle($request, Closure $next, ...$limits)
    {
        return $next($request);
    }
});

$access = app(PlanAccessService::class);
$member = User::query()->firstOrCreate(
    ['email' => 'staging-listening-test@example.com'],
    ['name' => 'Staging listening test', 'password' => bcrypt(Str::random(40))],
);
$member->forceFill(['subscription_status_checked_at' => now()])->save();
// The dearest plan on sale, so every studio option is in it.
$plan = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderByDesc('price_cents')->first();
if (! $plan) {
    fwrite(STDERR, "No paid plan on sale.\n");
    exit(1);
}
Subscription::withoutEvents(fn () => $access->assignPlan($member, $plan));
fwrite(STDERR, "Test member {$member->id} on {$plan->slug}, ".count($cases)." case(s).\n");

// The case's own voice, or else the first one of its language and tier (never another voice for an exact one).
$voiceKey = function (string $internal, string $language, string $tier, bool $exact = false): string {
    $active = Voice::query()->where('is_active', true);
    $voice = $internal !== '' ? (clone $active)->where('internal_voice_id', $internal)->first() : null;
    if (! $voice && $exact) {
        throw new RuntimeException("The voice {$internal} is not on sale on this site.");
    }
    $voice ??= (clone $active)->where('language', $language)->where('tier', $tier)->orderBy('id')->first();
    if (! $voice) {
        throw new RuntimeException("No active {$tier} voice for {$language}.");
    }

    return VoiceCatalog::keyFromId((int) $voice->id);
};

// The sample the voice list plays for a voice (its preview, else its own sample), to hear against a take made now.
$voiceSample = function (string $internal): ?array {
    $voice = Voice::query()->where('internal_voice_id', $internal)->first();
    $paths = [(string) $voice?->preview_audio_path];
    foreach (VoiceSample::query()->where('is_active', true)->where('voice_name', $internal)->orderByDesc('is_featured')->orderBy('sort_order')->get(['audio_path', 'metadata']) as $sample) {
        if ((array) (($sample->metadata ?? [])['turns'] ?? []) === []) {
            $paths[] = (string) $sample->audio_path;
        }
    }
    foreach ($paths as $path) {
        $path = ltrim(trim($path), '/');
        $bytes = $path === '' ? null : (Storage::disk('public')->exists($path) ? Storage::disk('public')->get($path) : (is_file(public_path($path)) ? file_get_contents(public_path($path)) : null));
        if (is_string($bytes) && $bytes !== '') {
            return ['file' => basename($path), 'bytes' => $bytes];
        }
    }

    return null;
};

// The saved word under test, for the test member only. Staging's switch for saved words is set to this
// one account while the voices are made, and everything is put back at the end, however the run ends.
$words = App\Support\Pronunciations::class;
$keys = [$words::SETTING, $words::MEMBERS_SETTING];
$was = App\Models\SiteSetting::query()->whereIn('key', $keys)->get(['key', 'value', 'group'])->keyBy('key');
$undone = false;
$undo = function () use (&$undone, $member, $keys, $was): void {
    if ($undone) {
        return;
    }
    $undone = true;
    App\Models\Pronunciation::query()->where('user_id', $member->id)->delete();
    foreach ($keys as $key) {
        if (isset($was[$key])) {
            App\Models\SiteSetting::set($key, $was[$key]->value, (string) $was[$key]->group);
        } else {
            App\Models\SiteSetting::query()->where('key', $key)->delete();
            Illuminate\Support\Facades\Cache::forget("site_setting.{$key}");
        }
    }
    fwrite(STDERR, 'Put back: saved words are '.App\Support\Pronunciations::mode().", as before.\n");
};
register_shutdown_function($undo);
App\Models\SiteSetting::set($words::SETTING, $words::TEST, isset($was[$words::SETTING]) ? (string) $was[$words::SETTING]->group : 'tts');
App\Models\SiteSetting::set($words::MEMBERS_SETTING, (string) $member->id, isset($was[$words::MEMBERS_SETTING]) ? (string) $was[$words::MEMBERS_SETTING]->group : 'tts');
// The test member's words, as the case has them ("marks", "spelled" or "sound"): all used, or no voice is made.
$useWords = function (array $list) use ($member, $words): void {
    App\Models\Pronunciation::query()->where('user_id', $member->id)->delete();
    foreach ($list as $word => $spoken) {
        App\Models\Pronunciation::query()->create(['user_id' => $member->id, 'word' => $word, 'word_key' => $words::key($word), 'spoken' => $spoken, 'with_prefixes' => false]);
        if (! $words::allowsMember((int) $member->id) || ($words::apply($word, (int) $member->id)['text'] ?? '') !== $spoken) {
            throw new RuntimeException("The saved word {$word} is not used.");
        }
    }
};

$guard = $app['auth']->guard('web');
foreach ($cases as $case) {
    $line = ['id' => $case['id'], 'listen_for' => $case['listen_for'] ?? ''];
    try {
        $useWords($case['words']);
        $GLOBALS['directions'] = [];
        $GLOBALS['tell_sounds'] = ! empty($case['tell_sounds']);
        $payload = $case['request'];
        $payload['voice_key'] = $voiceKey((string) ($case['voice'] ?? ''), (string) $payload['target_language'], (string) ($payload['voice_tier'] ?? 'hd'), ! empty($case['exact_voice']));
        if (! empty($case['compare_sample']) && ($sample = $voiceSample((string) $case['voice'])) !== null) {
            $line['sample_file'] = $sample['file'];
            $line['sample_base64'] = base64_encode($sample['bytes']);
        }
        foreach ($case['dialogue'] ?? [] as $speaker) {
            $payload['dialogue_speakers'][] = [
                'name' => $speaker['name'],
                'voice' => $voiceKey((string) $speaker['voice'], (string) $payload['target_language'], 'hd'),
                'dialect' => $speaker['dialect'] ?? null,
            ];
        }

        $guard->setUser($member);
        $last = (int) AudioGeneration::query()->where('user_id', $member->id)->max('id');
        $request = Request::create('/en/dashboard/queue', 'POST', $payload, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $started = microtime(true);
        $response = $kernel->handle($request);
        // A long text is made after the reply: this runs it.
        $kernel->terminate($request, $response);
        $line['http'] = $response->getStatusCode();
        $line['seconds'] = round(microtime(true) - $started, 1);
        if ($response->getStatusCode() >= 400) {
            $body = json_decode((string) $response->getContent(), true);
            $line['refused'] = mb_substr(json_encode($body['errors'] ?? $body['message'] ?? $response->getContent(), JSON_UNESCAPED_UNICODE), 0, 400);
        }

        $generation = AudioGeneration::query()->where('user_id', $member->id)->where('id', '>', $last)->latest('id')->first();
        if ($generation) {
            $line += [
                'status' => $generation->status,
                'duration_seconds' => $generation->duration_seconds,
                'provider' => $generation->tts_provider,
                'model' => $generation->tts_model,
                'error' => $generation->error_message ? mb_substr((string) $generation->error_message, 0, 300) : null,
                // A long voice's pieces: how many were taken again, why, and how far the kept ones stray (PieceCheck).
                'pieces_check' => ($generation->settings_snapshot ?? [])['pieces_check'] ?? null,
            ];
            // What the voice was really given: the member's word, and the text after the dialect rewrite (its saved copy).
            $snapshot = (array) ($generation->settings_snapshot ?? []);
            $line['generation'] = $generation->id;
            $line['spoken_text'] = $snapshot['spoken_text'] ?? null;
            $line['pronounce'] = $snapshot['pronounce'] ?? null;
            $service = app(App\Services\VoiceCloningService::class);
            $instruction = (string) (new ReflectionMethod($service, 'rewriteInstruction'))->invoke($service, (string) $generation->dialect);
            $text = trim(App\Support\GeminiVocalTags::normalizeMarkup(trim((string) ($snapshot['spoken_text'] ?? ''))));
            $keep = array_values((array) ($snapshot['pronounce'] ?? []));
            $line['voice_was_given'] = Illuminate\Support\Facades\Cache::get('listen:clone-dialect:v3:'.sha1($instruction.'|'.$text.($keep !== [] ? '|keep:'.json_encode($keep, JSON_UNESCAPED_UNICODE) : '')));
            // Which direction was really written while this voice was made, in this very process.
            $line['directions'] = array_values(array_unique($GLOBALS['directions']));
            $line['rewrite_on'] = config('services.gemini_tts.dialect_rewrite', true);
            $path = (string) $generation->audio_path;
            if ($generation->status === 'done' && $path !== '' && Storage::disk('public')->exists($path)) {
                $line['file'] = basename($path);
                $line['audio_base64'] = base64_encode((string) Storage::disk('public')->get($path));
            }
        }
    } catch (Throwable $e) {
        $line['error'] = get_class($e).': '.mb_substr($e->getMessage(), 0, 300);
    }
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

// The test member goes back to the free plan.
$free = $access->freePlan();
if ($free) {
    Subscription::withoutEvents(fn () => $access->assignPlan($member, $free));
}
