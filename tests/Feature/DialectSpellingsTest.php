<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Tts\GeminiKeyManager;
use App\Services\Tts\TtsRoutingService;
use App\Support\ArabicDialects;
use App\Support\Pronunciations;
use App\Support\SpeechText;
use App\Support\UsageEstimator;
use App\Support\VoiceCatalog;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A variety's own fixed spellings (App\Support\ArabicDialects::SPELLINGS): in an Iraqi voice
 * «جهال» is written «جُهال» before the voice reads it, for every member and without anything
 * saved in the «النطق» panel. A note to the voice alone was followed on some takes and not on
 * others. Speech is always faked here: no real audio is generated.
 */
class DialectSpellingsTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'وإذا عندچ جهال... أووووو! هنا عالم ثاني!';

    /** Transcripts sent to the text model that rewrites a script into a dialect. */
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
            if (isset($body['generationConfig']['speechConfig'])) {
                $this->speech[] = $body;

                return Http::response(['candidates' => [['content' => ['parts' => [[
                    'inlineData' => ['mimeType' => 'audio/l16', 'data' => base64_encode(pack('v*', 0, 1200, 2400, 1200, 0, -1200))],
                ]]]]]]);
            }
            // The text model: the script comes back as it went (it is already in the dialect).
            $prompt = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            $transcript = trim((string) substr($prompt, (int) strrpos($prompt, "Transcript:\n") + strlen("Transcript:\n")));
            $this->rewrites[] = $transcript;

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $transcript]]]]]]);
        });
    }

    public function test_the_word_and_its_joined_forms_get_their_damma_and_nothing_else_changes(): void
    {
        $iraqi = fn (string $text): string => SpeechText::forDialect($text, 'ar-IQ')['text'];

        $this->assertSame('وإذا عندچ جُهال... أووووو! هنا عالم ثاني!', $iraqi(self::TEXT));
        $this->assertSame('الجُهال يلعبون، وجُهال الجيران وياهم', $iraqi('الجهال يلعبون، وجهال الجيران وياهم'));
        $this->assertSame('للجُهال وبالجُهال', $iraqi('للجهال وبالجهال'));
        $this->assertSame('جُهالي وجُهالنا وجُهالچ', $iraqi('جهالي وجهالنا وجهالچ'));

        // Another word, or the writer's own marks: left as written.
        foreach (['جهالة الناس', 'جَهال', 'الجُهّال', 'جهّال', 'تجاهل', '[جهال] <جهال>', 'Hello'] as $kept) {
            $this->assertSame($kept, $iraqi($kept), $kept);
        }
        $this->assertSame(['جُهال'], SpeechText::forDialect(self::TEXT, 'ar-IQ')['keep']);
        $this->assertSame(['الجُهال'], SpeechText::forDialect('الجهال', 'ar-IQ')['keep']);
    }

    public function test_only_iraqi_varieties_take_it(): void
    {
        foreach (['ar-IQ', 'ar-IQ-BS', 'ar-IQ-MS', 'ar_iq', 'AR-IQ-NJ'] as $code) {
            $this->assertStringContainsString('جُهال', SpeechText::forDialect(self::TEXT, $code)['text'], $code);
        }
        foreach (['ar-SA', 'ar-EG', 'ar-KW', 'ar-XA', 'ar', 'en-US', '', null] as $code) {
            $this->assertSame(['text' => self::TEXT, 'keep' => []], SpeechText::forDialect(self::TEXT, $code), (string) $code);
        }
        foreach (array_keys(ArabicDialects::SPELLINGS) as $family) {
            $this->assertNotNull(ArabicDialects::markers($family), $family.' is a variety the site has');
            foreach (ArabicDialects::SPELLINGS[$family] as $word => $spoken) {
                $this->assertSame(Pronunciations::key($word), Pronunciations::key($spoken), $word.': the same letters, with marks');
                $this->assertNotSame($word, $spoken);
            }
        }
    }

    public function test_in_a_dialogue_only_the_iraqi_speakers_lines_take_it(): void
    {
        $script = "علي: عندي جهال اثنين\nمنى: الجهال حلوين\nوبعدين الجهال يكبرون\nعلي: إي والله جهال";
        $written = SpeechText::forDialect($script, null, ['علي', 'منى'], ['علي' => 'ar-IQ', 'منى' => 'ar-EG']);

        $this->assertSame("علي: عندي جُهال اثنين\nمنى: الجهال حلوين\nوبعدين الجهال يكبرون\nعلي: إي والله جُهال", $written['text']);
        $this->assertSame(['جُهال'], $written['keep']);

        // A speaker with no variety of their own never takes the speaker's before them.
        $this->assertSame(
            "علي: عندي جُهال\nمنى: الجهال حلوين\nعلي: جُهال",
            SpeechText::forDialect("علي: عندي جهال\nمنى: الجهال حلوين\nعلي: جهال", null, ['علي', 'منى'], ['علي' => 'ar-IQ'])['text'],
        );
        // …but takes the script's, when the script has one.
        $this->assertSame(
            "علي: عندي جهال\nمنى: الجُهال حلوين",
            SpeechText::forDialect("علي: عندي جهال\nمنى: الجهال حلوين", 'ar-IQ', ['علي', 'منى'], ['علي' => 'ar-EG'])['text'],
        );
        // No variety of their own: the script's.
        $this->assertSame(
            "علي: عندي جُهال\nمنى: الجُهال حلوين",
            SpeechText::forDialect("علي: عندي جهال\nمنى: الجهال حلوين", 'ar-IQ', ['علي', 'منى'], ['علي' => '', 'منى' => null])['text'],
        );
        // A speaker called «جهال» keeps their name.
        $this->assertSame('جهال: شلونكم يا جُهال', SpeechText::forDialect('جهال: شلونكم يا جهال', 'ar-IQ', ['جهال'])['text']);
    }

    public function test_an_iraqi_voice_reads_the_word_with_its_damma_with_the_panel_off_and_nothing_saved(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::OFF);
        $generation = $this->speak($this->member(), self::TEXT, 'ar-IQ');

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $part = $this->speech[0]['contents'][0]['parts'][0];
        $this->assertSame('وإذا عندچ جُهال... أووووو! هنا عالم ثاني!', $part['text'], 'what the voice reads');
        $this->assertStringContainsString('the word «جُهال» is written the way it is said', $part['speech_metadata']['style'], 'and it is told the spelling stays');
        // The dialect rewrite never saw the word, so it cannot respell it.
        $this->assertNotSame([], $this->rewrites);
        $this->assertStringNotContainsString('جهال', implode("\n", $this->rewrites));
        $this->assertStringNotContainsString('جُهال', implode("\n", $this->rewrites));

        // The member's text, their history and what they are charged stay as they wrote it.
        $this->assertSame(self::TEXT, $generation->input_text);
        $this->assertSame(UsageEstimator::estimate(self::TEXT, 'hd')['chars'], (int) $generation->billable_chars);
        $this->assertSame(['جُهال'], $generation->settings_snapshot['dialect_spellings'] ?? null);
        $this->assertArrayNotHasKey('pronounce', (array) $generation->settings_snapshot, 'not the member\'s own words');
        $this->assertStringContainsString('جُهال', (string) ($generation->settings_snapshot['spoken_text'] ?? ''));
    }

    public function test_another_dialect_reads_the_text_as_written(): void
    {
        $generation = $this->speak($this->member(), self::TEXT, 'ar-SA');

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $this->assertStringNotContainsString('جُهال', json_encode($this->speech, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('dialect_spellings', (array) $generation->settings_snapshot);
    }

    public function test_a_members_own_saved_word_comes_first(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
        $member = $this->member();
        Pronunciation::query()->create(['user_id' => $member->id, 'word' => 'جهال', 'word_key' => Pronunciations::key('جهال'), 'spoken' => 'جَهّال']);

        $generation = $this->speak($member, self::TEXT, 'ar-IQ');

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $text = $this->speech[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('جَهّال', $text, 'their own way');
        $this->assertStringNotContainsString('جُهال', $text);
        $this->assertSame(['جَهّال'], $generation->settings_snapshot['pronounce'] ?? null);
    }

    public function test_the_demo_voice_takes_it_too(): void
    {
        // The demo is the free plan's.
        Plan::factory()->create(['slug' => 'free', 'price_cents' => 0, 'voice_tier' => 'standard', 'monthly_chars' => 50000]);
        $voice = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd')->first();

        $this->actingAs(User::factory()->create())->postJsonLocalizedRoute('demo.preview', [
            'text' => self::TEXT,
            'target_language' => 'ar',
            'voice_tier' => 'hd',
            'voice_key' => $voice['key'],
            'dialect' => 'ar-IQ',
            'performance_style' => 'neutral',
            'emotion' => 'neutral',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertStringContainsString('جُهال', $this->speech[0]['contents'][0]['parts'][0]['text']);
    }

    private function speak(User $member, string $text, string $dialect): AudioGeneration
    {
        $voice = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd')->first();
        $this->actingAs($member)->postJsonLocalizedRoute('dashboard.generate', [
            'content' => $text,
            'target_language' => 'ar',
            'translate' => false,
            'voice_tier' => 'hd',
            'voice_key' => $voice['key'],
            'dialect' => $dialect,
            'performance_style' => 'neutral',
            'emotion' => 'neutral',
        ])->assertSuccessful();

        return AudioGeneration::query()->latest('id')->firstOrFail();
    }

    private function member(): User
    {
        $user = User::factory()->create(['registration_ip' => '203.0.113.91']);
        Subscription::query()->create(['user_id' => $user->id, 'status' => 'active', 'plan_id' => Plan::factory()->create([
            'slug' => 'dialect-spellings-test',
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
}
