<?php

namespace App\Support;

use App\Models\ClonedVoice;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Dialogue mode, shared by the studio queue and the demo: the form rules for the
 * speakers, the checks that a dialogue can really be voiced, and the speaker list
 * the speech request takes. A dialogue has no length limit of its own (only the
 * plan's per-request one): a long one is made in pieces split at speaker turns
 * (GeminiTtsProvider::dialoguePieces()), and one whose speakers differ in dialect, or
 * has a voice the member designed or cloned, turn by turn (synthesizeDialogueInTurns()).
 */
class DialogueSpeakers
{
    /** Turns read one by one that the reply still waits for. */
    private const TURNS_IN_REPLY = 8;

    /**
     * Turns read one by one that one recording may have. Each is a request to the speech keys,
     * whose requests for the day the whole site shares (a designed voice has one key, and a cloned one speaks on one at a time):
     * this many is about what the longest single-voice text takes.
     */
    public const MOST_TURNS = 60;

    public const DIALECT_PATTERN = '/^[a-z]{2}-[A-Za-z]{2}(-[A-Za-z]{2,3})?$/';

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'is_dialogue' => ['nullable', 'boolean'],
            'dialogue_speakers' => ['nullable', 'array', 'max:6'],
            'dialogue_speakers.*.name' => ['required_with:dialogue_speakers', 'string', 'max:50'],
            'dialogue_speakers.*.voice' => ['required_with:dialogue_speakers', 'string', 'max:100'],
            'dialogue_speakers.*.dialect' => ['nullable', 'string', 'max:12', 'regex:'.self::DIALECT_PATTERN],
        ];
    }

    /**
     * A dialogue needs premium voices, different speakers with voices they may use,
     * and a script in which at least two of them have a line ("Name: line"); otherwise
     * it would come out as one voice reading everything, names included.
     *
     * @param  array<int, mixed>  $speakers
     * @param  string|null  $language  the voices' language, to check that each voice is on sale in it
     * @param  User|null  $user  whose designed and cloned voices may speak, on $plan (none without a member)
     * @param  string|null  $dialect  the script's, for a speaker without their own
     */
    public static function ensureUsable(string $tier, array $speakers, string $script, string $scriptField = 'content', ?string $language = null, ?User $user = null, ?Plan $plan = null, ?string $dialect = null): void
    {
        if ($tier === VoiceTier::STANDARD) {
            throw ValidationException::withMessages(['is_dialogue' => __('ui.backend.dialogue_needs_hd')]);
        }

        $names = [];
        foreach ($speakers as $speaker) {
            $name = trim((string) data_get($speaker, 'name'));
            $voice = trim((string) data_get($speaker, 'voice'));
            if ($name !== '' && $voice !== '') {
                $names[] = $name;
            }
        }
        if (count($names) < 2 || count(array_unique(array_map('mb_strtolower', $names))) < count($names)) {
            throw ValidationException::withMessages(['dialogue_speakers' => __('ui.backend.dialogue_needs_two_speakers')]);
        }
        foreach ($speakers as $speaker) {
            if (! self::mayUse(trim((string) data_get($speaker, 'voice')), $user, $plan)) {
                throw ValidationException::withMessages(['dialogue_speakers' => __('ui.backend.dashboard_speaker_not_available')]);
            }
        }
        if ($language !== null && count(self::forSpeech($speakers, $language, $tier, VoiceCatalog::preferredProviderForTier($tier))) < count($speakers)) {
            throw ValidationException::withMessages(['dialogue_speakers' => __('ui.backend.dashboard_speaker_not_available')]);
        }

        $speaking = DialogueScript::speaking($script, $names);
        if (count($speaking) < 2) {
            $silent = array_values(array_diff($names, $speaking));
            throw ValidationException::withMessages([$scriptField => __($speaking === [] ? 'ui.backend.dialogue_needs_names' : 'ui.backend.dialogue_speaker_silent', ['name' => $silent[0]])]);
        }

        if (self::spokenInTurns($speakers, $dialect) && ($turns = self::readings($script, $names)) > self::MOST_TURNS) {
            throw ValidationException::withMessages([$scriptField => __('ui.backend.dialogue_too_many_turns', ['count' => $turns, 'max' => self::MOST_TURNS])]);
        }
    }

    /**
     * How many times a script read turn by turn asks for speech: once for each turn, and once
     * more where the mood changes inside it. Lines that follow each other in one voice and mood count once.
     *
     * @param  list<string>  $names
     */
    private static function readings(string $script, array $names): int
    {
        $count = 0;
        $last = null;
        foreach (DialogueScript::turns($script, $names) as $turn) {
            foreach (GeminiVocalTags::parts($turn['text'], true) as $part) {
                $reading = [$turn['speaker'], $part['cues']];
                $count += $reading === $last ? 0 : 1;
                $last = $reading;
            }
        }

        return $count;
    }

    /**
     * A studio voice, or a voice this member designed or cloned and may use on their plan.
     */
    private static function mayUse(string $voice, ?User $user, ?Plan $plan): bool
    {
        $designed = DesignedVoice::idFromKey($voice);
        if ($designed !== null) {
            return $user !== null && VoiceDesign::allows($user, $plan)
                && DesignedVoice::query()->ownedBy((int) $user->id)->saved()->whereKey($designed)->exists();
        }

        $cloned = ClonedVoice::idFromKey($voice);
        if ($cloned !== null) {
            return $user !== null && VoiceCloningAccess::allows($user, $plan)
                && ClonedVoice::query()->ownedBy((int) $user->id)->ready()->whereKey($cloned)->exists();
        }

        return ! str_starts_with($voice, 'cloned_') && ! DesignedVoice::isKey($voice);
    }

    /** The language a dialogue is written in, whatever letters its speakers' names and its tags (<ضحكة>, [هادئ]) have. */
    public static function language(string $script, mixed $speakers): string
    {
        $names = is_array($speakers) ? array_map(fn (mixed $speaker): string => trim((string) data_get($speaker, 'name')), array_values($speakers)) : [];

        if ($names === []) {
            return SpeechLanguages::detect($script);
        }
        $said = DialogueScript::words($script, $names);
        $words = (string) preg_replace('/<[^<>]{1,40}>|\[[^\[\]]{1,40}\]/u', ' ', $said);

        return SpeechLanguages::detect(preg_match('/\p{L}/u', $words) === 1 ? $words : $said);
    }

    /** A voice of the member's own, designed or cloned: it only speaks alone, on one speech key. */
    public static function isOwnVoice(?string $voice): bool
    {
        return DesignedVoice::isKey((string) $voice) || ClonedVoice::idFromKey($voice) !== null;
    }

    /**
     * The speakers for the speech request, every one of them: a dialogue that lost a
     * speaker (a voice since deleted, or no longer on the plan) fails, and its credits go
     * back, rather than come out in one voice.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function cast(mixed $rawSpeakers, string $targetLanguage, string $tier, ?string $provider, ?User $user = null, ?Plan $plan = null): array
    {
        $speakers = self::forSpeech($rawSpeakers, $targetLanguage, $tier, $provider);
        if (count($speakers) < 2 || count($speakers) < count((array) $rawSpeakers)) {
            throw new \RuntimeException('A speaker of the dialogue has no voice.');
        }
        foreach ($speakers as $speaker) {
            if (! self::mayUse((string) $speaker['voice_name'], $user, $plan)) {
                throw new \RuntimeException('A speaker of the dialogue has a voice that is not found, or not on this plan.');
            }
        }

        return $speakers;
    }

    /**
     * Whether each turn is read on its own: the speakers speak in different dialects
     * (one request drifts between them), or one is a voice the member designed or cloned
     * (which only speaks alone). $dialect is the script's, for a speaker without their own.
     *
     * @param  array<int, mixed>  $speakers  as forSpeech() gives them, or as the form sent them
     */
    public static function spokenInTurns(array $speakers, ?string $dialect): bool
    {
        $dialects = [];
        foreach ($speakers as $speaker) {
            if (self::isOwnVoice((string) (data_get($speaker, 'voice_name') ?? data_get($speaker, 'voice')))) {
                return true;
            }
            $dialects[trim((string) data_get($speaker, 'dialect')) ?: trim((string) $dialect)] = true;
        }

        return count($dialects) > 1;
    }

    /**
     * Whether a dialogue takes too long for the reply to wait (GenerateAudioJob::runsAfterResponse()):
     * many turns read or translated one by one, or a voice of the member's own, whose one key may have to wait
     * its minute out.
     *
     * @param  array<int, mixed>  $speakers
     */
    public static function takesLong(array $speakers, ?string $dialect, string $script, bool $translated = false): bool
    {
        if (! $translated && ! self::spokenInTurns($speakers, $dialect)) {
            return false;
        }
        foreach ($speakers as $speaker) {
            if (self::isOwnVoice((string) data_get($speaker, 'voice'))) {
                return true;
            }
        }

        return count(DialogueScript::turns($script, array_map(fn (mixed $speaker): string => trim((string) data_get($speaker, 'name')), $speakers))) > self::TURNS_IN_REPLY;
    }

    /**
     * The speakers as the speech request takes them: name, real voice name, gender
     * and, when set, their own dialect or accent (ar-SA, ar-EG-AL, en-GB).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forSpeech(mixed $rawSpeakers, string $targetLanguage, string $tier, ?string $provider): array
    {
        if (! is_array($rawSpeakers)) {
            return [];
        }

        $normalized = [];

        foreach ($rawSpeakers as $speaker) {
            if (! is_array($speaker)) {
                continue;
            }

            $name = trim((string) ($speaker['name'] ?? $speaker['id'] ?? 'Speaker'));
            $requestedVoice = trim((string) ($speaker['voice_name'] ?? $speaker['voice'] ?? ''));
            $voiceName = $requestedVoice;

            if (preg_match('/^voice_\d+$/', $requestedVoice) === 1) {
                $voiceName = VoiceCatalog::nameFromKeyForLanguageAndProvider(
                    $targetLanguage,
                    $requestedVoice,
                    $tier,
                    $provider,
                ) ?: (VoiceCatalog::nameFromKeyForLanguage($targetLanguage, $requestedVoice, $tier) ?? '');
            }

            if ($voiceName === '') {
                continue;
            }

            $meta = VoiceCatalog::voiceMeta($voiceName);
            $entry = [
                'name' => $name !== '' ? $name : 'Speaker',
                'voice_name' => $voiceName,
                'gender' => is_array($meta) ? ($meta['gender'] ?? null) : null,
            ];
            $dialect = trim((string) ($speaker['dialect'] ?? ''));
            if (preg_match(self::DIALECT_PATTERN, $dialect) === 1) {
                $entry['dialect'] = $dialect;
            }
            $normalized[] = $entry;
        }

        return $normalized;
    }
}
