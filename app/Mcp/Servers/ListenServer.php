<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\DeletePronunciation;
use App\Mcp\Tools\GetAccount;
use App\Mcp\Tools\GetSpeech;
use App\Mcp\Tools\GetTranscription;
use App\Mcp\Tools\GetVoiceOptions;
use App\Mcp\Tools\ListPronunciations;
use App\Mcp\Tools\ListSpeechHistory;
use App\Mcp\Tools\ListTranscriptions;
use App\Mcp\Tools\ListVoices;
use App\Mcp\Tools\SavePronunciation;
use App\Mcp\Tools\TextToSpeech;
use App\Mcp\Tools\TranscribeAudio;
use App\Models\ApiKey;
use App\Support\Api\ApiScopes;
use App\Support\Credits;
use App\Support\Pronunciations;
use App\Support\StudioFacts;
use Laravel\Mcp\Schema\Icon;
use Laravel\Mcp\Server;

/**
 * Listen's MCP server at https://<site>/mcp: AI assistants make speech, and
 * turn speech into text, for a member with their API key, through the developer API's own controllers
 * (the same voices, checks, credits and limits). Described for discovery by
 * App\Mcp\ServerCard.
 */
class ListenServer extends Server
{
    public const NAME = 'Listen';

    public const VERSION = '1.0.0';

    protected string $name = self::NAME;

    protected string $version = self::VERSION;

    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    public const TOOLS = [
        ListVoices::class,
        GetVoiceOptions::class,
        TextToSpeech::class,
        GetSpeech::class,
        ListSpeechHistory::class,
        TranscribeAudio::class,
        GetTranscription::class,
        ListTranscriptions::class,
        ListPronunciations::class,
        SavePronunciation::class,
        DeletePronunciation::class,
        GetAccount::class,
    ];

    protected array $tools = self::TOOLS;

    /** Speech to text's tools, offered once it is public (open to everyone, on a plan on sale). */
    public const SPEECH_TO_TEXT_TOOLS = [TranscribeAudio::class, GetTranscription::class, ListTranscriptions::class];

    /**
     * The saved pronunciations' tools, offered once the «النطق» button is on for everyone, and
     * before that to a member it is on for (each tool checks its own key too: PronunciationTool).
     */
    public const PRONUNCIATION_TOOLS = [ListPronunciations::class, SavePronunciation::class, DeletePronunciation::class];

    /**
     * The tools offered now: speech to text's only once it is public, and the saved
     * pronunciations' once they are on for everyone (or for this member).
     *
     * @return list<class-string>
     */
    public static function offeredTools(?int $userId = null): array
    {
        return array_values(array_diff(
            self::TOOLS,
            StudioFacts::speechToText() ? [] : self::SPEECH_TO_TEXT_TOOLS,
            Pronunciations::enabled() || ($userId !== null && Pronunciations::allowsMember($userId)) ? [] : self::PRONUNCIATION_TOOLS,
        ));
    }

    protected function boot(): void
    {
        $perSecond = Credits::PER_SECOND;
        $apiKey = request()->attributes->get('api_key');
        $userId = $apiKey instanceof ApiKey ? (int) $apiKey->user_id : null;
        $this->tools = self::offeredTools($userId);
        // Told only to a caller who has the tools: on for this member, and in the key's permissions.
        $pronunciations = $apiKey instanceof ApiKey && $apiKey->allows(ApiScopes::PRONUNCIATIONS_READ) && Pronunciations::allowsMember($userId) ? <<<'MD'


            The person can save how a word is said (a name, a brand, an Arabic word with its vowel marks). Listen then says it that way in every new recording, the ones made here included, so do not respell a saved word in the text.
            - list_pronunciations shows the saved words.
            - Call save_pronunciation only when the person asks to save or correct how a word is said: it changes all their future recordings. For Arabic, write the word with its vowel marks, on every letter for the most exact result.
            MD : '';
        $speechToText = StudioFacts::speechToText() ? <<<'MD'


            Listen also turns speech into text (speech to text), with who said what:
            1. Call transcribe_audio with a public link to the audio or video file. It answers at once with a transcription_id.
            2. Call get_transcription with that id until its status is completed (a minute for a short file, a few minutes for a long one). Ask for format "srt" or "vtt" for subtitles, or translate_to for another language.
            Speech to text uses the person's speech to text minutes (every second of the file), set by their plan and separate from the credits; get_account shows what is left.
            MD : '';

        $this->instructions = <<<MD
            Listen turns Arabic and English text into natural speech: studio voices, Arabic dialects (such as Egyptian, Saudi, Gulf, Levantine and Moroccan) and English accents, with emotions, delivery styles and dialogue between voices.

            To make speech:
            1. Call list_voices (filter by language and gender) and choose a voice. Its language must match the text. Every voice speaks any dialect or accent of its language, so do not search voices by dialect.
            2. If the person wants a dialect, accent, style, emotion or sound environment (a hall, a phone call, an old radio), find its code with get_voice_options. It also lists the file types the plan includes.
            3. Call text_to_speech with the text exactly as it should be spoken. It returns a link the person can play or download, for as many days as their plan keeps audio history: give them the link.
            4. A long text may still be in progress: call get_speech with its history_item_id until it is completed.

            Every recording uses the person's Listen credits ({$perSecond} credits per second of audio), the same balance as the web studio. Make only the speech the person asked for, and check get_account before a long or repeated job.{$speechToText}{$pronunciations}
            MD;
    }

    /**
     * The tools' names, as AI apps see them.
     *
     * @return list<string>
     */
    public static function toolNames(): array
    {
        return array_map(static fn (string $tool): string => app($tool)->name(), self::offeredTools());
    }

    /** @return list<Icon> */
    protected function icons(): array
    {
        return [Icon::from(url('/favicon.png'), 'image/png', ['192x192'])];
    }
}
