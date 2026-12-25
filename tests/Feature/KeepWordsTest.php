<?php

namespace Tests\Feature;

use App\Jobs\GenerateAudioJob;
use App\Models\AudioGeneration;
use App\Models\ClonedVoice;
use App\Models\DemoVoiceGeneration;
use App\Models\DesignedVoice;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TranslationService;
use App\Services\Tts\GeminiKeyManager;
use App\Services\Tts\TtsRoutingService;
use App\Services\TtsService;
use App\Services\VoiceDesignService;
use App\Support\FreeAllowance;
use App\Support\KeepWords;
use App\Support\Pronunciations;
use App\Support\VoiceCatalog;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "Keep my words exactly" in the studio (App\Support\KeepWords). A chosen dialect
 * normally rewrites the script into that dialect before it is spoken. With the
 * switch on, the voice is sent the member's own words and nothing goes to the
 * text model; the dialect still directs the accent. Off (as every voice is unless
 * the member switches it on), nothing differs from before: the same rewrite, the
 * same saved choices, the same saved copy. Speech and the text model are faked.
 */
class KeepWordsTest extends TestCase
{
    use RefreshDatabase;

    private const WORDS = 'إزيك يا صاحبي، عامل إيه النهارده؟';

    private const REWRITTEN = 'وش لونك يا خوي، وش مسوي اليوم؟';

    /** Prompts sent to the text model that rewrites a script into a dialect. */
    private array $rewrites = [];

    /** Bodies of the requests sent for speech. */
    private array $speech = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(VoiceSeeder::class);
        SiteSetting::set('tts_mode', TtsRoutingService::MODE_HYBRID, 'tts');
        config([
            'services.gemini_tts.api_key' => 'test-key',
            'services.gemini_tts.dialect_rewrite' => true,
            'services.gemini_tts.voice_retry_pause' => false,
        ]);

        $key = ['key' => 'test-gemini-key', 'name' => 'GEMINI_TTS_API_KEY', 'index' => 1];
        $manager = \Mockery::mock(GeminiKeyManager::class);
        $manager->shouldReceive('getAllKeys')->andReturn([$key]);
        $manager->shouldReceive('getAvailableKey')->andReturn($key);
        $manager->shouldReceive('keysInOrder')->andReturn([$key]);
        $manager->shouldReceive('recordUsage')->andReturnNull();
        $manager->shouldReceive('markKeyExhausted')->andReturnNull();
        $manager->shouldReceive('markOutForToday')->andReturnNull();
        $manager->shouldReceive('isOutForToday')->andReturnFalse();
        $this->app->instance(GeminiKeyManager::class, $manager);

        Http::fake(function ($request) {
            $body = $request->data();
            // A member's own or designed voice.
            if (str_contains($request->url(), '/interactions')) {
                $this->speech[] = $body;

                return Http::response(['output_audio' => ['data' => base64_encode('RIFF....WAVE')]]);
            }
            // A studio voice.
            if (isset($body['generationConfig']['speechConfig'])) {
                $this->speech[] = $body;

                return Http::response(['candidates' => [['content' => ['parts' => [[
                    'inlineData' => ['mimeType' => 'audio/l16', 'data' => base64_encode(pack('v*', 0, 1200, 2400, 1200, 0, -1200))],
                ]]]]]]);
            }
            // The text model: the script comes back in other words.
            $this->rewrites[] = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => self::REWRITTEN]]]]]]);
        });
    }

    public function test_a_studio_voice_reads_the_members_own_words_when_it_is_on(): void
    {
        $this->actingAs($this->member());

        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['keep_words' => '1']))->assertSuccessful();

        $generation = AudioGeneration::query()->latest('id')->firstOrFail();
        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertTrue(KeepWords::on($generation));
        $this->assertSame([], $this->rewrites, 'nothing went to the text model');
        $part = $this->speech[0]['contents'][0]['parts'][0];
        $this->assertSame(self::WORDS, $part['text'], 'the member\'s own words');
        $this->assertStringContainsString('Voice dialect: Saudi Arabic', $part['speech_metadata']['style'], 'the dialect still directs the accent');
        $this->assertStringEndsWith(KeepWords::direction(true), $part['speech_metadata']['style'], 'and the voice is told, last, that the words stay');
    }

    public function test_a_saved_words_note_comes_first_and_keep_my_words_stays_last(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON, 'tts');
        $member = $this->member();
        Pronunciation::query()->create(['user_id' => $member->id, 'word' => 'صاحبي', 'word_key' => Pronunciations::key('صاحبي'), 'spoken' => 'صَاحْبي', 'with_prefixes' => false]);
        $this->actingAs($member);
        [$a, $b] = $this->twoPremiumVoices();

        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['keep_words' => '1']))->assertSuccessful();
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request([
            'content' => "سلطان: إزيك يا صاحبي.\nنورة: تمام.", 'keep_words' => '1', 'is_dialogue' => true, 'dialect' => 'ar-SA',
            'dialogue_speakers' => [['name' => 'سلطان', 'voice' => $a['key']], ['name' => 'نورة', 'voice' => $b['key']]],
        ]))->assertSuccessful();

        $this->assertCount(2, $this->speech);
        $single = $this->speech[0]['contents'][0]['parts'][0]['speech_metadata']['style'];
        $this->assertStringStartsWith('Pronounce this word exactly as it is written', $single);
        $this->assertStringEndsWith(KeepWords::direction(true), $single);
        $dialogue = json_encode($this->speech[1], JSON_UNESCAPED_UNICODE);
        $note = strpos($dialogue, 'Pronounce this word exactly as it is written');
        $this->assertNotFalse($note);
        $this->assertGreaterThan(strpos($dialogue, 'Saudi', $note), strpos($dialogue, KeepWords::direction(true), $note), 'after the dialect, as before saved words');
    }

    public function test_off_is_as_before_the_script_is_rewritten_and_nothing_is_saved(): void
    {
        $this->actingAs($this->member());

        foreach ([[], ['keep_words' => '0']] as $choice) {
            $this->rewrites = $this->speech = [];
            $this->postJsonLocalizedRoute('dashboard.generate', $this->request($choice))->assertSuccessful();

            $generation = AudioGeneration::query()->latest('id')->firstOrFail();
            $this->assertSame('done', $generation->status, (string) $generation->error_message);
            // The rewrite of a script is remembered for a while: the same words are sent to the text model once.
            if ($choice === []) {
                $this->assertCount(1, $this->rewrites, 'rewritten into the dialect, as before');
                $this->assertStringContainsString(self::WORDS, $this->rewrites[0]);
            }
            $this->assertSame(self::REWRITTEN, $this->speech[0]['contents'][0]['parts'][0]['text']);
            $this->assertStringNotContainsString('exactly as it is written', $this->speech[0]['contents'][0]['parts'][0]['speech_metadata']['style'], 'directed as before');
            $this->assertArrayNotHasKey(KeepWords::KEY, (array) $generation->settings_snapshot, 'saved only when it is on');
            $this->assertArrayNotHasKey(KeepWords::KEY, (array) $generation->reusableSettings());
        }
    }

    public function test_a_dialogue_keeps_every_speakers_words_when_it_is_on(): void
    {
        $this->actingAs($this->member());
        [$a, $b] = $this->twoPremiumVoices();
        $lines = ['إزيك يا نورة، عاملة إيه النهارده؟', 'تمام يا سلطان، وإنت أخبارك إيه؟'];
        $dialogue = [
            'content' => 'سلطان: '.$lines[0]."\n".'نورة: '.$lines[1],
            'voice_key' => $a['key'],
            'dialect' => null,
            'is_dialogue' => true,
            'dialogue_speakers' => [
                ['name' => 'سلطان', 'voice' => $a['key'], 'dialect' => 'ar-SA'],
                ['name' => 'نورة', 'voice' => $b['key'], 'dialect' => 'ar-LB'],
            ],
        ];

        $this->postJsonLocalizedRoute('dashboard.generate', $this->request($dialogue + ['keep_words' => true]))->assertSuccessful();

        $this->assertSame('done', AudioGeneration::query()->latest('id')->firstOrFail()->status);
        $this->assertSame([], $this->rewrites, 'nothing went to the text model');
        $this->assertSame($lines, array_map(fn (array $body): string => $body['contents'][0]['parts'][0]['text'], $this->speech));
        foreach ($this->speech as $turn) {
            $this->assertStringContainsString(KeepWords::direction(true), json_encode($turn, JSON_UNESCAPED_UNICODE));
        }

        // Off: each speaker's lines go to be rewritten into their dialect, as before.
        $this->rewrites = $this->speech = [];
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request($dialogue))->assertSuccessful();
        $this->assertCount(2, $this->rewrites, 'one rewrite for each dialect');
    }

    public function test_a_members_own_voice_reads_their_words_in_the_chosen_accent(): void
    {
        // The site's own key list, as an own voice chooses among its keys itself.
        $this->app->forgetInstance(GeminiKeyManager::class);
        SiteSetting::set('voice_cloning_audience', VoiceCloningAccess::AUDIENCE_EVERYONE);
        $member = $this->member(['voice_cloning_enabled' => true]);
        $own = fn (string $id): ClonedVoice => ClonedVoice::factory()->ready()->forUser($member)->create(['provider_voice_key' => $id, 'language_code' => 'ar-XA']);

        $kept = $this->speak($member, 'cloned_'.$own('voice_own')->id, 'ar-SA', true);
        $this->assertSame('done', $kept->status, (string) $kept->error_message);
        $this->assertSame([], $this->rewrites, 'nothing went to the text model');
        $content = $this->speech[0]['input'][0]['content'][0];
        $this->assertSame(self::WORDS, $content['text']);
        $this->assertStringContainsString('Najdi Saudi', (string) ($content['annotations'][0]['style'] ?? ''), 'the accent is still asked for');
        $this->assertStringContainsString(KeepWords::direction(true), (string) ($content['annotations'][0]['style'] ?? ''), 'and the voice is told the words stay');

        // Off: rewritten, as before.
        $this->rewrites = $this->speech = [];
        $this->assertSame('done', $this->speak($member, 'cloned_'.$own('voice_other')->id, 'ar-SA', false)->status);
        $this->assertCount(1, $this->rewrites);
        $this->assertSame(self::REWRITTEN, $this->speech[0]['input'][0]['content'][0]['text']);
        $this->assertStringNotContainsString('exactly as it is written', (string) ($this->speech[0]['input'][0]['content'][0]['annotations'][0]['style'] ?? ''), 'directed as before');
    }

    public function test_a_long_script_made_in_pieces_keeps_every_word_too(): void
    {
        // The check of each piece listens with another model; here only the rewrite is counted.
        config(['services.gemini_tts.check_pieces' => false]);
        $this->actingAs($this->member());
        [$a, $b] = $this->twoPremiumVoices();

        $sentences = [];
        for ($i = 1; $i <= 30; $i++) {
            $sentences[] = "الجملة رقم {$i}: أنا عايز أروح السوق النهارده عشان أشتري عيش ولبن وفاكهة طازة للعيلة كلها.";
        }
        $long = implode(' ', $sentences);
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['content' => $long, 'keep_words' => '1']))->assertSuccessful();

        $this->assertSame('done', AudioGeneration::query()->latest('id')->firstOrFail()->status);
        $this->assertGreaterThan(1, count($this->speech), 'made in pieces');
        $this->assertSame([], $this->rewrites, 'no piece went to the text model');
        $spoken = implode(' ', array_map(fn (array $body): string => $body['contents'][0]['parts'][0]['text'], $this->speech));
        $this->assertSame(preg_replace('/\s+/u', '', $long), preg_replace('/\s+/u', '', $spoken), 'every word, in order');

        // A long dialogue, each speaker with a dialect of their own.
        $this->rewrites = $this->speech = [];
        $lines = [];
        for ($i = 1; $i <= 40; $i++) {
            $lines[] = ($i % 2 === 1 ? 'سلطان' : 'نورة').": السطر رقم {$i}: أنا عايز أحكي لك حكاية طويلة النهارده.";
        }
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request([
            'content' => implode("\n", $lines),
            'voice_key' => $a['key'],
            'dialect' => 'ar-SA',
            'is_dialogue' => true,
            'dialogue_speakers' => [['name' => 'سلطان', 'voice' => $a['key']], ['name' => 'نورة', 'voice' => $b['key'], 'dialect' => 'ar-LB']],
            'keep_words' => '1',
        ]))->assertSuccessful();

        $this->assertSame('done', AudioGeneration::query()->latest('id')->firstOrFail()->status);
        $this->assertGreaterThan(1, count($this->speech), 'made in pieces');
        $this->assertSame([], $this->rewrites, 'no line went to the text model');
    }

    public function test_a_designed_voice_reads_the_members_words_when_it_is_on(): void
    {
        SiteSetting::set('voice_design_audience', VoiceDesign::AUDIENCE_EVERYONE, VoiceDesign::GROUP);
        $member = $this->member(['voice_design_enabled' => true]);
        Storage::disk('public')->put('audio/designed/t/voice_designed.wav', 'RIFF....WAVE');
        $voice = DesignedVoice::query()->create([
            'user_id' => $member->id, 'status' => DesignedVoice::SAVED, 'batch' => 'b-1', 'name' => 'Captain',
            'description' => 'A gruff old sea captain.', 'language' => 'ar', 'preview_text' => 'مرحبا',
            'preview_audio_path' => 'audio/designed/t/voice_designed.wav', 'provider_voice_key' => 'voice_designed',
            'key_name' => 'GEMINI_TTS_API_KEY', 'take' => 1, 'kept_at' => now(),
            'metadata' => ['site' => VoiceDesignService::siteTag()],
        ]);

        $kept = $this->speak($member, $voice->voiceKey(), 'ar-SA', true);
        $this->assertSame('done', $kept->status, (string) $kept->error_message);
        $this->assertSame([], $this->rewrites, 'nothing went to the text model');
        $this->assertSame(self::WORDS, $this->speech[0]['input'][0]['content'][0]['text']);

        // Off: rewritten, as before.
        $this->rewrites = $this->speech = [];
        $this->assertSame('done', $this->speak($member, $voice->voiceKey(), 'ar-SA', false)->status);
        $this->assertCount(1, $this->rewrites);
        $this->assertSame(self::REWRITTEN, $this->speech[0]['input'][0]['content'][0]['text']);
    }

    public function test_it_is_only_for_premium_voices(): void
    {
        $this->assertTrue(KeepWords::asked('1', 'hd'));
        $this->assertTrue(KeepWords::asked(true, 'hd'));
        $this->assertFalse(KeepWords::asked('1', 'standard'));
        $this->assertFalse(KeepWords::asked('0', 'hd'));
        $this->assertFalse(KeepWords::asked(null, 'hd'));
        $this->assertFalse(KeepWords::on(null));

        $this->assertSame('', KeepWords::direction(false));

        $this->actingAs($this->member());
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['keep_words' => 'sometimes']))
            ->assertStatus(422)->assertJsonValidationErrors(['keep_words']);
    }

    public function test_it_is_left_out_while_the_text_is_translated_first(): void
    {
        $this->actingAs($this->member());

        // A translation is not the member's own words: the switch does nothing with it.
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['keep_words' => '1', 'translate' => true]))->assertSuccessful();

        $this->assertFalse(KeepWords::on(AudioGeneration::query()->latest('id')->firstOrFail()));
    }

    public function test_the_saved_copy_of_a_voice_is_the_same_unless_it_is_on(): void
    {
        $key = new \ReflectionMethod(TtsService::class, 'buildAdvancedCacheKey');
        $config = ['voice_name' => 'Kore', 'dialect' => 'ar-SA', 'performance_style' => 'neutral', 'emotion' => 'neutral'];
        $of = fn (array $extra): string => $key->invoke(app(TtsService::class), self::WORDS, 'ar', $config + $extra, 'gemini');

        $this->assertSame($of([]), $of([KeepWords::KEY => false]), 'off changes nothing');
        $this->assertNotSame($of([]), $of([KeepWords::KEY => true]), 'on is its own recording');
    }

    public function test_reusing_a_voice_brings_the_switch_back_as_it_was_made(): void
    {
        $member = $this->member();
        $this->actingAs($member);
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request(['keep_words' => '1']))->assertSuccessful();
        $kept = AudioGeneration::query()->latest('id')->firstOrFail();
        $this->postJsonLocalizedRoute('dashboard.generate', $this->request())->assertSuccessful();
        $plain = AudioGeneration::query()->latest('id')->firstOrFail();

        $this->assertTrue($kept->reusableSettings()[KeepWords::KEY]);

        $this->get($this->localizedRoute('dashboard').'?reuse='.$kept->displayNumber())->assertOk()
            ->assertSee('id="keepWordsToggle" aria-describedby="keepWordsHint" checked', false);
        $this->get($this->localizedRoute('dashboard').'?reuse='.$plain->displayNumber())->assertOk()
            ->assertSee('id="keepWordsToggle" aria-describedby="keepWordsHint" >', false);
    }

    public function test_the_studio_offers_it_in_both_languages_and_only_with_premium_voices(): void
    {
        $this->actingAs($this->member());
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('dashboard')->assertOk()
                ->assertSee('id="keepWordsRow"', false)
                ->assertSee('name="keep_words" id="keepWordsInput" value="0"', false)
                ->assertSee(__('ui.dashboard.keep_words.title', [], $locale), false);
        }
        $this->assertNotSame(__('ui.dashboard.keep_words.off', [], 'en'), __('ui.dashboard.keep_words.off', [], 'ar'));

        // The free plan's standard voices have no dialect to rewrite into: the switch is not there.
        Plan::factory()->create(['slug' => 'free', 'price_cents' => 0, 'voice_tier' => 'standard', 'monthly_chars' => 50000]);
        app()->setLocale('en');
        $this->actingAs(User::factory()->create())->getLocalizedRoute('dashboard')->assertOk()->assertDontSee('id="keepWordsRow"', false);
    }

    public function test_the_free_demo_has_the_same_switch(): void
    {
        Plan::factory()->create(['slug' => 'free', 'price_cents' => 0, 'voice_tier' => 'standard', 'monthly_chars' => 50000]);
        $this->actingAs(User::factory()->create());
        $demo = fn (array $choice): array => $choice + ['text' => self::WORDS] + array_diff_key($this->request(), ['content' => 1]);

        // On: the member's own words are spoken, nothing is rewritten, and the voice's record says so.
        $this->postJsonLocalizedRoute('demo.preview', $demo(['keep_words' => '1']))->assertOk()->assertJsonPath('ok', true);
        $this->assertSame([], $this->rewrites, 'nothing went to the text model');
        $part = $this->speech[0]['contents'][0]['parts'][0];
        $this->assertSame(self::WORDS, $part['text']);
        $this->assertStringContainsString(KeepWords::direction(true), $part['speech_metadata']['style']);
        $this->assertTrue(DemoVoiceGeneration::query()->latest('id')->firstOrFail()->metadata[KeepWords::KEY]);

        // Off: rewritten into the dialect, as before.
        $this->rewrites = $this->speech = [];
        $this->postJsonLocalizedRoute('demo.preview', $demo([]))->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(self::REWRITTEN, $this->speech[0]['contents'][0]['parts'][0]['text']);
        $this->assertArrayNotHasKey(KeepWords::KEY, (array) DemoVoiceGeneration::query()->latest('id')->firstOrFail()->metadata);

        // With a translation first it is left out: a translation is never the member's own words.
        $this->postJsonLocalizedRoute('demo.preview', $demo(['keep_words' => '1', 'translate' => true]))->assertOk()->assertJsonPath('ok', true);
        $this->assertArrayNotHasKey(KeepWords::KEY, (array) DemoVoiceGeneration::query()->latest('id')->firstOrFail()->metadata);

        // Their studio carries the row in both languages.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('dashboard')->assertOk()
                ->assertSee('id="keepWordsRow"', false)
                ->assertSee('name="keep_words" id="keepWordsInput" value="0"', false)
                ->assertSee(__('ui.dashboard.keep_words.title', [], $locale), false);
        }
    }

    /**
     * A member's own or designed voice, spoken the way the studio queues it.
     */
    private function speak(User $member, string $voiceName, string $dialect, bool $keepWords): AudioGeneration
    {
        $generation = AudioGeneration::create([
            'user_id' => $member->id,
            'input_text' => self::WORDS,
            'source_language' => 'ar',
            'target_language' => 'ar',
            'voice_tier' => 'hd',
            'voice_name' => $voiceName,
            'dialect' => $dialect,
            'performance_style' => 'neutral',
            'emotion' => 'neutral',
            'translate' => false,
            'status' => 'processing',
            'settings_snapshot' => $keepWords ? [KeepWords::KEY => true] : null,
        ]);

        (new GenerateAudioJob($generation->id))->handle(app(TranslationService::class), app(TtsService::class));

        return $generation->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function request(array $overrides = []): array
    {
        return $overrides + [
            'content' => self::WORDS,
            'target_language' => 'ar',
            'translate' => false,
            'voice_tier' => 'hd',
            'voice_key' => $this->twoPremiumVoices()[0]['key'],
            'dialect' => 'ar-SA',
            'performance_style' => 'neutral',
            'emotion' => 'neutral',
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function member(array $plan = []): User
    {
        $user = User::factory()->create();
        Subscription::query()->create(['user_id' => $user->id, 'status' => 'active', 'plan_id' => Plan::factory()->create($plan + [
            'slug' => 'keep-words-test',
            'price_cents' => 2999,
            'voice_tier' => 'hd',
            'tts_provider_policy' => 'auto',
            'dialogue_enabled' => true,
            'monthly_chars' => 500000,
            'monthly_requests' => 0,
            'max_chars_per_request' => 10000,
        ])->id]);

        return $user;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function twoPremiumVoices(): array
    {
        $voices = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd');

        return [$voices->firstWhere('gender', 'male'), $voices->firstWhere('gender', 'female')];
    }
}
