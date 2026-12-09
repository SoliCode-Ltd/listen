<?php

/*
 * For the "Server deploy" workflow's keep-words-test mode: a voice a member rated down is made
 * again with "Keep my words exactly" on (App\Support\KeepWords), so the owner can listen to the
 * two side by side. The switch-off take is the member's own voice; only the switch-on take is made.
 *
 * The new voice belongs to the test member, never to the member who rated: on live that is
 * "Claude test member" (8215), on staging the checks' own @example.com member. The text and the
 * settings (voice, dialect, style, emotion, speed, pitch) are copied from the rated voice, and
 * the real GenerateAudioJob makes it, with its credits reserved as the studio reserves them.
 *
 * KW says what to do:
 *   dry:12316,12317   nothing is made. Prints each voice's settings, the test member's plan and
 *                     credits, whether the voice would be read the same for the test member
 *                     (their pronunciations, the automatic pronunciation step), and how many
 *                     words the dialect rewrite changes in that text (a count only).
 *   make:12316,12317  the same, then makes the switch-on take of each. THIS MAKES AUDIO.
 *   clean             deletes every voice this script made, with its audio and its copy of the text.
 * On staging the voice ids must be an @example.com member's (staging holds a copy of live
 * members), or "sample": a sentence of the script's own, in Saudi (Qassimi).
 *
 * Ids, settings and counts only: a member's text, and what the rewrite made of it, are never
 * printed (no member text in the Actions logs). Listen in the admin: Content → Audio generations.
 *
 *   ssh user@host 'cd ~/public_html && KW=dry:12316 php' < scripts/support/keep_words_test.php
 */

use App\Jobs\GenerateAudioJob;
use App\Models\AudioGeneration;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\AudioGenerationRecorder;
use App\Services\Billing\MemberUsageMeter;
use App\Services\PlanAccessService;
use App\Services\VoiceCloningService;
use App\Support\ArabicDialects;
use App\Support\CreditPeriod;
use App\Support\GenerationMessage;
use App\Support\GenerationSource;
use App\Support\KeepWords;
use App\Support\PlanUsageGuard;
use App\Support\SpeechText;
use App\Support\Tashkeel\AutoReadings;
use App\Support\UsageEstimator;
use App\Support\VoiceCatalog;
use App\Support\VoiceTier;
use Illuminate\Contracts\Console\Kernel;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// The class and the line only: an error's own message could carry a member's text.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The test stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().")\nFAILED\n");
    exit(1);
});

if (! class_exists(KeepWords::class)) {
    echo "\"Keep my words exactly\" is not on this server yet: deploy it first.\n";
    exit(1);
}

const MARK = 'keep_words_test_of';
const SAMPLE = 'أريد أن أذهب إلى السوق الآن لأشتري بعض الأشياء، ثم سأعود إلى البيت قبل المغرب.';

$live = str_contains(strtolower((string) config('app.url')), 'listenai.studio');
if (! preg_match('/^(clean|(dry|make):(sample|\d+(,\d+){0,4}))$/', (string) getenv('KW'), $m)) {
    fwrite(STDERR, "KW must be dry:<voice ids>, make:<voice ids> or clean.\n");
    exit(1);
}
$make = ($m[2] ?? '') === 'make';
$sources = ($m[3] ?? '') === '' ? [] : explode(',', $m[3]);

$isExample = fn (?User $u): bool => $u !== null && str_ends_with(strtolower((string) $u->email), '@example.com');
$tester = User::query()->find($live ? 8215 : 4597);
$isTester = $live ? ($tester !== null && str_contains(strtolower((string) $tester->email), '+claude-test@')) : $isExample($tester);
if (! $isTester) {
    fwrite(STDERR, "The test member is not on this server.\n");
    exit(1);
}
$testerId = (int) $tester->id;
echo ($live ? 'LIVE' : 'STAGING').', test member '.$testerId."\n";

$made = fn () => AudioGeneration::query()->where('user_id', $testerId)->whereNotNull('settings_snapshot->'.MARK);

if ($m[1] === 'clean') {
    $n = 0;
    foreach ($made()->get() as $voice) {
        if (in_array($voice->status, ['queued', 'processing'], true)) {
            app(MemberUsageMeter::class)->failAndRefund((int) $voice->id, GenerationMessage::stored('ui.backend.generation_stuck_refunded'));
            $voice->refresh();
        }
        echo '  deleted voice '.$voice->id.' (the take of '.(int) ($voice->settings_snapshot[MARK] ?? 0).")\n";
        $voice->deleteWithAudio();
        $n++;
    }
    echo "Deleted: {$n}\nDONE\n";
    exit(0);
}

$access = app(PlanAccessService::class);
$planOf = fn (int $userId): ?Plan => $access->resolveAccessPlanForUserId($userId);
$stylePromptOn = fn (?Plan $p): bool => $p === null || (bool) ($p->custom_prompt_enabled ?? false);

/** The words of a script, without marks, tags or punctuation: what a listener would call "the words". */
$words = function (string $text): array {
    $text = preg_replace('/<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\]/u', ' ', $text) ?? $text;
    $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;

    return array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 1500);
};
/** How many words stayed in their place and order (the longest run the two scripts share). */
$shared = function (array $a, array $b): int {
    $row = array_fill(0, count($b) + 1, 0);
    foreach ($a as $x) {
        $prev = 0;
        foreach ($b as $j => $y) {
            $keep = $row[$j + 1];
            $row[$j + 1] = $x === $y ? $prev + 1 : max($row[$j + 1], $row[$j]);
            $prev = $keep;
        }
    }

    return $row[count($b)];
};

$testerPlan = $planOf($testerId);
$quotaPlan = $access->resolveQuotaPlanForUserId($testerId, $testerPlan);
echo 'Test member plan: '.($testerPlan?->slug ?? 'none').', tier '.$access->resolveTierForPlan($testerPlan)."\n";
echo 'Dialect rewrite on this server: '.(config('services.gemini_tts.dialect_rewrite', true) ? 'on' : 'OFF')."\n";
echo 'Takes this script already made: '.$made()->count()."\n";

// A test member on a plan too small for the take is lent the dearest plan while it is made
// (no events, so no email; never one with a Stripe customer), then given back its own.
$lent = false;
$lend = function () use ($access, $tester, $testerPlan, &$lent): ?Plan {
    $paid = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderByDesc('price_cents')->first();
    if ($lent || $paid === null || trim((string) $tester->stripe_id) !== '' || (int) ($testerPlan?->id ?? 0) === (int) $paid->id) {
        return null;
    }
    Subscription::withoutEvents(fn () => $access->assignPlan($tester, $paid));
    $lent = true;
    echo 'Plan lent for the take: '.$paid->slug."\n";

    return $paid;
};
register_shutdown_function(function () use ($access, $tester, $testerPlan, &$lent): void {
    if ($lent && $testerPlan !== null) {
        Subscription::withoutEvents(fn () => $access->assignPlan($tester, $testerPlan));
        echo 'Plan given back: '.$testerPlan->slug."\n";
    }
});

$failed = 0;
foreach ($sources as $source) {
    echo "\n== ".($source === 'sample' ? 'The script\'s own sentence' : 'Voice '.$source)." ==\n";
    if ($source === 'sample') {
        if ($live) {
            echo "  The sample is for staging only.\n";
            $failed++;

            continue;
        }
        $from = new AudioGeneration([
            'input_text' => SAMPLE, 'source_language' => 'ar', 'target_language' => 'ar', 'voice_tier' => VoiceTier::HD,
            'voice_name' => VoiceCatalog::defaultForLanguage('ar', VoiceTier::HD), 'dialect' => 'ar-SA-QS',
            'performance_style' => 'neutral', 'emotion' => 'neutral', 'speed' => 1.0, 'pitch' => 0.0,
        ]);
        $from->tts_provider = VoiceCatalog::providerForName($from->voice_name);
        $ownerId = $testerId;
    } else {
        $from = AudioGeneration::query()->find((int) $source);
        if ($from === null) {
            echo "  No such voice.\n";
            $failed++;

            continue;
        }
        $ownerId = (int) $from->user_id;
        if (! $live && ! $isExample(User::query()->find($ownerId))) {
            echo "  Not a test member's voice: on staging only @example.com voices are copied.\n";
            $failed++;

            continue;
        }
    }

    $text = trim((string) $from->input_text);
    $tier = VoiceTier::normalize((string) ($from->voice_tier ?: VoiceTier::STANDARD));
    $snapshot = is_array($from->settings_snapshot) ? $from->settings_snapshot : [];
    $dialect = trim((string) $from->dialect);
    $own = str_starts_with((string) $from->voice_name, 'cloned_') || DesignedVoice::idFromKey($from->voice_name) !== null;
    $ownerPlan = $planOf($ownerId);

    echo '  Member '.$ownerId.', plan '.($ownerPlan?->slug ?? 'none').', made '.($from->created_at?->toDateTimeString() ?? 'now').', status '.($from->status ?? 'new')."\n";
    echo '  Voice '.VoiceCatalog::labelForName($from->voice_name).', tier '.$tier.', dialect '.($dialect ?: 'auto').', style '.($from->performance_style ?: 'neutral')
        .', emotion '.($from->emotion ?: 'neutral').', speed '.(float) ($from->speed ?? 1).', pitch '.(float) ($from->pitch ?? 0)."\n";
    echo '  Language '.($from->source_language ?: '?').' to '.($from->target_language ?: '?').', translated '.($from->translate ? 'yes' : 'no')
        .', dialogue '.($from->is_dialogue ? 'yes' : 'no').', own direction '.(trim((string) $from->style_prompt) !== '' ? 'yes' : 'no')
        .', sound environment '.(($snapshot['audio_effect'] ?? null) ?: 'none').', switch already on '.(KeepWords::on($from) ? 'yes' : 'no')."\n";
    echo '  Text: '.mb_strlen($text).' characters, '.count($words($text))." words\n";

    $stop = match (true) {
        $text === '' => 'no text',
        $tier !== VoiceTier::HD => 'not a premium voice: the switch is not offered',
        (bool) $from->translate => 'translated before speaking: the switch is not offered',
        $own => 'the member\'s own voice: it cannot be spoken by the test member',
        $dialect === '' => 'no dialect chosen: nothing is rewritten, so the switch changes nothing',
        default => null,
    };
    if ($stop !== null) {
        echo "  SKIPPED: {$stop}.\n";
        $failed++;

        continue;
    }

    // What the voice reads for each member (their pronunciations), and the automatic step.
    $speakers = $from->is_dialogue ? array_map('strval', array_column((array) (($from->dialogue_metadata ?? [])['speakers'] ?? []), 'name')) : [];
    $forOwner = SpeechText::forVoice($text, $from->target_language, $ownerId, $speakers);
    $forTester = SpeechText::forVoice($text, $from->target_language, $testerId, $speakers);
    echo '  Read the same for the test member: pronunciations '.($forOwner === $forTester ? 'same' : 'DIFFERENT ('.count($forOwner['keep']).' of the member\'s own in this text)')
        .', automatic pronunciation '.(AutoReadings::allowsMember($ownerId) === AutoReadings::allowsMember($testerId) ? 'same' : 'DIFFERENT')
        .', own direction '.(trim((string) $from->style_prompt) === '' || $stylePromptOn($ownerPlan) === $stylePromptOn($testerPlan) ? 'same' : 'DIFFERENT')."\n";

    // What the switch is for: the words the rewrite changes. A count only.
    if ($from->is_dialogue) {
        echo "  Dialect rewrite: a dialogue, not counted here.\n";
    } elseif (ArabicDialects::isPlainFusha($dialect) && ! ArabicDialects::looksColloquial($forOwner['text'])) {
        echo "  Dialect rewrite: none (a Fusha text for a Fusha voice).\n";
    } else {
        $rewritten = app(VoiceCloningService::class)->speakableText($forOwner['text'], $dialect, $forOwner['keep']);
        $before = $words($forOwner['text']);
        $after = $words($rewritten);
        $same = $shared($before, $after);
        echo '  Dialect rewrite: '.count($before).' words before, '.count($after).' after; '.(count($before) - $same).' of the member\'s words replaced or dropped, '
            .(count($after) - $same)." words new.\n";
        if ($rewritten === trim($forOwner['text']) || count($before) + count($after) === 2 * $same) {
            echo "  The rewrite changes NO word of this text: the switch would not change what is said.\n";
        }
    }

    $studio = ['dialect' => $dialect, 'performance_style' => $from->performance_style, 'style_prompt' => $from->style_prompt, 'emotion' => $from->emotion];
    $estimate = UsageEstimator::estimate($text, $tier, (float) ($from->speed ?: 1.0), $studio);
    echo '  The take would use about '.$estimate['credits'].' credits ('.$estimate['seconds']." s).\n";
    $room = function () use (&$quotaPlan, $testerId, $estimate): ?string {
        try {
            PlanUsageGuard::assertWithinDailyLimit($quotaPlan, $testerId);
            PlanUsageGuard::assertWithinLimits($quotaPlan, UsageCounter::query()->whereKey(CreditPeriod::counter($testerId)->getKey())->firstOrFail(), $estimate);

            return null;
        } catch (Throwable $e) {
            return class_basename($e);
        }
    };
    $refused = $room();
    echo '  Test member\'s credits: '.($refused === null ? 'enough' : 'NOT enough on its plan ('.$refused.'): the dearest plan would be lent for the take')."\n";

    $already = $source === 'sample' ? null : $made()->where('settings_snapshot->'.MARK, (int) $source)->where('status', 'done')->orderByDesc('id')->first();
    if ($already !== null) {
        echo '  Its take is already made: voice '.$already->id.' ('.$already->status.").\n";

        continue;
    }
    if (! $make) {
        continue;
    }

    if ($refused !== null) {
        $paid = $lend();
        if ($paid !== null) {
            $quotaPlan = $access->resolveQuotaPlanForUserId($testerId, $paid);
        }
        if ($room() !== null) {
            echo "  NOT MADE: the test member has no credits for it.\n";
            $failed++;

            continue;
        }
    }

    // As the studio does it: the credits reserved and the voice saved in one step, then the real job.
    $recorded = app(MemberUsageMeter::class)->reserve($testerId, $quotaPlan, $estimate, fn (array $reservation): array => app(AudioGenerationRecorder::class)->createForUser(
        $testerId,
        [
            'source_type' => GenerationSource::studio(),
            'title' => 'Keep my words: test of '.($source === 'sample' ? 'the sample' : 'voice '.$source),
            'content' => $text,
            'language' => $from->source_language,
            'status' => 'processing',
            'received_at' => now(),
        ],
        [
            'input_text' => $text,
            'source_language' => $from->source_language,
            'target_language' => $from->target_language,
            'voice_tier' => $tier,
            'voice_name' => $from->voice_name,
            'tts_provider' => $from->tts_provider,
            'translate' => false,
            'duration_seconds' => $estimate['seconds'],
            'status' => 'processing',
            'dialect' => $dialect,
            'performance_style' => $from->performance_style,
            'style_prompt' => $from->style_prompt,
            'emotion' => $from->emotion,
            'keep_words' => true,
            'speed' => $from->speed ?? 1.0,
            'pitch' => $from->pitch ?? 0.0,
            'audio_effect' => $snapshot['audio_effect'] ?? null,
            'is_dialogue' => (bool) $from->is_dialogue,
            'dialogue_metadata' => $from->dialogue_metadata,
            'billed_to_pack' => $reservation['billed_to_pack'],
            'usage_period' => $reservation['period'],
        ],
    ));
    $job = $recorded['job'];
    $job->forceFill(['settings_snapshot' => array_merge((array) ($job->settings_snapshot ?? []), [MARK => $source === 'sample' ? 0 : (int) $source])])->save();

    try {
        GenerateAudioJob::dispatchSync((int) $job->id);
    } catch (Throwable $e) {
        echo '  The job stopped: '.$e::class."\n";
    }
    app(MemberUsageMeter::class)->failAndRefund((int) $job->id, GenerationMessage::stored('ui.backend.dashboard_voice_generation_failed_try_again'), ['processing']);
    $job->refresh();

    $ok = $job->status === 'done' && trim((string) $job->audio_path) !== '' && KeepWords::on($job);
    echo '  '.($ok ? 'MADE' : 'NOT MADE').': voice '.$job->id.', status '.$job->status.', '.(int) $job->duration_seconds.' s, switch '.(KeepWords::on($job) ? 'on' : 'off')
        .', audio '.(trim((string) $job->audio_path) !== '' ? 'saved' : 'none')."\n";
    if ($ok && $source !== 'sample') {
        echo '  Listen in the admin: voice '.$job->id.' (as written) beside voice '.$source." (what the member heard).\n";
    }
    $failed += $ok ? 0 : 1;
}

echo "\n".($failed === 0 ? 'DONE' : "FAILED: {$failed}")."\n";
exit($failed === 0 ? 0 : 1);
