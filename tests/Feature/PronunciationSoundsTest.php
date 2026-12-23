<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Tts\GeminiKeyManager;
use App\Services\Tts\GeminiTtsProvider;
use App\Services\Tts\TtsRoutingService;
use App\Services\TtsService;
use App\Support\Pronunciations;
use App\Support\VoiceCatalog;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * A member's own saved words: the voice is told the sound of each marked letter as well as the
 * spelling (App\Support\Pronunciations::direction), in a single voice. The words a dialect writes
 * its own way for every member («جُهال»), dialogues and other members' voices are told as before.
 * Speech is always faked here: no real audio is generated.
 */
class PronunciationSoundsTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'كتبت كلمة سمك، وما فيه شي هتحلك مني، وعندي جهال.';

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

    public function test_the_direction_is_the_one_heard_in_the_listening_test(): void
    {
        $words = ['سُمْك', 'حِلْم', 'حُلا', 'هَتْحُلَّك'];

        $this->assertSame(
            'Pronounce these words exactly as they are written, following every vowel mark and letter: «سُمْك», «حِلْم», «حُلا», «هَتْحُلَّك», '
            .'that is, in «سُمْك» its س is said with a short "u" (damma), its م is said with no vowel (sukun); '
            .'in «حِلْم» its ح is said with a short "i" (kasra), its ل is said with no vowel (sukun); '
            .'in «حُلا» its ح is said with a short "u" (damma); '
            .'in «هَتْحُلَّك» its ه is said with a short "a" (fatha), its ت is said with no vowel (sukun), its ح is said with a short "u" (damma), its ل is said with a short "a" (fatha) and doubled (shadda); '
            .'even where the dialect or accent asked for would say them another way. '
            .'Say them at the same pace, pitch and loudness as the rest of the text, with no stress, pause or slowing.',
            Pronunciations::direction(implode(' ', $words), $words, $words),
        );
        $this->assertSame(
            'Pronounce this word exactly as it is written, following every vowel mark and letter: «هتحُلك», '
            .'that is, in «هتحُلك» its ح is said with a short "u" (damma); '
            .'even where the dialect or accent asked for would say it another way. '
            .'Say it at the same pace, pitch and loudness as the rest of the text, with no stress, pause or slowing.',
            Pronunciations::direction('هتحُلك', ['هتحُلك'], ['هتحُلك']),
        );
    }

    public function test_a_shadda_and_its_vowel_are_told_the_same_whichever_was_typed_first(): void
    {
        foreach (["حُل\u{0651}\u{064E}ك", "حُل\u{064E}\u{0651}ك"] as $word) {
            $this->assertStringContainsString('its ل is said with a short "a" (fatha) and doubled (shadda); even', Pronunciations::direction($word, [$word], [$word]));
        }
    }

    public function test_a_word_with_no_mark_to_tell_is_told_as_before(): void
    {
        // Another spelling, an English word, and marks that were not in the listening tests (tanween, dagger alef).
        foreach (['هتحولك', 'Win', 'إيه آي', 'شكرًا', 'هٰذا'] as $word) {
            $this->assertSame(Pronunciations::direction($word, [$word]), Pronunciations::direction($word, [$word], [$word]), $word);
        }
        // A word that is not in the text is not told either.
        $this->assertSame(Pronunciations::direction('هتحولك', ['هتحولك']), Pronunciations::direction('هتحولك', ['هتحولك'], ['سُمْك']));
    }

    public function test_the_note_never_grows_past_the_longest_one_heard(): void
    {
        // The longest a member can save (five words, 80 characters), every letter marked, and short words after it.
        $long = mb_substr(implode(' ', array_fill(0, 5, 'بَتَثَجَحَ')), 0, Pronunciations::SPOKEN_MAX);
        $words = [$long, ...array_map(fn (string $letter): string => $letter.'ُلك', ['ب', 'ت', 'ج', 'ح', 'د', 'ر', 'س', 'ش', 'ص', 'ض', 'ط', 'ع', 'غ', 'ف'])];
        $text = implode(' ', $words);
        $direction = Pronunciations::direction($text, $words, $words);

        $heard = ['سُمْك', 'حِلْم', 'حُلا', 'هَتْحُلَّك'];
        $note = fn (string $said, array $of): int => mb_strlen($said) - mb_strlen(Pronunciations::direction(implode(' ', $of), $of));
        $longest = $note(Pronunciations::direction(implode(' ', $heard), $heard, $heard), $heard);
        $this->assertLessThanOrEqual($longest, $note($direction, $words));
        $this->assertStringNotContainsString("in «{$long}»", $direction, 'too long to spell out');
        $this->assertStringContainsString('in «بُلك» its ب is said with a short "u" (damma)', $direction, 'a shorter word still is');
        foreach ($words as $word) {
            $this->assertStringContainsString("«{$word}»", $direction, 'and every word is still named');
        }
    }

    public function test_the_studio_voice_is_told_the_sounds_of_the_members_words_and_not_of_the_dialects_own(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
        $member = $this->member();
        $this->word($member, 'هتحلك', 'هتحُلك');

        $generation = $this->speak($member, self::TEXT, 'ar-IQ');

        $this->assertSame('done', $generation->status, (string) $generation->error_message);
        $part = $this->speech[0]['contents'][0]['parts'][0];
        $this->assertSame('كتبت كلمة سمك، وما فيه شي هتحُلك مني، وعندي جُهال.', $part['text'], 'the text the voice reads does not change');
        $this->assertStringStartsWith(
            'Pronounce these words exactly as they are written, following every vowel mark and letter: «هتحُلك», «جُهال», '
            .'that is, in «هتحُلك» its ح is said with a short "u" (damma); even where',
            $part['speech_metadata']['style'],
        );
        $this->assertStringNotContainsString('its ج', $part['speech_metadata']['style'], 'the dialect\'s own spelling is told as before');
    }

    public function test_a_member_with_nothing_saved_hears_no_change(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);

        $this->speak($this->member(), self::TEXT, 'ar-IQ');

        $this->assertStringStartsWith(
            'Pronounce this word exactly as it is written, following every vowel mark and letter: «جُهال», even where the dialect or accent asked for would say it another way. '
            .'Say it at the same pace, pitch and loudness as the rest of the text, with no stress, pause or slowing.',
            $this->speech[0]['contents'][0]['parts'][0]['speech_metadata']['style'],
        );
    }

    public function test_admin_accounts_only_a_members_saved_words_change_nothing(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ADMINS);
        $member = $this->member();
        $this->word($member, 'هتحلك', 'هتحُلك');

        $this->speak($member, self::TEXT, 'ar-SA');
        $style = $this->speech[0]['contents'][0]['parts'][0]['speech_metadata']['style'];
        $this->assertStringNotContainsString('that is, in', $style);
        $this->assertStringNotContainsString('هتحُلك', json_encode($this->speech[0], JSON_UNESCAPED_UNICODE));

        $member->forceFill(['is_admin' => true])->save();
        $this->speak($member, self::TEXT, 'ar-SA');
        $this->assertStringContainsString('that is, in «هتحُلك» its ح is said with a short "u" (damma); even where', $this->speech[1]['contents'][0]['parts'][0]['speech_metadata']['style']);
    }

    public function test_the_demo_voice_is_told_too(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
        Plan::factory()->create(['slug' => 'free', 'price_cents' => 0, 'voice_tier' => 'standard', 'monthly_chars' => 50000]);
        $voice = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd')->first();
        $member = User::factory()->create();
        $this->word($member, 'هتحلك', 'هتحُلك');

        $this->actingAs($member)->postJsonLocalizedRoute('demo.preview', [
            'text' => self::TEXT,
            'target_language' => 'ar',
            'voice_tier' => 'hd',
            'voice_key' => $voice['key'],
            'dialect' => 'ar-IQ',
            'performance_style' => 'neutral',
            'emotion' => 'neutral',
        ])->assertOk()->assertJsonPath('ok', true);

        $style = $this->speech[0]['contents'][0]['parts'][0]['speech_metadata']['style'];
        $this->assertStringContainsString('that is, in «هتحُلك» its ح is said with a short "u" (damma); even where', $style);
        $this->assertStringNotContainsString('its ج', $style);
    }

    public function test_a_dialogue_is_told_as_before(): void
    {
        config(['services.gemini_tts.dialect_rewrite' => false]);
        $script = "Sara: ما فيه شي هتحُلك\nOmar: صح";
        $speakers = [['name' => 'Sara', 'voice_name' => 'Kore'], ['name' => 'Omar', 'voice_name' => 'Puck']];

        app(GeminiTtsProvider::class)->synthesize($script, 'ar', ['speakers' => $speakers, 'pronounce' => ['هتحُلك']]);
        app(GeminiTtsProvider::class)->synthesize($script, 'ar', ['speakers' => $speakers, 'pronounce' => ['هتحُلك'], 'pronounce_sounds' => ['هتحُلك']]);

        $this->assertSame($this->speech[0], $this->speech[1]);
        $this->assertStringContainsString('«هتحُلك», even where', json_encode($this->speech[1], JSON_UNESCAPED_UNICODE));
    }

    public function test_a_kept_recording_made_before_the_sounds_were_told_is_not_given_back(): void
    {
        $key = new \ReflectionMethod(TtsService::class, 'buildAdvancedCacheKey');
        $service = app(TtsService::class);
        $config = ['voice_name' => 'Kore', 'tier' => 'hd', 'pronounce' => ['هتحُلك']];

        $this->assertNotSame(
            $key->invoke($service, 'هتحُلك', 'ar', $config, 'gemini'),
            $key->invoke($service, 'هتحُلك', 'ar', $config + ['pronounce_sounds' => ['هتحُلك']], 'gemini'),
        );
    }

    public function test_a_saved_word_changes_only_that_word_only_for_its_member_and_nothing_is_left_when_it_is_removed(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
        // The saved word among its look-alikes: longer and shorter words, and one with a letter joined.
        $text = 'سمك وسمكة والسمك وسمكي، علم ومعلم وعلمي، وما فيه شي هتحلك ولا هتحلكم مني.';
        $mine = $this->member('mine');
        $other = $this->member('other');
        $this->word($other, 'علم', 'عَلَم');
        $make = function (User $member) use ($text): array {
            $this->speak($member, $text, 'ar-SA');

            return array_pop($this->speech)['contents'][0]['parts'][0];
        };

        $mineBefore = $make($mine);
        $otherBefore = $make($other);
        $this->assertSame($text, $mineBefore['text']);
        $this->assertStringContainsString('، عَلَم ومعلم وعلمي،', $otherBefore['text']);

        // Two words saved in the panel: the text changes in those two places and nowhere else.
        $save = fn (string $word, string $spoken) => $this->actingAs($mine)
            ->postJsonLocalizedRoute('dashboard.pronunciations.save', ['word' => $word, 'spoken' => $spoken])->assertOk();
        $save('سمك', 'سُمْك');
        $save('هتحلك', 'هتحُلك');
        $with = $make($mine);
        $this->assertSame('سُمْك وسمكة والسمك وسمكي، علم ومعلم وعلمي، وما فيه شي هتحُلك ولا هتحلكم مني.', $with['text']);
        $this->assertStringContainsString('«سُمْك»', $with['speech_metadata']['style']);
        $this->assertStringContainsString('«هتحُلك»', $with['speech_metadata']['style']);
        // The other member's voice of the very same text is what it was, to the letter.
        $this->assertSame($otherBefore, $make($other));

        // One removed: the other one stays, and no trace of the first is sent.
        $remove = fn (string $word) => $this->actingAs($mine)->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
            ValidateCsrfToken::class,
        ])->deleteJson($this->localizedRoute('dashboard.pronunciations.save').'/'
            .Pronunciation::query()->where('user_id', $mine->id)->where('word_key', Pronunciations::key($word))->value('id'))->assertOk();
        $remove('سمك');
        $left = $make($mine);
        $this->assertSame('سمك وسمكة والسمك وسمكي، علم ومعلم وعلمي، وما فيه شي هتحُلك ولا هتحلكم مني.', $left['text']);
        $this->assertStringNotContainsString('سُمْك', json_encode($left, JSON_UNESCAPED_UNICODE));

        // Both removed: the request for the voice is the one from before anything was saved, to the letter.
        $remove('هتحلك')->assertJsonCount(0, 'items');
        $this->assertSame($mineBefore, $make($mine));
        $this->assertDatabaseMissing('pronunciations', ['user_id' => $mine->id]);
        // The other member still has theirs.
        $this->assertDatabaseHas('pronunciations', ['user_id' => $other->id, 'spoken' => 'عَلَم']);
        $this->assertSame($otherBefore, $make($other));
    }

    public function test_after_a_word_is_removed_a_kept_recording_of_it_is_never_given_back(): void
    {
        config(['services.gemini_tts.dialect_rewrite' => false]);
        // As the developer API asks: it may get the kept recording of an identical request.
        $service = app(TtsService::class);
        $voice = collect(VoiceCatalog::publicCatalog()['ar'])->where('tier', 'hd')->first();
        $ask = fn (string $text, array $words) => $service->synthesizeAdvanced($text, 'ar', [
            'voice_key' => $voice['key'], 'tier' => 'hd', 'pronounce' => $words, 'pronounce_sounds' => $words,
        ]);

        $plain = fn (): array => $ask('وما فيه شي هتحلك مني.', []);
        $withWord = fn (): array => $ask('وما فيه شي هتحُلك مني.', ['هتحُلك']);

        $plain();
        $keptPlain = $plain();
        $withWord();
        $keptWithWord = $withWord();
        $this->assertSame(['cache', 'cache'], [$keptPlain['provider'], $keptWithWord['provider']]);
        $this->assertNotSame($keptPlain['audio_path'], $keptWithWord['audio_path']);

        // The word is removed: the same request as before it was saved, and the recording from then.
        $this->assertSame($keptPlain['audio_path'], $plain()['audio_path']);
        $this->assertCount(2, $this->speech);
    }

    private function word(User $member, string $word, string $spoken): void
    {
        Pronunciation::query()->create(['user_id' => $member->id, 'word' => $word, 'word_key' => Pronunciations::key($word), 'spoken' => $spoken]);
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

    private function member(string $plan = 'one'): User
    {
        $user = User::factory()->create(['registration_ip' => $plan === 'other' ? '203.0.113.92' : '203.0.113.91']);
        Subscription::query()->create(['user_id' => $user->id, 'status' => 'active', 'plan_id' => Plan::factory()->create([
            'slug' => 'pronunciation-sounds-'.$plan,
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
