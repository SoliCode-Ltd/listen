<?php

namespace App\Jobs;

use App\Exceptions\TranslationFailedException;
use App\Models\ApiKeyUsage;
use App\Models\AudioGeneration;
use App\Models\ClonedVoice;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\TtsLog;
use App\Models\TextItem;
use App\Models\UsageCounter;
use App\Services\Api\ApiUsageMeter;
use App\Services\GenerationErrorRecorder;
use App\Services\Billing\CharPackService;
use App\Services\Billing\MemberUsageMeter;
use App\Services\BlockedGenerationLogger;
use App\Services\ContentSafety\ContentRefusedException;
use App\Services\ContentSafety\TextContentCheck;
use App\Services\PlanAccessService;
use App\Services\ProfanityFilter;
use App\Services\TranslationService;
use App\Services\Tts\GeminiKeysOutException;
use App\Services\Tts\PremiumVoiceUnavailableException;
use App\Services\TtsService;
use App\Services\VoiceCloningService;
use App\Services\VoiceDesignService;
use App\Support\AudioDuration;
use App\Support\AudioEffects;
use App\Support\CreditPeriod;
use App\Support\Credits;
use App\Support\DialogueScript;
use App\Support\DialogueSpeakers;
use App\Support\GeminiSpend;
use App\Support\GenerationMessage;
use App\Support\HiddenAudio;
use App\Support\KeepWords;
use App\Support\MinuteWait;
use App\Support\Pronunciations;
use App\Support\SpeechText;
use App\Support\Tashkeel\AutoReadings;
use App\Support\UsageEstimator;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use App\Support\VoiceCatalog;
use App\Support\VoiceTier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class GenerateAudioJob implements ShouldQueue
{
    use Queueable;

    /** @var array<int, string> */
    private const PERFORMANCE_STYLE_VALUES = [
        'neutral',
        'educational',
        'commercial',
        'promo',
        'podcast',
        'assistant',
        'narrative',
        'comedic',
        'corporate',
        'conversational',
        'inspirational',
        'cinematic',
        'documentary',
        'storytelling',
        'ad_style',
        'news',
        'sports_commentator',
        'meditation',
        'audiobook',
        'children_story',
        'radio_host',
    ];

    /** @var array<int, string> */
    private const EMOTION_VALUES = [
        'neutral',
        'warm',
        'sad',
        'excited',
        'formal',
        'calm',
        'angry',
        'hopeful',
        'serious',
        'playful',
        'mysterious',
        'confident',
    ];

    public int $tries = 3;
    public int $timeout = 150;

    /** Time a voice made after the reply may take: the stuck-generation sweep fails one still running after 30 minutes anyway. */
    private const AFTER_RESPONSE_SECONDS = 1800;

    /** Of which a dialogue may wait for the speech keys' limit for the minute, in all (App\Support\MinuteWait). */
    private const WAITS_AFTER_RESPONSE = 1200;

    /** Memory a voice made after the reply may use: the longest texts are close to an hour of audio. */
    private const AFTER_RESPONSE_MEMORY = '1024M';

    public function __construct(public int $audioGenerationId)
    {
    }

    /**
     * Texts this long, and dialogues that take long (DialogueSpeakers::takesLong()), are
     * made after the reply (listen.audio.force_async_chars; 0 makes every text in the request).
     */
    public static function runsAfterResponse(int $chars, bool $takesLong = false): bool
    {
        $fromChars = max(0, (int) config('listen.audio.force_async_chars', 2500));

        return $fromChars > 0 && ($chars >= $fromChars || $takesLong);
    }

    /**
     * Makes a member's voice after the reply has been sent, in this same PHP
     * process (the studio and the extension, for long texts): the member is
     * answered at once and checks on it, the web server's time limit never cuts
     * it short, and no queue worker is needed (none is sure to run on the
     * servers). A failure is failed and refunded as in the request; a process
     * that dies is left to the stuck-generation sweep.
     */
    public static function runAfterResponse(int $audioGenerationId): void
    {
        $seconds = self::AFTER_RESPONSE_SECONDS;
        $memory = self::AFTER_RESPONSE_MEMORY;

        dispatch(function () use ($audioGenerationId, $seconds, $memory): void {
            // Nobody waits on the request any more: a closed tab must not stop a paid generation.
            ignore_user_abort(true);
            $limit = (int) ini_get('max_execution_time');
            if ($limit > 0 && $limit < $seconds && function_exists('set_time_limit')) {
                @set_time_limit($seconds);
            }
            // The web server allows less memory than the queue worker (no limit).
            GenerateAudioJob::raiseMemoryLimit($memory);
            app()->instance(MinuteWait::class, new MinuteWait((int) config('services.gemini_tts.dialogue_minute_wait_seconds', 75), self::WAITS_AFTER_RESPONSE));

            try {
                GenerateAudioJob::dispatchSync($audioGenerationId);
            } catch (\Throwable) {
                // Failed and refunded by the job itself: a run in this process is its last try.
            } finally {
                app()->forgetInstance(MinuteWait::class);
            }

            // One the job's own error handling never reached is failed and refunded here, exactly once.
            app(MemberUsageMeter::class)->failAndRefund($audioGenerationId, GenerationMessage::stored('ui.backend.dashboard_voice_generation_failed_try_again'), ['processing']);
        })->afterResponse();
    }

    /**
     * Raises this process's memory limit to $limit when it is lower. It never
     * lowers it, and leaves "no limit" (-1) alone.
     */
    public static function raiseMemoryLimit(string $limit): void
    {
        $current = @ini_parse_quantity((string) ini_get('memory_limit'));
        if ($current === -1 || $current >= @ini_parse_quantity($limit)) {
            return;
        }

        @ini_set('memory_limit', $limit);
    }

    public function handle(TranslationService $translationService, TtsService $ttsService): void
    {
        // Locked, so a stuck-generation sweep cannot fail it while it starts.
        $generation = DB::transaction(function (): ?AudioGeneration {
            $generation = AudioGeneration::query()->whereKey($this->audioGenerationId)->lockForUpdate()->first();
            // A generation that failed has had its credits given back (perhaps by a
            // sweep): it is never made again, so a late retry cannot deliver it unpaid.
            if (! $generation || in_array($generation->status, ['done', 'failed'], true)) {
                return null;
            }

            // Touched even when it was left "processing" by a try that died, so the
            // sweep's clock starts again with each try.
            $generation->fill([
                'status' => 'processing',
                'error_message' => null,
            ])->touch();

            return $generation;
        });
        if (! $generation) {
            return;
        }

        // What Google bills for this try: the translation, the dialect rewrite and every
        // speech request, retries and retakes included (App\Support\GeminiSpend).
        $spend = GeminiSpend::start();
        $spendSaved = false;
        try {
            $reserved = $this->reservedUsage($generation);

            // Read before anything is spoken, for every member and every way in (the studio,
            // the app, the extension, the developer API, an AI app): a text Listen does not
            // make a voice of stops here, with nothing charged.
            $this->checkContent($generation);

            // A dialogue's speakers' names are labels, not words to say: they are found as they
            // were typed, written one way, and never translated.
            $speakers = $generation->is_dialogue ? array_map('strval', array_column((array) (($generation->dialogue_metadata ?? [])['speakers'] ?? []), 'name')) : [];
            $translated = fn (string $text): string => $translationService->maybeTranslate(
                $text,
                $generation->source_language ?? 'en',
                $generation->target_language,
                (bool) $generation->translate,
            );
            if ($speakers !== [] && $generation->translate) {
                // Turn by turn, so no name is ever translated: asked for together, then read from there.
                $translationService->prefetch(array_column(DialogueScript::turns((string) $generation->input_text, $speakers), 'text'), $generation->source_language ?? 'en', $generation->target_language);
            }
            $textForSpeech = match (true) {
                $speakers === [] => $translated((string) $generation->input_text),
                (bool) $generation->translate => DialogueScript::mapWords((string) $generation->input_text, $speakers, $translated),
                default => DialogueScript::canonical((string) $generation->input_text, $speakers),
            };

            // What the voice reads: abbreviations written out, then the member's own pronunciations
            // (App\Support\SpeechText::forVoice). Their text stays as they wrote it, for the history
            // and for what they are charged.
            $forVoice = SpeechText::forVoice($textForSpeech, $generation->target_language, $generation->user_id ? (int) $generation->user_id : null, $speakers);
            $spokenText = $forVoice['text'];
            $keepAsWritten = $forVoice['keep'];
            // The member's own words changed what the voice reads: that text is read too, by the
            // word list first (joined letters can build a listed word: «ك» + «س»), then the reader.
            if ($keepAsWritten !== []) {
                $this->checkSpokenWords($generation, $spokenText, $textForSpeech);
                $this->checkSpokenContent($generation, $spokenText);
            }

            // Use advanced synthesis with plan-aware routing
            $planAccessService = app(PlanAccessService::class);
            $plan = $generation->user_id ? $planAccessService->resolveAccessPlanForUserId((int) $generation->user_id) : null;

            $requestedTier = VoiceTier::normalize((string) ($generation->voice_tier ?: VoiceTier::STANDARD));
            $studioOptions = $this->sanitizeStudioOptionsForTier($requestedTier, [
                'dialect' => $generation->dialect,
                'performance_style' => $generation->performance_style,
                'style_prompt' => $generation->style_prompt,
                'emotion' => $generation->emotion ?? 'neutral',
                'speed' => $generation->speed ?? 1.0,
                'pitch' => $generation->pitch ?? 0.0,
            ], $plan);
            // The variety's own fixed spellings, for every member whatever their saved words
            // (App\Support\SpeechText::forDialect): «جهال» in an Iraqi voice is written «جُهال».
            $memberWords = $keepAsWritten;
            $inDialect = SpeechText::forDialect(
                $spokenText,
                $studioOptions['dialect'] ?? null,
                $speakers,
                $requestedTier !== VoiceTier::STANDARD && $generation->is_dialogue
                    ? array_column((array) (($generation->dialogue_metadata ?? [])['speakers'] ?? []), 'dialect', 'name')
                    : [],
            );
            $spokenText = $inDialect['text'];
            $keepAsWritten = array_values(array_unique(array_merge($keepAsWritten, $inDialect['keep'])));
            // "Keep my words exactly": the script is read as written, in the chosen accent (App\Support\KeepWords).
            $keepWords = KeepWords::on($generation);
            // A dialogue is spoken by its speakers, whatever voice is chosen beside it: a designed or
            // cloned voice chosen there used to read every speaker's lines itself, names included.
            $isDialogue = $requestedTier !== VoiceTier::STANDARD && $generation->is_dialogue && $speakers !== [];
            // === Cloned voice detection ===
            // If voice_name is "cloned_{id}", use VoiceCloningService for synthesis
            // instead of the normal TTS routing pipeline.
            $isClonedVoice = ! $isDialogue && str_starts_with((string) $generation->voice_name, 'cloned_');
            // A designed voice ("designed_{id}", App\Support\VoiceDesign) is spoken the same way,
            // on the one key whose project holds it.
            $designedVoiceId = $isDialogue ? null : DesignedVoice::idFromKey($generation->voice_name);
            // Only a dialogue waits for the keys' next minute; on the queue, within the worker's time.
            if (! $isDialogue) {
                app()->forgetInstance(MinuteWait::class);
            } elseif ($this->job !== null && $this->job->getConnectionName() !== 'sync') {
                $wait = (int) config('services.gemini_tts.dialogue_minute_wait_seconds', 75);
                app()->instance(MinuteWait::class, new MinuteWait($wait, $wait));
            }
            $audio = null;

            if ($designedVoiceId !== null) {
                $designedVoice = DesignedVoice::query()->saved()
                    ->whereKey($designedVoiceId)
                    ->where('user_id', $generation->user_id)
                    ->first();
                if (! $designedVoice || ! VoiceDesign::allows($designedVoice->user, $plan)) {
                    throw new \RuntimeException('Designed voice not found, or not on this plan.');
                }

                $voiceCloningService = app(VoiceCloningService::class);
                $spokenText = $voiceCloningService->speakableText(
                    $spokenText,
                    KeepWords::rewriteDialect($keepWords, $studioOptions['dialect'] ?? null),
                    $keepAsWritten,
                );
                // The accent is part of the design: the direction carries only the delivery.
                $audio = app(VoiceDesignService::class)->synthesize(
                    $designedVoice,
                    $spokenText,
                    trim($voiceCloningService->deliveryStyle(
                        null,
                        (string) ($studioOptions['performance_style'] ?? 'neutral'),
                        (string) ($studioOptions['emotion'] ?? 'neutral'),
                        $studioOptions['style_prompt'] ?? null,
                        (float) ($studioOptions['speed'] ?? 1),
                        (float) ($studioOptions['pitch'] ?? 0),
                    ).' '.Pronunciations::direction($spokenText, $keepAsWritten).' '.KeepWords::direction($keepWords)),
                );
            } elseif ($isClonedVoice) {
                $clonedVoiceId = (int) str_replace('cloned_', '', $generation->voice_name);
                $clonedVoice = ClonedVoice::where('id', $clonedVoiceId)
                    ->where('user_id', $generation->user_id)
                    ->ready()
                    ->first();

                if (! $clonedVoice || ! VoiceCloningAccess::allows($clonedVoice->user, $plan)) {
                    throw new \RuntimeException('Cloned voice not found or not ready.');
                }

                $voiceCloningService = app(VoiceCloningService::class);
                $spokenText = $voiceCloningService->speakableText(
                    $spokenText,
                    KeepWords::rewriteDialect($keepWords, $studioOptions['dialect'] ?? null),
                    $keepAsWritten,
                );
                // Any of the site's keys with room today (each keeps its own copy of the voice).
                $audio = $voiceCloningService->synthesizeForVoice(
                    $clonedVoice,
                    $spokenText,
                    trim($voiceCloningService->deliveryStyle(
                        $studioOptions['dialect'] ?? null,
                        (string) ($studioOptions['performance_style'] ?? 'neutral'),
                        (string) ($studioOptions['emotion'] ?? 'neutral'),
                        $studioOptions['style_prompt'] ?? null,
                        (float) ($studioOptions['speed'] ?? 1),
                        (float) ($studioOptions['pitch'] ?? 0),
                    ).' '.Pronunciations::direction($spokenText, $keepAsWritten).' '.KeepWords::direction($keepWords)),
                );
            } else {
                $voiceMeta = VoiceCatalog::voiceMeta($generation->voice_name);

                $voiceOptions = [
                    'voice_name' => $generation->voice_name,
                    'provider' => $generation->tts_provider ?: VoiceCatalog::providerForName($generation->voice_name),
                    'tier' => $requestedTier,
                    'gender' => $voiceMeta['gender'] ?? null,
                    'performance_style' => $studioOptions['performance_style'],
                    'style' => $studioOptions['performance_style'],
                    'style_prompt' => $studioOptions['style_prompt'],
                    'dialect' => $studioOptions['dialect'],
                    'emotion' => $studioOptions['emotion'],
                    'speed' => $studioOptions['speed'],
                    'pitch' => $studioOptions['pitch'],
                    // The studio and the extension: the same text made again is a new take.
                    // A developer API request may still get the saved copy.
                    'fresh_take' => $generation->api_key_id === null,
                    'pronounce' => $keepAsWritten,
                    // The member's own words (never the variety's fixed spellings): each mark's sound is told too.
                    'pronounce_sounds' => $generation->is_dialogue ? [] : $memberWords,
                    // The automatic pronunciation step, where it is switched on for this member
                    // (App\Support\Tashkeel\AutoReadings): the premium voice applies it within its scope.
                    'auto_readings' => AutoReadings::allowsMember($generation->user_id ? (int) $generation->user_id : null),
                ] + ($keepWords ? [KeepWords::KEY => true] : []);

                if ($isDialogue) {
                    $voiceOptions['speakers'] = DialogueSpeakers::cast(
                        $generation->dialogue_metadata['speakers'],
                        $generation->target_language,
                        $requestedTier,
                        is_string($voiceOptions['provider']) ? $voiceOptions['provider'] : null,
                        $generation->user,
                        $plan,
                    );
                }

                $audio = $ttsService->synthesizeAdvanced(
                    $spokenText,
                    $generation->target_language,
                    $voiceOptions,
                    $plan,
                    (int) $generation->user_id,
                );
            }

            // What the automatic step did, and the text as the voice read it with its marks.
            $autoReadings = is_array($audio['auto_readings'] ?? null) ? $audio['auto_readings'] : null;
            if (is_string($autoReadings['text'] ?? null)) {
                $spokenText = $autoReadings['text'];
            }

            $actualEstimate = UsageEstimator::estimate($textForSpeech, $requestedTier, (float) ($studioOptions['speed'] ?? 1.0), $studioOptions);
            // The real length of the saved file; the provider's figure is only a guess from the text.
            // Measured before any effect, so an echo's tail is never charged.
            $measuredSeconds = AudioDuration::wholeSeconds(AudioDuration::ofStoredFile($audio['audio_path'] ?? null));

            // A sound environment for the whole recording, added to a copy of the clean voice.
            $effect = (string) (($generation->settings_snapshot ?? [])['audio_effect'] ?? '');
            $effectNotAdded = false;
            if ($effect !== '' && ! empty($audio['audio_path'])) {
                $effected = AudioEffects::apply((string) $audio['audio_path'], $effect);
                if ($effected !== null) {
                    // Nothing plays the clean take now, and it would stay at an address of its
                    // own: it goes, as in the demo. The speech cache's copy is shared, so it stays.
                    if (! str_starts_with((string) $audio['audio_path'], 'audio/cache/')) {
                        Storage::disk('public')->delete((string) $audio['audio_path']);
                    }
                    $audio['audio_path'] = $effected;
                } else {
                    // The member gets the clean voice (charged the same) and is told so.
                    $effectNotAdded = true;
                }
            }
            // Charged only for a voice the member can play: a file that was never
            // saved (or was saved empty) fails the generation, which gives the credits back.
            if (! self::audioIsSaved($audio['audio_path'] ?? null)) {
                throw new \RuntimeException('The voice file is missing or empty ('.($audio['audio_path'] ?? 'no path').').');
            }
            $actualSeconds = $measuredSeconds ?? (int) ($audio['duration_seconds'] ?? $actualEstimate['seconds']);
            $actualChars = $actualEstimate['chars'];
            // Members pay for the audio they got: 15 credits a second.
            $actualCredits = Credits::forSeconds($actualSeconds);

            // Done and charged together: a failure in between leaves neither, so a retry
            // never charges twice. A generation failed meanwhile (swept as stuck, its
            // credits already given back) is not delivered or charged.
            $spend->stop();
            $settled = DB::transaction(function () use ($generation, $audio, $actualSeconds, $measuredSeconds, $actualChars, $actualCredits, $reserved, $effect, $effectNotAdded, $spokenText, $textForSpeech, $memberWords, $inDialect, $spend, $autoReadings): bool {
                $locked = AudioGeneration::query()->whereKey($generation->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'processing') {
                    return false;
                }

                $snapshot = (array) ($locked->settings_snapshot ?? []);
                if (! empty($audio['cache_path'])) {
                    // The speech cache's copy of this take (TtsService): deleted with the voice.
                    $snapshot['cache_copy'] = (string) $audio['cache_path'];
                }
                if (! empty($audio['pieces_check'])) {
                    // How the pieces of a long voice were checked, and how many were taken again (PieceCheck).
                    $snapshot['pieces_check'] = $audio['pieces_check'];
                }
                if ($spokenText !== $textForSpeech) {
                    // What the voice read when it differs from the text (pronunciations, abbreviations), for support.
                    $snapshot['spoken_text'] = mb_substr($spokenText, 0, 20000);
                }
                if ($memberWords !== []) {
                    // The member's own words were in it: a later reading (listen:recheck-unchecked-texts) reads that text too.
                    $snapshot['pronounce'] = array_slice($memberWords, 0, 50);
                }
                if ($inDialect['keep'] !== []) {
                    // The variety's own spellings written into it (ArabicDialects::SPELLINGS), for support.
                    $snapshot['dialect_spellings'] = array_slice($inDialect['keep'], 0, 50);
                }
                if ($autoReadings !== null) {
                    // The automatic step on this voice: words marked, what it took the text for, kept result or asked, time.
                    $snapshot['auto_readings'] = array_diff_key($autoReadings, ['text' => true]);
                }
                if ($effectNotAdded) {
                    // The history and the developer API read audio_effect as the voice's own,
                    // so a sound environment that could not be added is kept apart.
                    unset($snapshot['audio_effect']);
                    $snapshot['audio_effect_not_added'] = $effect;
                }

                $locked->update([
                    'audio_path' => $audio['audio_path'],
                    'duration_seconds' => $actualSeconds,
                    'duration_measured' => $measuredSeconds !== null,
                    'status' => 'done',
                    'error_message' => null,
                    // TTS telemetry
                    'tts_provider' => $audio['provider'] ?? null,
                    'tts_model' => $audio['model'] ?? null,
                    'tts_latency_ms' => $audio['latency_ms'] ?? null,
                    'tts_fallback_used' => $audio['fallback_used'] ?? false,
                    // Exact: what Google counted for this try and any before it, plus a
                    // standard voice's per-character price.
                    'tts_cost_estimate_usd' => round(GeminiSpend::spentBefore('audio_generations', $locked) + $spend->totalWith($audio), 6),
                    'billable_chars' => $actualChars,
                    'settings_snapshot' => $snapshot !== [] ? $snapshot : null,
                ] + $spend->columnsFor('audio_generations', $locked));

                $this->applyUsageDelta(
                    $locked,
                    0,
                    $actualCredits - $reserved['credits'],
                    $actualSeconds - $reserved['seconds'],
                );

                return true;
            });
            $spendSaved = true;
            if (! $settled) {
                // Not delivered, but Google billed it all the same.
                $this->keepSpend($generation, $spend);
                Log::info('A generation finished after it was failed; its audio was not delivered.', ['generation_id' => $generation->id]);

                return;
            }
            $generation->refresh();

            // Write TTS log entry
            $this->writeTtsLog($generation, $audio, 'success');

            if ($generation->text_item_id) {
                TextItem::whereKey($generation->text_item_id)->update(['status' => 'done']);
            }

            // The Listen app: "your voice is ready" for one that took a while. It never throws.
            app(\App\Services\Push\AppPush::class)->voiceReady($generation);
        } catch (\Throwable $e) {
            $spend->stop();
            // A try that failed was still billed for the requests Google answered.
            if (! $spendSaved) {
                $this->keepSpend($generation, $spend);
            }
            $sync = $this->connection === 'sync';
            // A refused text is refused again as it is: its first try is its last.
            $refused = $e instanceof ContentRefusedException;
            // Its last try: made inline (the dashboard), called directly, or out of tries on the queue.
            $final = $sync || $this->job === null || $this->attempts() >= $this->tries || $refused;
            $message = $this->failureMessage($generation, $e);

            if ($sync && $generation->api_key_id) {
                // A developer API request waiting for the file: failed now, and its credits
                // given back here, exactly once (the request does not refund it again).
                app(ApiUsageMeter::class)->failAndRefund((int) $generation->id, $message, ['processing']);
            } elseif ($final && ! $generation->api_key_id) {
                // A member's generation on its last try: failed and its credits given back
                // in one locked step, exactly once (failed(), the request and the stuck
                // sweep find it failed and give nothing back again).
                app(MemberUsageMeter::class)->failAndRefund((int) $generation->id, $message, ['processing']);
            } elseif ($refused) {
                // A developer API request made in the background: failed now too, rather than
                // after every try the queue would give it.
                app(ApiUsageMeter::class)->failAndRefund((int) $generation->id, $message, ['processing']);
            } else {
                // A queued job that will be tried again is not failed yet: it waits for the
                // next try. A developer API one always waits for failed(), which ends it and
                // gives its credits back in one locked step.
                DB::transaction(function () use ($generation): void {
                    $locked = AudioGeneration::query()->whereKey($generation->id)->lockForUpdate()->first();
                    if ($locked && $locked->status === 'processing') {
                        $locked->update(['status' => 'queued', 'error_message' => null]);
                    }
                });
            }
            $generation->refresh();

            // Not a failure of ours: it is in the admin's list of refused texts, not in the
            // error log, and it is not thrown again, so the queue does not try it again.
            if ($refused) {
                return;
            }

            // Log TTS failure telemetry
            $this->writeTtsLog($generation, [], 'failed', $e);

            // A sync run is not retried, so its first failure is the last.
            app(GenerationErrorRecorder::class)->audioGenerationFailed(
                $generation,
                $e,
                $this->attempts(),
                $sync || $this->job === null ? 1 : $this->tries,
                $message,
            );

            throw $e;
        } finally {
            $spend->stop();
            app()->forgetInstance(MinuteWait::class);
        }
    }

    /**
     * The reading of the text and the member's own direction (TextContentCheck). What it
     * found is kept on the voice: "unchecked" (the reader did not answer) still makes the
     * voice, and is read again within minutes (listen:recheck-unchecked-texts).
     */
    private function checkContent(AudioGeneration $generation): void
    {
        if (! TextContentCheck::enabled() || $generation->content_check === TextContentCheck::ALLOWED) {
            return;
        }

        $ruling = app(TextContentCheck::class)->check($generation->input_text, $generation->style_prompt);
        if (HiddenAudio::ready()) {
            $generation->forceFill(['content_check' => $ruling['verdict']])->saveQuietly();
        }

        if ($ruling['verdict'] === TextContentCheck::REFUSED) {
            app(BlockedGenerationLogger::class)->logFromContentCheck($generation, $ruling);

            throw new ContentRefusedException($ruling['category'], $ruling['reason']);
        }
    }

    /**
     * The word list (App\Services\ProfanityFilter) on the text the voice reads, when the
     * member's saved pronunciations changed it: a saved spelling joined to a letter of the
     * text can make a refused word the typed text never had. Refused like a typed text that
     * has one, whether or not the content reader is on. A word already in the text before
     * the member's words (a translation) is not theirs, and stays as it was.
     */
    private function checkSpokenWords(AudioGeneration $generation, string $spokenText, string $textForSpeech): void
    {
        $words = app(ProfanityFilter::class);
        $match = $words->firstMatch($spokenText);
        if ($match === null || $words->containsProfanity($textForSpeech)) {
            return;
        }
        if (HiddenAudio::ready()) {
            $generation->forceFill(['content_check' => TextContentCheck::REFUSED])->saveQuietly();
        }
        app(BlockedGenerationLogger::class)->logFromContentCheck($generation, ['category' => 'words'], false, $spokenText, $match);

        throw new ContentRefusedException('words', 'A refused word in the text the voice reads.');
    }

    /**
     * The text the voice reads, when the member's saved pronunciations changed it
     * (App\Support\Pronunciations): read like the typed text, even when that one was
     * already allowed, and refused the same way. An unchecked reading marks the voice
     * "unchecked", so it is read again within minutes (listen:recheck-unchecked-texts).
     */
    private function checkSpokenContent(AudioGeneration $generation, string $spokenText): void
    {
        if (! TextContentCheck::enabled()) {
            return;
        }

        $ruling = app(TextContentCheck::class)->check($spokenText, $generation->style_prompt);
        if ($ruling['verdict'] !== TextContentCheck::ALLOWED && HiddenAudio::ready()) {
            $generation->forceFill(['content_check' => $ruling['verdict']])->saveQuietly();
        }

        if ($ruling['verdict'] === TextContentCheck::REFUSED) {
            app(BlockedGenerationLogger::class)->logFromContentCheck($generation, $ruling, false, $spokenText);

            throw new ContentRefusedException($ruling['category'], $ruling['reason']);
        }
    }

    /**
     * A failed try's spend, added to the row (what earlier tries spent stays).
     */
    private function keepSpend(AudioGeneration $generation, GeminiSpend $spend): void
    {
        if (! GeminiSpend::canStore('audio_generations')) {
            return;
        }

        try {
            DB::transaction(function () use ($generation, $spend): void {
                $locked = AudioGeneration::query()->whereKey($generation->id)->lockForUpdate()->first();
                if ($locked) {
                    $locked->forceFill([
                        'tts_cost_estimate_usd' => round(GeminiSpend::spentBefore('audio_generations', $locked) + $spend->cost(), 6),
                    ] + $spend->columnsFor('audio_generations', $locked))->saveQuietly();
                }
            });
        } catch (\Throwable $e) {
            Log::warning('The spend of a failed generation was not saved.', ['generation_id' => $generation->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * What the member is told, kept in English as the developer API shows it
     * (the studio and the extension show it in the member's language, with
     * GenerationMessage). Only a passing overload promises a minute: a limit
     * on our side that lasts (the spending cap, every key out for the day, the
     * site's daily ceiling) is said plainly, with no wait promised, and text the
     * engine will not read asks for other wording.
     */
    private function failureMessage(AudioGeneration $generation, \Throwable $e): string
    {
        if ($e instanceof ContentRefusedException) {
            return GenerationMessage::stored('ui.backend.generation_content_refused');
        }
        if ($e instanceof TranslationFailedException) {
            return $e->getMessage();
        }
        // A cloned or designed voice has no other engine to fall back on (a dialogue is
        // spoken by its speakers, not by the voice chosen beside it).
        if (! $generation->is_dialogue && (str_starts_with((string) $generation->voice_name, 'cloned_') || DesignedVoice::isKey($generation->voice_name))) {
            if ($e instanceof GeminiKeysOutException) {
                return GenerationMessage::stored(DesignedVoice::isKey($generation->voice_name) ? 'ui.backend.designed_voices_our_limit' : 'ui.backend.cloned_voices_our_limit');
            }
            if (preg_match('/rate limit|quota|RESOURCE_EXHAUSTED|\b429\b/i', $e->getMessage())) {
                return GenerationMessage::stored('ui.backend.premium_voices_busy');
            }
        }
        // An HD voice is never swapped for a standard one: the member is told
        // whether the premium engine is busy, held back by a limit on our side,
        // or would not read the text (and that nothing is charged).
        if ($e instanceof PremiumVoiceUnavailableException) {
            return GenerationMessage::stored(match ($e->reason) {
                PremiumVoiceUnavailableException::OUR_LIMIT => 'ui.backend.premium_voices_our_limit',
                PremiumVoiceUnavailableException::TEXT_REFUSED => 'ui.backend.premium_text_refused',
                default => 'ui.backend.premium_voices_busy',
            });
        }

        return GenerationMessage::stored('ui.backend.dashboard_voice_generation_failed_try_again');
    }

    /**
     * Write a TTS telemetry log entry.
     */
    private function writeTtsLog(AudioGeneration $generation, array $result, string $status, ?\Throwable $error = null): void
    {
        try {
            // Determine failure reason: explicit fallback_reason, or error message
            $failureReason = $result['fallback_reason'] ?? null;
            if ($error) {
                $failureReason = mb_substr($error->getMessage(), 0, 500);
            }

            TtsLog::create([
                'user_id' => $generation->user_id,
                'audio_generation_id' => $generation->id,
                'provider' => $result['provider'] ?? 'unknown',
                'model' => $result['model'] ?? null,
                'routing_mode' => $result['routing_mode'] ?? config('listen.tts.mode', 'legacy'),
                'plan_slug' => $result['plan_slug'] ?? null,
                'target_language' => $generation->target_language,
                'char_count' => $result['char_count'] ?? $generation->billable_chars ?? 0,
                'latency_ms' => $result['latency_ms'] ?? null,
                'cost_estimate_usd' => $result['cost_estimate_usd'] ?? null,
                'fallback_used' => $result['fallback_used'] ?? false,
                'failure_reason' => $failureReason,
                'status' => $status,
            ]);
        } catch (\Throwable $logError) {
            Log::warning('Failed to write TTS log entry', [
                'generation_id' => $generation->id,
                'error' => $logError->getMessage(),
            ]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        $generation = AudioGeneration::find($this->audioGenerationId);
        if (! $generation || $generation->status === 'done') {
            return;
        }

        $message = $e ? $this->failureMessage($generation, $e) : GenerationMessage::stored('ui.backend.dashboard_voice_generation_failed_try_again');

        // A developer API generation is failed and refunded in one locked step, so
        // a request, this hook and the stuck-generation sweep never all refund it.
        if ($generation->api_key_id) {
            if ($this->connection !== 'sync') {
                app(ApiUsageMeter::class)->failAndRefund((int) $generation->id, $message);
            }
            if (! $e || $e instanceof MaxAttemptsExceededException || $e instanceof TimeoutExceededException) {
                app(GenerationErrorRecorder::class)->audioGenerationFailed(
                    $generation->refresh(),
                    $e ?? new \RuntimeException('The generation job failed without an error.'),
                    $this->tries,
                    $this->tries,
                    $message,
                );
            }

            return;
        }

        // Failed and its credits given back in one locked step, only when it was
        // still queued or running: one that handle(), the request or the stuck
        // sweep already failed (and refunded) is never refunded again.
        app(MemberUsageMeter::class)->failAndRefund((int) $generation->id, $message);

        // Failures thrown from handle() are recorded there; a timeout or a
        // worker killed mid-run only ever reaches this point.
        if (! $e || $e instanceof MaxAttemptsExceededException || $e instanceof TimeoutExceededException) {
            app(GenerationErrorRecorder::class)->audioGenerationFailed(
                $generation->refresh(),
                $e ?? new \RuntimeException('The generation job failed without an error.'),
                $this->tries,
                $this->tries,
                $generation->error_message,
            );
        }
    }

    /**
     * What the request reserved when the generation was queued: the estimate
     * from the text, unless it kept what it reserved (the real length is only
     * known once it is done).
     *
     * @return array{credits:int,seconds:int}
     */
    private function reservedUsage(AudioGeneration $generation): array
    {
        $reservation = MemberUsageMeter::reservationOf($generation);

        return [
            'credits' => $reservation['credits'],
            'seconds' => $reservation['seconds'],
        ];
    }

    /** The voice file is on the public disk, with something in it. */
    private static function audioIsSaved(mixed $path): bool
    {
        if (! is_string($path) || trim($path) === '') {
            return false;
        }
        $disk = Storage::disk('public');

        return $disk->exists($path) && (int) $disk->size($path) > 0;
    }

    private function usagePeriod(AudioGeneration $generation): string
    {
        return CreditPeriod::ofGeneration($generation);
    }

    private function applyUsageDelta(AudioGeneration $generation, int $requestsDelta, int $charsDelta, int $secondsDelta): void
    {
        if ($requestsDelta === 0 && $charsDelta === 0 && $secondsDelta === 0) {
            return;
        }

        $userId = (int) $generation->user_id;
        $periodYm = $this->usagePeriod($generation);

        // A developer API generation also counts against its key's own monthly budget.
        if ($generation->api_key_id) {
            ApiKeyUsage::apply((int) $generation->api_key_id, $periodYm, $requestsDelta, $charsDelta);
        }

        // Pack characters were spent from the pack, so the correction goes there too.
        if ($generation->billed_to_pack) {
            app(CharPackService::class)->adjust($userId, $charsDelta);

            return;
        }

        DB::transaction(function () use ($userId, $periodYm, $requestsDelta, $charsDelta, $secondsDelta) {
            $counter = UsageCounter::query()
                ->where('user_id', $userId)
                ->where('period_ym', $periodYm)
                ->lockForUpdate()
                ->first();

            if (! $counter) {
                $counter = UsageCounter::create([
                    'user_id' => $userId,
                    'period_ym' => $periodYm,
                    'total_minutes' => 0,
                    'total_seconds' => 0,
                    'total_chars' => 0,
                    'total_requests' => 0,
                ]);
            }

            $nextSeconds = max(0, (int) $counter->total_seconds + $secondsDelta);

            $counter->update([
                'total_requests' => max(0, (int) $counter->total_requests + $requestsDelta),
                'total_chars' => max(0, (int) $counter->total_chars + $charsDelta),
                'total_seconds' => $nextSeconds,
                'total_minutes' => UsageCounter::minutesFor($nextSeconds),
            ]);
        });
    }

    /**
     * @param  array{dialect:mixed,performance_style:mixed,style_prompt:mixed,emotion:mixed,speed:mixed,pitch:mixed}  $options
     * @return array{dialect:?string,performance_style:string,style_prompt:?string,emotion:string,speed:float,pitch:float}
     */
    private function sanitizeStudioOptionsForTier(string $tier, array $options, ?Plan $plan = null): array
    {
        $normalizedTier = VoiceTier::normalize($tier);

        if ($normalizedTier === VoiceTier::STANDARD) {
            return [
                'dialect' => null,
                'performance_style' => 'neutral',
                'style_prompt' => null,
                'emotion' => 'neutral',
                'speed' => 1.0,
                'pitch' => 0.0,
            ];
        }

        $performanceStyle = isset($options['performance_style']) && is_string($options['performance_style'])
            ? trim($options['performance_style'])
            : '';
        $emotion = isset($options['emotion']) && is_string($options['emotion'])
            ? trim($options['emotion'])
            : '';

        // Backward compatibility for old records that stored style in emotion.
        if ($performanceStyle === '' && in_array($emotion, self::PERFORMANCE_STYLE_VALUES, true) && ! in_array($emotion, self::EMOTION_VALUES, true)) {
            $performanceStyle = $emotion;
            $emotion = 'neutral';
        }

        // Style prompt is only allowed if the plan permits it (custom_prompt_enabled)
        $stylePrompt = null;
        if ($plan === null || (bool) ($plan->custom_prompt_enabled ?? false)) {
            $stylePrompt = isset($options['style_prompt']) && is_string($options['style_prompt'])
                ? trim($options['style_prompt']) ?: null
                : null;
        }

        return [
            'dialect' => isset($options['dialect']) && is_string($options['dialect']) ? trim($options['dialect']) ?: null : null,
            'performance_style' => $performanceStyle !== '' ? $performanceStyle : 'neutral',
            'style_prompt' => $stylePrompt,
            'emotion' => $emotion !== '' ? $emotion : 'neutral',
            'speed' => isset($options['speed']) ? (float) $options['speed'] : 1.0,
            'pitch' => isset($options['pitch']) ? (float) $options['pitch'] : 0.0,
        ];
    }
}
