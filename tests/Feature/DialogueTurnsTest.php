<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\ClonedVoice;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\Voice;
use App\Services\Analytics\UsageInsights;
use App\Services\TranslationService;
use App\Services\Tts\GeminiKeyManager;
use App\Services\Tts\TtsRoutingService;
use App\Services\VoiceCloningService;
use App\Services\VoiceDesignService;
use App\Support\DialogueSpeakers;
use App\Support\MinuteWait;
use App\Support\ShareableAudio;
use App\Support\SpeakerVoices;
use App\Support\SpeechJoin;
use App\Support\SpeechLoudness;
use App\Support\VoiceCatalog;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A dialogue in two dialects, or with a voice the member designed: every turn is read by
 * its own speaker's voice, in its own dialect, and the recording holds them in order.
 * It used to be one request for both speakers (the dialects mixed), or, with a designed
 * voice chosen in the library, that voice alone reading everybody's lines.
 */
class DialogueTurnsTest extends TestCase
{
    use RefreshDatabase;

    private const LINES = [
        ['سلطان', 'هلا والله، كيف الحال اليوم؟'], ['منى', 'الحمد لله، وإنت عامل إيه؟'],
        ['سلطان', 'أبشرك كل شيء تمام.'], ['منى', 'طب كويس قوي.'],
        ['سلطان', 'وش رايك نبدأ الحلقة؟'], ['منى', 'يلا بينا، أنا جاهزة.'],
        ['سلطان', 'ضيفنا اليوم مميز.'], ['منى', 'آه، ومستنياه من بدري.'],
        ['سلطان', 'خلونا نرحب فيه.'], ['منى', 'أهلاً وسهلاً بيك.'],
    ];

    /** @var list<array{path: string, key: ?string, body: array<string, mixed>, voice: string, text: string, style: string}> */
    private array $spoken = [];

    /** @var array<string, int> the tone each voice answers with, in Hz */
    private array $tones = [];

    /** How many of a designed voice's requests meet the limit for the minute first. */
    private int $minuteLimits = 0;

    /** Requests a key answers in a minute (0: no limit), and those of this minute by key. */
    private int $perMinute = 0;

    /** @var array<string, int> */
    private array $asked = [];

    /** @var list<string> what the translator was asked for */
    private array $translated = [];

    /** A turn the engine refuses once, with a passing error of its own. */
    private string $failsOnce = '';

    /** How many requests a designed voice's key still takes today; null: no limit. */
    private ?int $leftToday = null;

    /** @var list<string> keys whose day is over for every voice */
    private array $outKeys = [];

    /** @var array<string, string> the one key that holds a voice */
    private array $livesOn = [];

    /** @var array<string, int> how often a key without the voice was asked for it */
    private array $askedInVain = [];

    /** @var array<string, int> how many answers a key still has today */
    private array $keyLeft = [];

    /** @var array<string, array{0: float, 1: int}> how long and how loud the take of a text comes back */
    private array $takes = [];

    /** Seconds of sound each answer holds. */
    private float $seconds = 1.0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Sleep::fake(syncWithCarbon: true);
        $this->seed(VoiceSeeder::class);
        SiteSetting::set('tts_mode', TtsRoutingService::MODE_HYBRID, 'tts');
        SiteSetting::set('voice_design_audience', VoiceDesign::AUDIENCE_EVERYONE);
        SiteSetting::set('voice_cloning_audience', VoiceCloningAccess::AUDIENCE_EVERYONE);
        SiteSetting::set('voice_cloning_enabled', '1');
        config([
            'services.gemini_tts.api_key' => '', 'services.gemini_tts.voice_retry_pause' => false,
            'services.gemini_tts.retry_pause_ms' => 0, 'services.gemini_tts.dialect_rewrite' => false,
            'listen.content_check.enabled' => false,
        ]);

        // Three speech keys, as the site has several; a designed voice lives on the first.
        $manager = \Mockery::mock(GeminiKeyManager::class)->makePartial();
        $manager->shouldReceive('getAllKeys')->andReturn(array_map(fn (int $n): array => ['key' => 'k'.$n, 'name' => 'GEMINI_TTS_API_KEY'.($n > 1 ? '_'.$n : ''), 'index' => $n], [1, 2, 3]));
        $this->app->instance(GeminiKeyManager::class, $manager);

        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $body = $request->data();
            if (str_contains($request->url(), 'translate.googleapis.com')) {
                $words = (string) ($body['q'] ?? '');
                $this->translated[] = $words;

                return Http::response([[['ترجمة '.count($this->translated), $words]], null, 'en']);
            }
            if ($this->failsOnce !== '' && str_contains((string) json_encode($body, JSON_UNESCAPED_UNICODE), $this->failsOnce)) {
                $this->failsOnce = '';

                return Http::response(['error' => ['code' => 500, 'message' => 'Internal error.', 'status' => 'INTERNAL']], 500);
            }
            if ($this->perMinute > 0 && (str_ends_with($path, '/interactions') || isset($body['generationConfig']['speechConfig']))) {
                $minute = ($request->header('x-goog-api-key')[0] ?? '').'|'.intdiv(now()->getTimestamp(), 60);
                $this->asked[$minute] = ($this->asked[$minute] ?? 0) + 1;
                if ($this->asked[$minute] > $this->perMinute) {
                    return Http::response(['error' => ['code' => 429, 'message' => 'Rate limit exceeded (limit: 10 requests per minute).', 'status' => 'RESOURCE_EXHAUSTED']], 429);
                }
            }
            $asks = $request->header('x-goog-api-key')[0] ?? '';
            foreach ($this->livesOn as $voice => $home) {
                if ($asks !== $home && str_contains((string) json_encode($body), '"'.$voice.'"')) {
                    $this->askedInVain[$asks] = ($this->askedInVain[$asks] ?? 0) + 1;

                    return Http::response(['error' => ['code' => 404, 'message' => 'Voice not found.', 'status' => 'NOT_FOUND']], 404);
                }
            }
            if (isset($this->keyLeft[$asks]) && $this->keyLeft[$asks]-- <= 0) {
                $this->outKeys[] = $asks;
            }
            if (in_array($asks, $this->outKeys, true)) {
                return Http::response(['error' => ['code' => 429, 'message' => 'Quota exceeded for metric: requests per day, limit: 100.', 'status' => 'RESOURCE_EXHAUSTED']], 429);
            }
            if (str_ends_with($path, '/interactions')) {
                if ($this->minuteLimits > 0) {
                    $this->minuteLimits--;

                    return Http::response(['error' => ['code' => 429, 'message' => 'Rate limit exceeded (limit: 10 requests per minute).', 'status' => 'RESOURCE_EXHAUSTED']], 429);
                }
                if ($this->leftToday !== null && $this->leftToday-- <= 0) {
                    return Http::response(['error' => ['code' => 429, 'message' => 'Quota exceeded for metric: requests per day, limit: 100.', 'status' => 'RESOURCE_EXHAUSTED']], 429);
                }
                $content = $body['input'][0]['content'][0];
                $audio = $this->answer($path, $request, (string) preg_match('/voice_[a-z0-9_]+/', (string) json_encode($body), $m) ? $m[0] : '?', $content['text'], $content['annotations'][0]['style'] ?? '');

                return Http::response(['steps' => [['type' => 'model_output', 'content' => [['type' => 'audio', 'data' => base64_encode($audio)]]]]]);
            }
            $speech = $body['generationConfig']['speechConfig'] ?? null;
            if ($speech === null) {
                return Http::response(['candidates' => [['content' => ['parts' => [['text' => '{}']]]]]]);
            }
            $part = $body['contents'][0]['parts'][0];
            $voice = $speech['voiceConfig'] ?? [];
            $audio = $this->answer($path, $request, $voice['prebuiltVoiceConfig']['voiceName'] ?? $voice['voice'] ?? 'BOTH', $part['text'], $part['speech_metadata']['style'] ?? '');

            return Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'audio/wav', 'data' => base64_encode($audio)]]]]]]]);
        });
    }

    public function test_two_dialects_are_read_turn_by_turn_each_in_its_own_voice_whatever_voice_the_library_has(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        $designed = $this->designed($member);

        foreach ([$sultan, $designed->voiceKey()] as $chosen) {
            $this->spoken = [];
            $generation = $this->make($member, $this->dialogue($sultan, $mona, ['voice_key' => $chosen]));

            $this->assertSame('done', $generation->status, (string) $generation->error_message);
            $this->assertEqualsCanonicalizing(array_column(self::LINES, 1), array_column($this->spoken, 'text'), 'every line once, without its name');
            $voices = [];
            foreach ($this->spoken as $turn) {
                $who = $this->speakerOf($turn['text']);
                $voices[$who][$turn['voice']] = true;
                $this->assertStringContainsString($who === 'سلطان' ? 'Saudi Arabic' : 'Cairene Egyptian', $turn['style']);
                $this->assertStringNotContainsString($who === 'سلطان' ? 'Cairene' : 'Saudi Arabic', $turn['style']);
            }
            $this->assertCount(1, $voices['سلطان']);
            $this->assertCount(1, $voices['منى']);
            $this->assertNotSame($voices['سلطان'], $voices['منى']);
            $this->assertArrayNotHasKey('voice_captain', $voices['سلطان'] + $voices['منى'], 'the voice in the library does not speak');
        }
    }

    public function test_the_recording_holds_every_turn_in_order_at_one_level(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('Needs ffmpeg.');
        }
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $designed = $this->designed($member);

        $generation = $this->make($member, $this->dialogue($sultan, $designed->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $heard = $this->heard(Storage::disk('public')->path($generation->audio_path));
        $this->assertCount(10, $heard, 'ten turns with a pause between each');
        $studio = array_values(array_diff(array_keys($this->tones), ['voice_captain']))[0];
        foreach ($heard as $i => $turn) {
            $this->assertEqualsWithDelta($this->tones[$i % 2 === 0 ? $studio : 'voice_captain'], $turn['hz'], 12, 'turn '.($i + 1));
        }
        $levels = array_column($heard, 'db');
        $this->assertLessThan(2.5, max($levels) - min($levels), 'the designed voice came back 9 dB quieter');
    }

    public function test_a_designed_voice_speaks_only_its_own_turns(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $designed = $this->designed($member);

        $generation = $this->make($member, $this->dialogue($sultan, $designed->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(array_column(array_filter(self::LINES, fn (array $l): bool => $l[0] === 'منى'), 1), array_values(array_column(array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_captain'), 'text')));
        $this->assertCount(5, array_filter($this->spoken, fn (array $t): bool => $t['voice'] !== 'voice_captain'));
        $this->assertNotNull($designed->fresh()->last_used_at);
        $this->assertSame('سلطان + منى', $generation->dialogueNames());
        // Its saved settings bring the designed voice back in "Reuse".
        $this->assertSame($designed->voiceKey(), $generation->reusableSettings()['dialogue_speakers'][1]['voice']);
    }

    public function test_two_designed_voices_can_talk_to_each_other(): void
    {
        $member = $this->member();
        $a = $this->designed($member);
        $b = $this->designed($member, 'voice_queen');

        $generation = $this->make($member, $this->dialogue($a->voiceKey(), $b->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['voice_captain' => 5, 'voice_queen' => 5], array_count_values(array_column($this->spoken, 'voice')));
    }

    public function test_a_cloned_voice_speaks_only_its_own_turns_in_its_dialect(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $cloned = $this->cloned($member);

        $generation = $this->make($member, $this->dialogue($sultan, $cloned->voiceKey(), ['voice_key' => $cloned->voiceKey()]));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(10, $this->spoken);
        foreach ($this->spoken as $turn) {
            $this->assertSame($this->speakerOf($turn['text']) === 'منى', $turn['voice'] === 'voice_mona', $turn['text']);
            if ($turn['voice'] === 'voice_mona') {
                $this->assertSame('k2', $turn['key'], 'on the key that holds it');
                $this->assertStringContainsString('Cairene Egyptian', $turn['style'], 'told its accent, or it keeps its recording\'s');
            }
        }
        $this->assertSame($cloned->voiceKey(), $generation->reusableSettings()['dialogue_speakers'][1]['voice']);
        $this->assertGreaterThan(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'));
    }

    public function test_a_cloned_and_a_designed_voice_can_talk_in_one_dialect(): void
    {
        $member = $this->member();
        $request = $this->dialogue($this->designed($member)->voiceKey(), $this->cloned($member)->voiceKey());
        $request['dialogue_speakers'][1]['dialect'] = 'ar-SA';

        $generation = $this->make($member, $request);

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['voice_captain' => 5, 'voice_mona' => 5], array_count_values(array_column($this->spoken, 'voice')));
        $this->assertSame(1, app(UsageInsights::class)->breakdowns(AudioGeneration::query())['lists']['Studio features used']['items']['Their own cloned voice'] ?? 0, 'counted for the admin');
    }

    public function test_a_cloned_voice_whose_key_is_out_for_the_day_reads_every_turn_through_its_copy(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $cloned = $this->cloned($member, ['voice_copies' => ['GEMINI_TTS_API_KEY_3' => 'voice_mona_copy']]);
        $this->outKeys = ['k2'];

        $generation = $this->make($member, $this->dialogue($sultan, $cloned->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $hers = array_values(array_filter($this->spoken, fn (array $t): bool => $this->speakerOf($t['text']) === 'منى'));
        $this->assertSame(array_fill(0, 5, 'voice_mona_copy'), array_column($hers, 'voice'));
        $this->assertSame(array_fill(0, 5, 'k3'), array_column($hers, 'key'));
    }

    public function test_a_day_that_ends_part_way_has_every_turn_read_again_through_the_copy(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $cloned = $this->cloned($member, ['voice_copies' => ['GEMINI_TTS_API_KEY_3' => 'voice_mona_copy']]);
        $this->keyLeft = ['k2' => 2];
        $before = glob(sys_get_temp_dir().'/listen-turn-*') ?: [];

        $generation = $this->make($member, $this->dialogue($sultan, $cloned->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $hers = array_column(array_filter(self::LINES, fn (array $l): bool => $l[0] === 'منى'), 1);
        $copied = array_values(array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_mona_copy'));
        $this->assertSame($hers, array_column($copied, 'text'), 'all five from one key, each once');
        $this->assertSame(['k3'], array_values(array_unique(array_column($copied, 'key'))));
        Sleep::assertNeverSlept();
        $this->assertSame($before, glob(sys_get_temp_dir().'/listen-turn-*') ?: [], 'the first reading is thrown away');
    }

    public function test_an_older_cloned_voice_is_found_on_its_key_and_waits_for_its_next_minute(): void
    {
        // Made before the key that holds a voice was written down.
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $cloned = $this->cloned($member, ['key_name' => null]);
        $this->livesOn = ['voice_mona' => 'k3'];
        $this->perMinute = 10;
        $lines = implode("\n", array_map(fn (int $i): string => ($i % 2 ? 'سلطان' : 'منى').": هذا هو السطر رقم {$i} في الحوار.", range(1, 50)));

        $generation = $this->make($member, $this->dialogue($sultan, $cloned->voiceKey(), ['content' => $lines]));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $hers = array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_mona');
        $this->assertCount(25, $hers, 'each turn once');
        $this->assertSame(['k3'], array_values(array_unique(array_column($hers, 'key'))));
        $this->assertSame(['k1' => 6, 'k2' => 6], $this->askedInVain, 'the first turns only, not all twenty-five');
        $this->assertSame(['key_name' => 'GEMINI_TTS_API_KEY_3'], $cloned->fresh()->metadata, 'remembered, and no copy made');
    }

    public function test_an_older_cloned_voice_read_alone_is_found_on_its_key_too(): void
    {
        $member = $this->member();
        $cloned = $this->cloned($member, ['key_name' => null]);
        $this->livesOn = ['voice_mona' => 'k3'];

        $result = app(VoiceCloningService::class)->synthesizeForVoice($cloned, 'هذه جملة واحدة لوحدها.');

        $this->assertNotSame('', $result['audio_content']);
        $this->assertSame(['k3'], array_column($this->spoken, 'key'));
        $this->assertSame(['k1' => 2, 'k2' => 2], $this->askedInVain);
        $this->assertSame(['key_name' => 'GEMINI_TTS_API_KEY_3'], $cloned->fresh()->metadata, 'remembered, and no copy made');
    }

    public function test_a_cloned_voice_with_no_dialect_of_its_own_takes_the_main_one(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $request = $this->dialogue($sultan, $this->cloned($member)->voiceKey());
        $request['dialogue_speakers'][1]['dialect'] = '';

        $generation = $this->make($member, $request);

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        foreach (array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_mona') as $turn) {
            $this->assertStringContainsString('Saudi colloquial Arabic', $turn['style']);
        }
    }

    public function test_the_speakers_names_do_not_decide_the_language(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        $english = ['content' => "سلطان: Hello my friend.\nمنى: Good morning to you.", 'translate' => true];

        // English words under Arabic names: translated for the Arabic voices, as English is.
        $generation = $this->make($member, $this->dialogue($sultan, $mona, $english));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame('en', $generation->source_language);
        $this->assertEqualsCanonicalizing(['Hello my friend.', 'Good morning to you.'], $this->translated);

        // The browser extension's address too.
        $key = 'lk_live_'.str_repeat('e', 32);
        $member->forceFill(['api_key_hash' => hash('sha256', $key)])->save();
        $this->withHeaders(['X-Listen-Key' => $key])->postJson('/api/reader/queue', $this->dialogue($sultan, $this->cloned($member)->voiceKey(), $english))->assertSuccessful();
        $this->assertSame('en', AudioGeneration::query()->latest('id')->firstOrFail()->source_language);

        // Nor do sounds and moods, which the Arabic studio writes in Arabic.
        $this->assertSame('en', DialogueSpeakers::language("منى: <ضحكة> Hello there.\nسلطان (بصوت منخفض): [هادئ] Good morning.", [['name' => 'سلطان'], ['name' => 'منى']]));
        $this->assertSame('ar', DialogueSpeakers::language("منى: <ضحكة>\nسلطان: [هادئ]", [['name' => 'سلطان'], ['name' => 'منى']]));
        $this->assertSame('ar', DialogueSpeakers::language("Sara: Three words.\nمرحبا: hello", [['name' => 'Sara'], ['name' => 'Omar']]), 'a word that is said is no name');
        $this->assertSame('ar', DialogueSpeakers::language("Sultan: هلا والله\nNoura: Hi", [['name' => 'Sultan'], ['name' => 'Noura']]));
        $this->assertSame('en', DialogueSpeakers::language("**سُلطان**: Hi\n- مني: Hello", [['name' => 'سلطان'], ['name' => 'منى']]));
        $this->assertSame('ar', DialogueSpeakers::language("سلطان:\nمنى:", [['name' => 'سلطان'], ['name' => 'منى']]), 'names alone: as written');
        $this->assertSame('ar', DialogueSpeakers::language('سلطان: Hello', null), 'not a dialogue: every word is spoken');
    }

    public function test_a_cloned_voice_with_no_key_left_fails_the_dialogue_and_gives_the_credits_back(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $this->outKeys = ['k1', 'k2', 'k3'];
        $before = glob(sys_get_temp_dir().'/listen-turn-*') ?: [];

        $generation = $this->make($member, $this->dialogue($sultan, $this->cloned($member)->voiceKey()));

        $this->assertSame('failed', $generation->status);
        $this->assertNotSame('', trim((string) $generation->error_message));
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'), 'nothing is charged');
        $this->assertSame($before, glob(sys_get_temp_dir().'/listen-turn-*') ?: []);
    }

    public function test_only_the_members_own_ready_cloned_voices_on_a_plan_with_them_can_speak(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $theirs = $this->cloned(User::factory()->create());
        $pending = $this->cloned($member);
        $pending->update(['status' => 'processing']);
        $gone = $this->cloned($member);
        $gone->delete();

        foreach ([$theirs->voiceKey(), $pending->voiceKey(), $gone->voiceKey(), 'cloned_999999', 'cloned_', 'cloned_x'] as $voice) {
            $this->actingAs($member)->postJsonLocalizedRoute('dashboard.generate', $this->dialogue($sultan, $voice))
                ->assertStatus(422)->assertJsonValidationErrors(['dialogue_speakers']);
        }
        $plain = $this->member(['voice_cloning_enabled' => false]);
        $this->actingAs($plain)->postJsonLocalizedRoute('dashboard.generate', $this->dialogue($sultan, $this->cloned($plain)->voiceKey()))
            ->assertStatus(422)->assertJsonValidationErrors(['dialogue_speakers']);

        $this->assertSame([], $this->spoken);
        $this->assertSame(0, AudioGeneration::count());
    }

    public function test_a_cloned_speaker_deleted_before_the_voice_is_made_fails_the_dialogue(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $cloned = $this->cloned($member);
        AudioGeneration::created(fn () => $cloned->delete());

        $generation = $this->make($member, $this->dialogue($sultan, $cloned->voiceKey()));

        $this->assertSame('failed', $generation->status);
        $this->assertSame([], $this->spoken);
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'));
    }

    public function test_the_same_dialect_for_both_is_still_one_request(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        $request = $this->dialogue($sultan, $mona);
        $request['dialogue_speakers'][1]['dialect'] = 'ar-SA';

        $this->make($member, $request);

        $this->assertSame(['BOTH'], array_column($this->spoken, 'voice'));

        // Whatever voice the library has: a designed one there used to read everybody's lines.
        $this->spoken = [];
        $generation = $this->make($member, ['voice_key' => $this->designed($member)->voiceKey(), 'keep_words' => true] + $request);
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['BOTH'], array_column($this->spoken, 'voice'));
    }

    public function test_a_voice_of_the_older_kind_reads_its_own_turns(): void
    {
        [, $mona] = $this->studioVoices();
        $older = Voice::query()->where('language', 'ar')->where('internal_voice_id', 'like', 'ar-XA-Chirp3-HD-%')->where('is_active', true)->firstOrFail();

        $generation = $this->make($this->member(), $this->dialogue('voice_'.$older->id, $mona));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $itsVoice = SpeakerVoices::find($older->internal_voice_id);
        $this->assertNotNull($itsVoice);
        foreach ($this->spoken as $turn) {
            $this->assertSame($this->speakerOf($turn['text']) === 'سلطان', $turn['voice'] === $itsVoice, $turn['text']);
        }
        $this->assertCount(10, $this->spoken);
    }

    public function test_a_designed_voice_at_its_limit_for_the_day_fails_the_dialogue_and_gives_the_credits_back(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $this->leftToday = 3;

        $generation = $this->make($member, $this->dialogue($sultan, $this->designed($member)->voiceKey()));

        $this->assertSame('failed', $generation->status);
        $this->assertNotSame('', trim((string) $generation->error_message));
        $this->assertCount(3, array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_captain'));
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'), 'nothing is charged');
        Sleep::assertNeverSlept();
    }

    public function test_only_the_members_own_designed_voices_on_a_plan_with_them_can_speak(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $theirs = $this->designed(User::factory()->create());
        $draft = $this->designed($member, 'voice_draft', DesignedVoice::DRAFT);

        foreach ([$theirs->voiceKey(), $draft->voiceKey(), 'designed_999999', 'voice_999999'] as $voice) {
            $this->actingAs($member)->postJsonLocalizedRoute('dashboard.generate', $this->dialogue($sultan, $voice))
                ->assertStatus(422)->assertJsonValidationErrors(['dialogue_speakers']);
        }
        $plain = $this->member(['voice_design_enabled' => false]);
        $this->actingAs($plain)->postJsonLocalizedRoute('dashboard.generate', $this->dialogue($sultan, $this->designed($plain)->voiceKey()))
            ->assertStatus(422)->assertJsonValidationErrors(['dialogue_speakers']);

        $this->assertSame([], $this->spoken);
        $this->assertSame(0, AudioGeneration::count());
    }

    public function test_a_speaker_whose_voice_is_gone_fails_the_dialogue_and_gives_the_credits_back(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $designed = $this->designed($member);
        // Deleted between the request and the voice being made.
        AudioGeneration::created(fn () => $designed->delete());

        $generation = $this->make($member, $this->dialogue($sultan, $designed->voiceKey()));

        $this->assertSame('failed', $generation->status);
        $this->assertSame([], $this->spoken, 'no part of it is read by another voice');
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'));
    }

    public function test_a_speaker_without_a_line_is_named_before_anything_is_charged(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();

        $this->actingAs($member)->postJsonLocalizedRoute('dashboard.generate', $this->dialogue($sultan, $mona, ['content' => "سلطان: هلا والله.\nمونى: أهلاً بيك."]))
            ->assertStatus(422)->assertJsonPath('errors.content.0', __('ui.backend.dialogue_speaker_silent', ['name' => 'منى']));

        $this->assertSame([], $this->spoken);
    }

    public function test_names_typed_loosely_still_find_their_speaker(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();

        $generation = $this->make($member, $this->dialogue($sultan, $mona, ['content' => "- سُلطان : هلا والله.\n\u{200F}مني： أهلاً بيك."]));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['هلا والله.', 'أهلاً بيك.'], array_column($this->spoken, 'text'));
        $this->assertCount(2, array_unique(array_column($this->spoken, 'voice')));
    }

    public function test_a_designed_voices_limit_for_the_minute_is_waited_out(): void
    {
        $member = $this->member();
        [$sultan] = $this->studioVoices();
        $designed = $this->designed($member);
        $this->minuteLimits = 6;

        $generation = $this->make($member, $this->dialogue($sultan, $designed->voiceKey()));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(5, array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_captain'));
        Sleep::assertSleptTimes(2);
    }

    public function test_a_mood_stays_with_its_own_turn(): void
    {
        [$sultan, $mona] = $this->studioVoices();
        $member = $this->member();

        $this->make($member, $this->dialogue($sultan, $mona, ['content' => "سلطان: [غاضب] وش هالكلام؟\nمنى: اهدى شوية.\nسلطان: طيب."]));

        $byText = array_column($this->spoken, 'style', 'text');
        $this->assertStringContainsString('Delivery cues', $byText['وش هالكلام؟']);
        $this->assertStringNotContainsString('Delivery cues', $byText['اهدى شوية.']);
        $this->assertStringNotContainsString('Delivery cues', $byText['طيب.']);
    }

    public function test_a_title_in_a_name_and_a_year_before_one_do_not_lose_the_speaker(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        foreach ([['د. أحمد', 'منى', "منى: أهلاً يا دكتور.\nد. أحمد: أهلاً بيكي.\nمنى: تمام."], ['Dr. Lee', 'Mona', "Mona: Hello.\nDr. Lee: Good to see you.\nMona: Sure."], ['ض', 'م', "م: طيب\nض: عام 2024\nم: تمام"]] as [$a, $b, $script]) {
            foreach (['ar-EG', 'ar-SA'] as $dialect) {
                $this->spoken = [];
                $request = $this->dialogue($sultan, $mona, ['content' => $script]);
                $request['dialogue_speakers'] = [['name' => $a, 'voice' => $sultan, 'dialect' => 'ar-SA'], ['name' => $b, 'voice' => $mona, 'dialect' => $dialect]];
                $generation = $this->make($member, $request);

                $this->assertSame('done', $generation->status, (string) $generation->error_message);
                $said = $dialect === 'ar-SA'
                    ? array_column($this->spoken[0]['body']['contents'][0]['parts'], 'text')
                    : array_column($this->spoken, 'text');
                $this->assertCount(3, $said, $script);
                foreach ($said as $line) {
                    $this->assertDoesNotMatchRegularExpression('/^(?:دكتور أحمد|د\. أحمد|Dr|Mona|منى|م|ض)\b.*:/u', $line);
                }
            }
        }
    }

    public function test_a_long_dialogue_waits_for_the_keys_next_minute_instead_of_failing(): void
    {
        $this->perMinute = 10;
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        $lines = fn (int $turns): string => implode("\n", array_map(fn (int $i): string => ($i % 2 ? 'سلطان' : 'منى').": هذا هو السطر رقم {$i} في الحوار.", range(1, $turns)));

        // Three keys of ten a minute: forty turns need two minutes.
        $generation = $this->make($member, $this->dialogue($sultan, $mona, ['content' => $lines(40)]));
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(40, $this->spoken);

        // A designed voice has its one key: its thirty turns need three.
        $this->spoken = [];
        $generation = $this->make($member, $this->dialogue($sultan, $this->designed($member)->voiceKey(), ['content' => $lines(60)]));
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(30, array_filter($this->spoken, fn (array $t): bool => $t['voice'] === 'voice_captain'));
        $this->assertFalse(app()->bound(MinuteWait::class), 'nothing after it waits');
    }

    public function test_waiting_for_the_next_minute_does_not_use_up_another_turns_retry(): void
    {
        // The clock really moves while one turn waits, past the time a failed turn may still be sent again in.
        config(['services.gemini_tts.retry_budget_seconds' => 1]);
        $slept = false;
        Sleep::whenFakingSleep(function ($duration) use (&$slept): void {
            if (! $slept && $duration->totalSeconds >= 5) {
                $slept = true;
                usleep(1_200_000);
            }
        });
        $this->perMinute = 10;
        $this->failsOnce = 'السطر رقم 36 في';
        [$sultan, $mona] = $this->studioVoices();

        $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => implode("\n", array_map(fn (int $i): string => ($i % 2 ? 'سلطان' : 'منى').": هذا هو السطر رقم {$i} في الحوار.", range(1, 40)))]));

        $this->assertTrue($slept);
        $this->assertSame('', $this->failsOnce);
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(40, $this->spoken);
    }

    public function test_a_direction_in_round_brackets_beside_a_name_keeps_the_speaker(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        foreach (['ar-SA', 'ar-EG'] as $dialect) {
            $this->spoken = [];
            $request = $this->dialogue($sultan, $mona, ['content' => "سلطان: قلت لك نكتة\nمنى (ضحك): والله ضحكتني\nسلطان: عندي غيرها\nمنى (بصوت منخفض): قول"]);
            $request['dialogue_speakers'][0]['dialect'] = 'ar-SA';
            $request['dialogue_speakers'][1]['dialect'] = $dialect;
            $generation = $this->make($member, $request);

            $this->assertSame('done', $generation->status, (string) $generation->error_message);
            $this->assertStringNotContainsString('منى', implode(' ', array_column($this->spoken, 'text')));
            if ($dialect === 'ar-EG') {
                $this->assertCount(4, $this->spoken);
                $voices = array_column($this->spoken, 'voice');
                $this->assertSame([$voices[0], $voices[1], $voices[0], $voices[1]], $voices);
                $this->assertNotSame($voices[0], $voices[1]);
            }
        }
    }

    public function test_a_short_dialogue_made_in_the_reply_does_not_wait(): void
    {
        $this->perMinute = 1;
        [$sultan, $mona] = $this->studioVoices();

        $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => implode("\n", array_map(fn (array $l): string => $l[0].': '.$l[1], array_slice(self::LINES, 0, 6)))]));

        $this->assertSame('failed', $generation->status);
        Sleep::assertNeverSlept();
        $this->assertSame(0, (int) UsageCounter::query()->sum('total_chars'));
    }

    public function test_one_word_answers_are_not_taken_twice(): void
    {
        config(['services.gemini_tts.check_pieces' => true]);
        $this->seconds = 0.4;
        $member = $this->member();
        [$sultan] = $this->studioVoices();

        $generation = $this->make($member, $this->dialogue($sultan, $this->designed($member)->voiceKey(), ['content' => "سلطان: نعم.\nمنى: لا.\nسلطان: Yes.\nمنى: Okay."]));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(4, $this->spoken);
    }

    public function test_a_whisper_does_not_make_the_same_speakers_short_words_loud(): void
    {
        $rate = 24000;
        $quiet = fn (float $seconds, int $hz, int $amplitude): array => ['bytes' => $this->tone($hz, $seconds, $rate, $amplitude), 'mime_type' => 'audio/wav'];
        $omar = SpeechLoudness::SPEAKER;
        $sara = 2 * SpeechLoudness::SPEAKER;
        // Omar whispers for four seconds, then says one short word as loud as Sara.
        $joined = SpeechJoin::toFile([$quiet(3, 300, 6000), $quiet(4, 200, 700), $quiet(3, 300, 6000), $quiet(0.5, 200, 6000)], [0.4, 0.4, 0.4], [$sara, $omar + 1, $sara, $omar], 0.4, true);
        $made = ShareableAudio::packageFile($joined['path'], $joined['pieces']);
        $heard = $this->heard($made['path'], 5000);
        array_map(unlink(...), array_filter(array_unique([$joined['path'], $made['path']]), is_file(...)));

        $this->assertCount(4, $heard);
        $this->assertEqualsWithDelta($heard[0]['db'], $heard[3]['db'], 2.5, 'the short word');
        $this->assertLessThan($heard[0]['db'] - 10, $heard[1]['db'], 'the whisper stays a whisper');
    }

    public function test_a_laugh_never_tells_how_loud_its_speaker_talks(): void
    {
        [$sultan, $mona] = $this->studioVoices();
        // Mona says one word, then only laughs, quietly: the laugh used to make all she says shout.
        $this->takes = ['تبين نكتة؟' => [3.0, 6000], 'أيوة.' => [0.45, 6000], '<laugh>' => [1.2, 500], 'هذي هي.' => [3.0, 6000]];
        foreach (['<laugh>', '[ضحكة]', '(ضحك)'] as $laugh) {
            $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => "سلطان: تبين نكتة؟\nمنى: أيوة.\nسلطان: هذي هي.\nمنى: {$laugh}"]));

            $this->assertSame('done', $generation->status, (string) $generation->error_message);
            $heard = $this->heard(Storage::disk('public')->path($generation->audio_path), 3000);
            $this->assertCount(4, $heard);
            $this->assertEqualsWithDelta($heard[0]['db'], $heard[1]['db'], 2.0, 'the one word');
            $this->assertLessThan($heard[0]['db'] - 6, $heard[3]['db'], 'the laugh stays under the talk');
            $this->assertGreaterThan($heard[0]['db'] - 14, $heard[3]['db'], 'and is heard: it came 21 dB quieter');
        }

        // The same for one who only laughs, and a laugh louder than the talk comes down to it.
        $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => "سلطان: تبين نكتة؟\nمنى: <laugh>\nسلطان: هذي هي."]));
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $heard = $this->heard(Storage::disk('public')->path($generation->audio_path), 3000);
        $this->assertCount(3, $heard);
        $this->assertLessThan($heard[0]['db'] - 6, $heard[1]['db']);
        $this->assertGreaterThan($heard[0]['db'] - 14, $heard[1]['db']);

        $this->takes = ['تبين نكتة؟' => [3.0, 3000], '<laugh>' => [1.2, 9000], 'هذي هي.' => [3.0, 3000]];
        $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => "سلطان: تبين نكتة؟\nمنى: <laugh>\nسلطان: هذي هي."]));
        $heard = $this->heard(Storage::disk('public')->path($generation->audio_path), 3000);
        $this->assertEqualsWithDelta($heard[0]['db'], $heard[1]['db'], 2.0);
    }

    public function test_a_speaker_with_only_a_tiny_plain_word_is_still_brought_level(): void
    {
        $rate = 24000;
        $take = fn (float $seconds, int $hz, int $amplitude): array => ['bytes' => $this->tone($hz, $seconds, $rate, $amplitude), 'mime_type' => 'audio/wav'];
        $omar = SpeechLoudness::SPEAKER;
        $sara = 2 * SpeechLoudness::SPEAKER;
        foreach ([0.2, 0.3] as $word) {
            // Omar's voice is 9 dB quieter: a cheerful turn, and one plain word shorter than a measure.
            $joined = SpeechJoin::toFile([$take(3, 300, 6000), $take(4, 300, 2130), $take(3, 300, 6000), $take($word, 300, 2130)], [0.4, 0.4, 0.4], [$sara, $omar + 1, $sara, $omar], 0.4, true);
            $made = ShareableAudio::packageFile($joined['path'], $joined['pieces']);
            $heard = $this->heard($made['path'], 2000);
            array_map(unlink(...), array_filter(array_unique([$joined['path'], $made['path']]), is_file(...)));

            $this->assertCount(4, $heard);
            $this->assertEqualsWithDelta($heard[0]['db'], $heard[1]['db'], 2.0, "a {$word} s word");
        }
    }

    public function test_each_turn_is_rewritten_and_read_in_its_own_speakers_dialect(): void
    {
        // The rewrite is on, as on the site; each line says which dialect it was asked for in.
        config(['services.gemini_tts.dialect_rewrite' => true]);
        $rewriter = \Mockery::mock(VoiceCloningService::class)->makePartial();
        $rewriter->shouldReceive('speakableText')->andReturnUsing(fn (string $text, ?string $dialect): string => implode("\n", array_map(fn (string $line): string => $line.' '.$dialect, explode("\n", $text))));
        $this->app->instance(VoiceCloningService::class, $rewriter);
        [$sultan, $mona] = $this->studioVoices();

        $generation = $this->make($this->member(), $this->dialogue($sultan, $mona, ['content' => "سلطان: قلت لك نكتة\nمنى (ضحك): والله ضحكتني\nوكمان مرة\nسلطان: عندي غيرها\n3. منى: قول"]));

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertCount(4, $this->spoken);
        $voices = array_column($this->spoken, 'voice');
        $this->assertSame([$voices[0], $voices[1], $voices[0], $voices[1]], $voices);
        $this->assertNotSame($voices[0], $voices[1]);
        foreach (['ar-SA', 'ar-EG', 'ar-SA', 'ar-EG'] as $n => $dialect) {
            $this->assertStringContainsString($dialect, $this->spoken[$n]['text']);
            $this->assertStringNotContainsString($dialect === 'ar-SA' ? 'ar-EG' : 'ar-SA', $this->spoken[$n]['text']);
            $this->assertMatchesRegularExpression($dialect === 'ar-SA' ? '/Saudi/i' : '/Egypt/i', $this->spoken[$n]['style']);
            $this->assertDoesNotMatchRegularExpression($dialect === 'ar-SA' ? '/Egypt/i' : '/Saudi/i', $this->spoken[$n]['style']);
        }
        $this->assertStringContainsString('وكمان مرة', $this->spoken[1]['text']);
    }

    public function test_a_dialogue_read_turn_by_turn_has_a_most_number_of_turns(): void
    {
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();
        $lines = fn (int $turns): string => implode("\n", array_map(fn (int $i): string => ($i % 2 ? 'سلطان' : 'منى').': لا', range(1, $turns)));
        $ask = fn (array $request) => $this->actingAs($member)->postJson(route('dashboard.generate'), $request);

        foreach ([$mona, $this->designed($member)->voiceKey()] as $second) {
            $request = $this->dialogue($sultan, $second, ['content' => $lines(DialogueSpeakers::MOST_TURNS + 1)]);
            if ($second !== $mona) {
                $request['dialogue_speakers'][1]['dialect'] = 'ar-SA';
            }
            $ask($request)->assertStatus(422)->assertJsonValidationErrors(['content' => (string) DialogueSpeakers::MOST_TURNS]);
        }
        $this->assertSame([], $this->spoken);
        $this->assertSame(0, (int) UsageCounter::query()->sum('total_chars'));

        // Speakers of one dialect share their requests: no such limit.
        $request = $this->dialogue($sultan, $mona, ['content' => $lines(DialogueSpeakers::MOST_TURNS + 1)]);
        $request['dialogue_speakers'][1]['dialect'] = 'ar-SA';
        $this->assertSame('done', $this->make($member, $request)->status);
        $this->assertLessThan(10, count($this->spoken));
    }

    public function test_the_extension_never_queues_a_dialogue_that_may_wait_for_its_key(): void
    {
        config(['listen.audio.processing' => 'queue', 'queue.default' => 'database']);
        $member = $this->member();
        [$sultan] = $this->studioVoices();

        $key = 'lk_live_'.str_repeat('d', 32);
        $member->forceFill(['api_key_hash' => hash('sha256', $key)])->save();
        $this->withHeaders(['X-Listen-Key' => $key])->postJson('/api/reader/queue', $this->dialogue($sultan, $this->designed($member)->voiceKey()))->assertSuccessful();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('done', AudioGeneration::query()->latest('id')->firstOrFail()->status);
        $this->assertCount(10, $this->spoken);
    }

    public function test_two_spellings_of_one_name_are_refused_before_anything_is_charged(): void
    {
        [$sultan, $mona] = $this->studioVoices();
        $request = $this->dialogue($sultan, $mona, ['content' => "إيمان: أهلاً\nإيمان: كيفك"]);
        $request['dialogue_speakers'][0]['name'] = 'إيمان';
        $request['dialogue_speakers'][1]['name'] = 'ايمان';

        $this->actingAs($this->member())->postJson(route('dashboard.generate'), $request)->assertStatus(422);
        $this->assertSame([], $this->spoken);
    }

    public function test_the_real_translator_is_asked_once_for_each_turn(): void
    {
        [$sultan, $mona] = $this->studioVoices();
        $request = $this->dialogue($sultan, $mona, ['content' => "Omar: Hello there my friend\nSara: Welcome to the show\nOmar: Thank you so much", 'translate' => true]);
        $request['dialogue_speakers'][0]['name'] = 'Omar';
        $request['dialogue_speakers'][1]['name'] = 'Sara';
        $generation = $this->make($this->member(), $request);

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['Hello there my friend', 'Welcome to the show', 'Thank you so much'], $this->translated);
        $this->assertSame(['ترجمة 1', 'ترجمة 2', 'ترجمة 3'], array_column($this->spoken, 'text'));
    }

    public function test_a_translated_dialogue_keeps_its_names_and_asks_for_its_turns_together(): void
    {
        $translator = \Mockery::mock(TranslationService::class);
        $translator->shouldReceive('prefetch')->once()->withArgs(fn (array $turns): bool => $turns === ['Hello there', 'Welcome']);
        $translator->shouldReceive('maybeTranslate')->andReturnUsing(fn (string $t): string => ['Hello there' => 'هلا والله', 'Welcome' => 'أهلاً بيك'][$t]);
        $this->app->instance(TranslationService::class, $translator);
        $member = $this->member();
        [$sultan, $mona] = $this->studioVoices();

        $request = $this->dialogue($sultan, $mona, ['content' => "Omar: Hello there\nSara: Welcome", 'translate' => true]);
        $request['dialogue_speakers'][0]['name'] = 'Omar';
        $request['dialogue_speakers'][1]['name'] = 'Sara';
        $generation = $this->make($member, $request);

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertSame(['هلا والله', 'أهلاً بيك'], array_column($this->spoken, 'text'));
        $this->assertCount(2, array_unique(array_column($this->spoken, 'voice')));
    }

    public function test_the_studio_offers_the_members_own_voices_to_the_speakers(): void
    {
        $member = $this->member();
        $designed = $this->designed($member);
        $cloned = $this->cloned($member);

        $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk()
            ->assertSee('"key":"'.$designed->voiceKey().'"', false)
            ->assertSee('"key":"'.$cloned->voiceKey().'"', false)
            ->assertSee('{ label: designedVoiceGroupLabel, voices: designedVoices || [] }', false)
            ->assertSee('{ label: clonedVoiceGroupLabel, voices: clonedVoices || [] }', false);
    }

    public function test_long_ones_and_those_with_a_voice_of_the_members_own_are_made_after_the_reply(): void
    {
        $script = fn (int $turns): string => implode("\n", array_map(fn (int $i): string => ($i % 2 ? 'A' : 'B').": line {$i}", range(1, $turns)));
        $speakers = fn (string $voice, ?string $dialect): array => [['name' => 'A', 'voice' => 'voice_1'], ['name' => 'B', 'voice' => $voice, 'dialect' => $dialect]];

        $this->assertFalse(DialogueSpeakers::takesLong($speakers('voice_2', 'ar-EG'), 'ar-SA', $script(8)));
        $this->assertTrue(DialogueSpeakers::takesLong($speakers('voice_2', 'ar-EG'), 'ar-SA', $script(9)));
        $this->assertFalse(DialogueSpeakers::takesLong($speakers('voice_2', 'ar-SA'), 'ar-SA', $script(40)), 'read in one go');
        $this->assertTrue(DialogueSpeakers::takesLong($speakers('voice_2', 'ar-SA'), 'ar-SA', $script(9), true), 'translated turn by turn');
        $this->assertTrue(DialogueSpeakers::takesLong($speakers('designed_1', null), 'ar-SA', $script(2)));
        $this->assertTrue(DialogueSpeakers::takesLong($speakers('cloned_1', null), 'ar-SA', $script(2)));
    }

    public function test_pieces_at_two_sample_rates_are_never_joined(): void
    {
        $this->expectException(\RuntimeException::class);
        SpeechJoin::toFile([['bytes' => $this->tone(200, 0.5, 24000), 'mime_type' => 'audio/wav'], ['bytes' => $this->tone(200, 0.5, 16000), 'mime_type' => 'audio/wav']]);
    }

    /** What the engine answers: a second of the voice's own tone, a designed voice's 9 dB quieter. */
    private function answer(string $path, Request $request, string $voice, string $text, string $style): string
    {
        $this->spoken[] = ['path' => $path, 'key' => $request->header('x-goog-api-key')[0] ?? null, 'body' => $request->data(), 'voice' => $voice, 'text' => $text, 'style' => $style];
        $this->tones[$voice] ??= 180 + 90 * count($this->tones);

        [$seconds, $amplitude] = $this->takes[$text] ?? [$this->seconds, str_starts_with($voice, 'voice_c') ? 2100 : 6000];

        return $this->tone($this->tones[$voice], $seconds, 24000, $amplitude);
    }

    private function tone(int $hz, float $seconds, int $rate, int $amplitude = 6000): string
    {
        $pcm = '';
        for ($i = 0; $i < $rate * $seconds; $i++) {
            $pcm .= pack('v', ((int) (sin(2 * M_PI * $hz * $i / $rate) * $amplitude)) & 0xFFFF);
        }

        return 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
    }

    /**
     * The stretches of sound in a recording: how high and how loud each is.
     *
     * @return list<array{hz: float, db: float}>
     */
    private function heard(string $file, int $atLeast = 8000): array
    {
        $process = new Process(['ffmpeg', '-v', 'error', '-i', $file, '-ac', '1', '-ar', '16000', '-f', 's16le', '-']);
        $process->mustRun();
        $samples = array_values(unpack('s*', $process->getOutput()));
        $stretches = [];
        $run = [];
        foreach (array_chunk($samples, 160) as $frame) {
            if (max(array_map('abs', $frame)) > 120) {
                array_push($run, ...$frame);
            } elseif ($run !== []) {
                $stretches[] = $run;
                $run = [];
            }
        }
        $stretches[] = $run;

        return array_values(array_map(function (array $s): array {
            $edge = min(2000, intdiv(count($s), 4));
            $middle = array_slice($s, $edge, -$edge);
            $crossings = 0;
            for ($i = 1; $i < count($middle); $i++) {
                $crossings += ($middle[$i - 1] < 0) !== ($middle[$i] < 0) ? 1 : 0;
            }

            return ['hz' => $crossings / 2 / (count($middle) / 16000), 'db' => 10 * log10(array_sum(array_map(fn (int $x): int => $x * $x, $middle)) / count($middle))];
        }, array_filter($stretches, fn (array $s): bool => count($s) > $atLeast)));
    }

    private function speakerOf(string $text): string
    {
        foreach (self::LINES as [$who, $line]) {
            if ($line === $text) {
                return $who;
            }
        }
        $this->fail('A line nobody has: '.$text);
    }

    /** @param  array<string, mixed>  $request */
    private function make(User $member, array $request): AudioGeneration
    {
        $this->actingAs($member)->postJsonLocalizedRoute('dashboard.generate', $request);

        return AudioGeneration::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> the reviewer's dialogue: ten lines, a Saudi and an Egyptian */
    private function dialogue(string $voiceA, string $voiceB, array $with = []): array
    {
        return $with + [
            'content' => implode("\n", array_map(fn (array $l): string => $l[0].': '.$l[1], self::LINES)),
            'target_language' => 'ar', 'translate' => false, 'voice_key' => $voiceA, 'dialect' => 'ar-SA',
            'performance_style' => 'neutral', 'emotion' => 'neutral', 'is_dialogue' => true,
            'dialogue_speakers' => [
                ['name' => 'سلطان', 'voice' => $voiceA, 'dialect' => 'ar-SA'],
                ['name' => 'منى', 'voice' => $voiceB, 'dialect' => 'ar-EG'],
            ],
        ];
    }

    /** @return array{string, string} the keys of a man's and a woman's voice */
    private function studioVoices(): array
    {
        $voices = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd');

        return [$voices->firstWhere('gender', 'male')['key'], $voices->firstWhere('gender', 'female')['key']];
    }

    private function designed(User $user, string $id = 'voice_captain', string $status = DesignedVoice::SAVED): DesignedVoice
    {
        return DesignedVoice::query()->create([
            'user_id' => $user->id, 'status' => $status, 'batch' => 'b-'.$id, 'name' => 'القبطان', 'description' => 'A calm captain.',
            'language' => 'ar', 'preview_text' => 'أهلاً', 'preview_audio_path' => 'audio/designed/t/'.$id.'.wav', 'provider_voice_key' => $id,
            'key_name' => 'GEMINI_TTS_API_KEY', 'take' => 1, 'kept_at' => now(), 'metadata' => ['site' => VoiceDesignService::siteTag()],
        ]);
    }

    /** @param  array<string, mixed>  $metadata */
    private function cloned(User $user, array $metadata = []): ClonedVoice
    {
        return ClonedVoice::factory()->forUser($user)->ready()->create([
            'name' => 'منى', 'language_code' => 'ar-XA', 'provider_voice_key' => 'voice_mona',
            'metadata' => $metadata + ['key_name' => 'GEMINI_TTS_API_KEY_2'],
        ]);
    }

    /** @param  array<string, mixed>  $plan */
    private function member(array $plan = []): User
    {
        $plan = Plan::factory()->create($plan + [
            'price_cents' => 2999, 'voice_tier' => 'hd', 'tts_provider_policy' => 'auto', 'dialogue_enabled' => true,
            'monthly_chars' => 500000, 'monthly_requests' => 0, 'max_chars_per_request' => 10000,
            'voice_cloning_enabled' => true, 'voice_design_enabled' => true, 'voice_design_max_voices' => 5, 'voice_design_monthly_voices' => 0,
        ]);
        $user = User::factory()->create();
        Subscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }
}
