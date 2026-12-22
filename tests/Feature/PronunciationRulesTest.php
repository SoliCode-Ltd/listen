<?php

namespace Tests\Feature;

use App\Jobs\GenerateAudioJob;
use App\Models\AudioGeneration;
use App\Models\BlockedGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\Voice;
use App\Services\ContentSafety\TextContentCheck;
use App\Services\ProfanityFilter;
use App\Services\TranslationService;
use App\Services\TtsService;
use App\Services\VoiceCloningService;
use App\Support\GeminiVocalTags;
use App\Support\HiddenAudio;
use App\Support\Pronunciations;
use App\Support\PronunciationStats;
use App\Support\SpeechText;
use App\Support\Tashkeel\WordReadings;
use App\Support\VoiceCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The agreed rules for members' pronunciations beyond the matcher itself
 * (PronunciationMatcherTest): what the voice reads is checked like a typed text,
 * the words never stretch a text past its cap, how words are saved, who has the
 * panel, the dialect rewrite and the automatic readings, and the key migration.
 * Speech and the content reader are always faked: no audio is generated.
 */
class PronunciationRulesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{text: string, options: array<string, mixed>}> */
    private array $spoken = [];

    /** @var list<string> every text the content reader was given */
    private array $read = [];

    protected function setUp(): void
    {
        parent::setUp();
        SiteSetting::set(Pronunciations::SETTING, '1');
    }

    // ──────────────────────────────────────────────────────────────────
    //  A1: the content checks read what the voice reads
    // ──────────────────────────────────────────────────────────────────

    public function test_a_saved_word_cannot_make_the_studio_voice_say_a_refused_text(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        $this->fakeReader('forbidden');
        $member = User::factory()->create();
        $this->word($member, 'hello', 'forbidden');

        // Even with the typed text already allowed (a retry), the text the voice reads is read.
        foreach ([null, TextContentCheck::ALLOWED] as $before) {
            $generation = $this->generation($member, 'hello there', ['content_check' => $before]);
            GenerateAudioJob::dispatchSync($generation->id);

            $generation->refresh();
            $this->assertSame('failed', $generation->status);
            $this->assertSame(TextContentCheck::REFUSED, $generation->content_check);
            $this->assertSame('hello there', $generation->input_text, 'the history keeps what was typed');
        }
        $this->assertSame([], $this->spoken, 'no voice was made');
        $logged = BlockedGeneration::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
        $this->assertSame('hello there', $logged->input_text);
        $this->assertSame('forbidden there', $logged->metadata['spoken_text']);
        $this->assertContains('forbidden there', $this->read);
    }

    public function test_a_text_only_smoothing_changed_is_read_once(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        $this->fakeReader('forbidden');
        $member = User::factory()->create();

        GenerateAudioJob::dispatchSync($this->generation($member, 'Meet Dr. Lee today!!')->id);

        $this->assertSame(['Meet Dr. Lee today!!'], $this->read, 'no second reading without the member\'s words');
        $this->assertSame('Meet Dr Lee today!', $this->spoken[0]['text']);
    }

    public function test_a_saved_word_cannot_make_the_demo_say_a_refused_text(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        $this->fakeReader('forbidden');
        $member = User::factory()->create(['registration_ip' => '203.0.113.91']);
        $this->word($member, 'hello', 'forbidden');

        $this->actingAs($member)->postJsonLocalizedRoute('demo.preview', [
            'text' => 'hello there',
            'target_language' => 'en',
            'voice_tier' => 'standard',
            'voice_key' => VoiceCatalog::keyFromId((int) $this->standardVoice()->id),
        ])->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', __('ui.backend.generation_text_prohibited'));

        $this->assertSame([], $this->spoken, 'no voice was made');
        $this->assertSame(['hello there', 'forbidden there'], $this->read);
        $this->assertSame(0, (int) DemoVoiceGeneration::query()->count(), 'nothing kept or charged');
    }

    public function test_the_later_reading_reads_the_text_with_the_members_words(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->fakeReader('forbidden');
        $member = User::factory()->create();
        $this->word($member, 'hello', 'forbidden');
        $generation = $this->generation($member, 'hello there', ['content_check' => TextContentCheck::UNCHECKED, 'status' => 'done', 'audio_path' => 'audio/x.mp3']);
        Storage::disk('public')->put('audio/x.mp3', 'audio');

        $this->artisan('listen:recheck-unchecked-texts')->assertSuccessful();

        $generation->refresh();
        $this->assertSame(TextContentCheck::REFUSED, $generation->content_check);
        if (HiddenAudio::ready()) {
            $this->assertTrue(HiddenAudio::isHidden($generation));
        }
        $this->assertSame('forbidden there', BlockedGeneration::query()->sole()->metadata['spoken_text']);
    }

    public function test_the_later_reading_reads_what_the_voice_read_when_it_was_kept(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->fakeReader('forbidden');
        $member = User::factory()->create();
        // The word was deleted since, or applied to a translation: what the voice read was kept on it.
        $generation = $this->generation($member, 'hello there', [
            'content_check' => TextContentCheck::UNCHECKED, 'status' => 'done', 'audio_path' => 'audio/y.mp3',
            'settings_snapshot' => ['spoken_text' => 'forbidden there', 'pronounce' => ['forbidden']],
        ]);
        Storage::disk('public')->put('audio/y.mp3', 'audio');

        $this->artisan('listen:recheck-unchecked-texts')->assertSuccessful();

        $this->assertSame(TextContentCheck::REFUSED, $generation->fresh()->content_check);
        $this->assertSame(['hello there', 'forbidden there'], $this->read);
    }

    public function test_joined_letters_cannot_build_a_refused_word_even_with_the_reader_off(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        config(['listen.content_check.enabled' => false]);
        $member = User::factory()->create(['registration_ip' => '203.0.113.93']);
        // «ك» + «س» is a listed word the typed «كريم» never was.
        $this->word($member, 'ريم', 'س', true);
        $this->assertFalse(app(ProfanityFilter::class)->containsProfanity('هذا كريم جدا'));

        $generation = $this->generation($member, 'هذا كريم جدا', ['target_language' => 'ar', 'source_language' => 'ar']);
        GenerateAudioJob::dispatchSync($generation->id);

        $this->assertSame('failed', $generation->fresh()->status);
        if (HiddenAudio::ready()) {
            $this->assertSame(TextContentCheck::REFUSED, $generation->fresh()->content_check);
        }
        $this->assertSame([], $this->spoken, 'no voice was made');
        $logged = BlockedGeneration::query()->where('user_id', $member->id)->sole();
        $this->assertSame('هذا كريم جدا', $logged->input_text, 'logged as typed');
        $this->assertSame('كس', $logged->matched_term);
        $this->assertSame('words', $logged->metadata['check']);
        $this->assertSame('هذا كس جدا', $logged->metadata['spoken_text']);

        // The demo too, before speech, with nothing charged.
        $this->actingAs($member)->postJsonLocalizedRoute('demo.preview', [
            'text' => 'هذا كريم جدا', 'target_language' => 'ar', 'voice_tier' => 'standard',
            'voice_key' => VoiceCatalog::keyFromId((int) Voice::query()->firstOrCreate(['internal_voice_id' => 'ar-XA-Wavenet-A'], [
                'language' => 'ar', 'gender' => 'female', 'tier' => 'standard', 'display_name' => 'Huda',
                'provider' => 'google_cloud', 'provider_voice_id' => 'ar-XA-Wavenet-A', 'is_active' => true,
            ])->id),
        ])->assertStatus(422)->assertJsonPath('message', __('ui.backend.generation_text_prohibited'));
        $this->assertSame([], $this->spoken);
        $this->assertSame(0, (int) DemoVoiceGeneration::query()->count());
    }

    public function test_a_spelling_that_makes_a_refused_word_with_a_joined_letter_is_not_saved_with_them(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->withoutMiddleware([ValidateCsrfToken::class])
            ->postJson(route('dashboard.pronunciations.save'), ['word' => 'ريم', 'spoken' => 'س', 'with_prefixes' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['spoken']);
        // Without joined letters the spelling alone is fine.
        $this->actingAs($member)->withoutMiddleware([ValidateCsrfToken::class])
            ->postJson(route('dashboard.pronunciations.save'), ['word' => 'ريم', 'spoken' => 'رِيم', 'with_prefixes' => true])
            ->assertOk();
    }

    public function test_undo_brings_the_word_back_in_its_own_place(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($member)->withoutMiddleware([ValidateCsrfToken::class]);
        foreach (['محمد' => 'مُحَمَّد', 'Listen' => 'Lissen', 'علم' => 'عِلْم'] as $word => $spoken) {
            $this->postJson(route('dashboard.pronunciations.save'), ['word' => $word, 'spoken' => $spoken])->assertOk();
        }
        $before = array_column(Pronunciations::panelItems($member->id), 'word');
        $listen = Pronunciation::query()->where('word', 'Listen')->value('id');

        $this->deleteJson(route('dashboard.pronunciations.delete', $listen))->assertOk();
        $this->postJson(route('dashboard.pronunciations.save'), ['restore' => $listen, 'word' => 'Listen', 'spoken' => 'Lissen'])->assertOk();

        $this->assertSame($before, array_column(Pronunciations::panelItems($member->id), 'word'), 'the same order as before');
        $this->assertSame($listen, Pronunciation::query()->where('word', 'Listen')->value('id'));
        // Only once, only the member's own deleted row: anything else is a new word.
        $this->postJson(route('dashboard.pronunciations.save'), ['restore' => $listen, 'word' => 'Listen', 'spoken' => 'Lissen'])->assertOk();
        $this->assertSame(3, Pronunciation::query()->where('user_id', $member->id)->count());
        $this->actingAs($other)->postJson(route('dashboard.pronunciations.save'), ['restore' => 999, 'word' => 'GIF', 'spoken' => 'jif'])->assertOk();
        $this->assertNotSame(999, Pronunciation::query()->where('word', 'GIF')->value('id'));
    }

    public function test_a_word_too_long_says_which_field(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->withoutMiddleware([ValidateCsrfToken::class]);

        $this->postJson(route('dashboard.pronunciations.save'), ['word' => str_repeat('a', 61), 'spoken' => 'b'])
            ->assertStatus(422)->assertJsonPath('errors.word.0', __('ui.dashboard.pron.error_long_word'));
        $this->postJson(route('dashboard.pronunciations.save'), ['word' => 'a', 'spoken' => str_repeat('b', 81)])
            ->assertStatus(422)->assertJsonPath('errors.spoken.0', __('ui.dashboard.pron.error_long_spoken'));
    }

    public function test_a_listed_word_already_in_the_text_is_not_the_members(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        config(['listen.content_check.enabled' => false]);
        $member = User::factory()->create();
        $this->word($member, 'there', 'thair');
        // A translation brought a listed word in, not the member's words: made as before.
        $translation = $this->createMock(TranslationService::class);
        $translation->method('maybeTranslate')->willReturn('هذا كس there');
        $this->app->instance(TranslationService::class, $translation);

        GenerateAudioJob::dispatchSync($this->generation($member, 'hello there')->id);

        $this->assertCount(1, $this->spoken);
        $this->assertSame(0, (int) BlockedGeneration::query()->count());
    }

    public function test_the_later_reading_refuses_a_listed_word_the_members_words_built(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->fakeReader('forbidden');
        $member = User::factory()->create();
        $this->word($member, 'ريم', 'س', true);
        $generation = $this->generation($member, 'هذا كريم جدا', ['content_check' => TextContentCheck::UNCHECKED, 'status' => 'done', 'audio_path' => 'audio/z.mp3', 'target_language' => 'ar']);
        Storage::disk('public')->put('audio/z.mp3', 'audio');

        $this->artisan('listen:recheck-unchecked-texts')->assertSuccessful();

        $this->assertSame(TextContentCheck::REFUSED, $generation->fresh()->content_check);
        $this->assertSame(['هذا كريم جدا'], $this->read, 'the word list, not a second paid reading');
        $this->assertSame('كس', BlockedGeneration::query()->sole()->matched_term);
    }

    public function test_the_later_reading_leaves_a_listed_word_a_translation_brought(): void
    {
        $this->fakeReader('forbidden');
        $member = User::factory()->create();
        $generation = $this->generation($member, 'hello there', [
            'content_check' => TextContentCheck::UNCHECKED, 'status' => 'done', 'translate' => true, 'target_language' => 'ar',
            'settings_snapshot' => ['spoken_text' => 'هذا كس هلو', 'pronounce' => ['هلو']],
        ]);

        $this->artisan('listen:recheck-unchecked-texts')->assertSuccessful();

        $this->assertSame(TextContentCheck::ALLOWED, $generation->fresh()->content_check);
        $this->assertSame(0, (int) BlockedGeneration::query()->count());
    }

    public function test_the_later_reading_skips_a_text_only_smoothing_changed(): void
    {
        $this->fakeReader('forbidden');
        SiteSetting::set(Pronunciations::SETTING, '0');
        $member = User::factory()->create();
        $generation = $this->generation($member, 'Meet Dr. Lee today!!', [
            'content_check' => TextContentCheck::UNCHECKED, 'status' => 'done',
            'settings_snapshot' => ['spoken_text' => 'Meet Dr Lee today!'],
        ]);

        $this->artisan('listen:recheck-unchecked-texts')->assertSuccessful();

        $this->assertSame(TextContentCheck::ALLOWED, $generation->fresh()->content_check);
        $this->assertSame(['Meet Dr. Lee today!!'], $this->read, 'one reading: no member words were in it');
    }

    public function test_the_voice_keeps_a_mark_that_the_members_words_were_in_it(): void
    {
        $this->seedFreePlan();
        $this->fakeSpeech();
        $member = User::factory()->create();
        $this->word($member, 'hello', 'hullo');

        $said = $this->generation($member, 'hello there');
        GenerateAudioJob::dispatchSync($said->id);
        $plain = $this->generation($member, 'Meet Dr. Lee!!');
        GenerateAudioJob::dispatchSync($plain->id);

        $this->assertSame(['hullo'], $said->fresh()->settings_snapshot['pronounce']);
        $this->assertSame('hullo there', $said->fresh()->settings_snapshot['spoken_text']);
        $this->assertArrayNotHasKey('pronounce', (array) $plain->fresh()->settings_snapshot);
        // That mark is what the admin's Pronunciations page counts: the voice with the word, not the other.
        $this->assertSame([$said->id], PronunciationStats::voices(now()->subDay())->pluck('id')->all());
        $this->assertSame(1, PronunciationStats::totals()['voices']['today']);
    }

    // ──────────────────────────────────────────────────────────────────
    //  A2: the growth cap
    // ──────────────────────────────────────────────────────────────────

    public function test_saved_words_never_stretch_a_studio_or_demo_text_past_its_cap(): void
    {
        Storage::fake('public');
        $this->seedFreePlan();
        $this->fakeSpeech();
        $member = User::factory()->create(['registration_ip' => '203.0.113.92']);
        $long = str_repeat('a', 26).' '.str_repeat('b', 26).' '.str_repeat('c', 26);
        $this->word($member, 'a', $long);
        $typed = trim(str_repeat('a ', 100));
        $voice = VoiceCatalog::keyFromId((int) $this->standardVoice()->id);

        $this->actingAs($member)->postJsonLocalizedRoute('dashboard.queue', [
            'content' => $typed, 'target_language' => 'en', 'voice_tier' => 'standard', 'voice_key' => $voice,
        ])->assertOk()->assertJsonPath('ok', true);
        $this->actingAs($member)->postJsonLocalizedRoute('demo.preview', [
            'text' => $typed, 'target_language' => 'en', 'voice_tier' => 'standard', 'voice_key' => $voice,
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertCount(2, $this->spoken);
        foreach ($this->spoken as $made) {
            $this->assertLessThanOrEqual(max(1.5 * mb_strlen($typed), mb_strlen($typed) + 200), mb_strlen($made['text']));
            $this->assertStringContainsString($long, $made['text'], 'the first words are still said their way');
            $this->assertStringEndsWith('a a a', $made['text'], 'the rest is read as written');
        }
        // Charged and kept as typed.
        $generation = AudioGeneration::query()->sole();
        $this->assertSame($typed, $generation->input_text);
    }

    // ──────────────────────────────────────────────────────────────────
    //  C4: saving
    // ──────────────────────────────────────────────────────────────────

    public function test_each_error_is_under_its_own_field_with_its_own_message(): void
    {
        $this->actingAs(User::factory()->create());

        $this->save(['word' => 'one two three four', 'spoken' => 'x'])->assertStatus(422)
            ->assertJsonValidationErrors(['word' => __('ui.dashboard.pron.error_words')]);
        $this->save(['word' => '<laugh>', 'spoken' => 'laugh'])->assertStatus(422)
            ->assertJsonValidationErrors(['word' => __('ui.dashboard.pron.error_tags')]);
        $this->save(['word' => 'calm', 'spoken' => '[calm] kalm'])->assertStatus(422)
            ->assertJsonValidationErrors(['spoken' => __('ui.dashboard.pron.error_tags')])->assertJsonMissingValidationErrors('word');
        $this->save(['word' => 'C++', 'spoken' => 'see plus plus'])->assertStatus(422)
            ->assertJsonValidationErrors(['word' => __('ui.dashboard.pron.error_word')]);
        $this->save(['word' => 'KSA', 'spoken' => 'one two three four five six'])->assertStatus(422)
            ->assertJsonValidationErrors(['spoken' => __('ui.dashboard.pron.error_spoken_words')])->assertJsonMissingValidationErrors('word');
        $this->save(['word' => 'KSA', 'spoken' => '123'])->assertStatus(422)
            ->assertJsonValidationErrors(['spoken' => __('ui.dashboard.pron.error_spoken')]);
        $this->assertSame(0, Pronunciation::query()->count());

        // An abbreviation may expand to up to five words.
        $this->save(['word' => 'KSA', 'spoken' => 'Kingdom of Saudi Arabia'])->assertOk();
        $this->save(['word' => 'ﷺ', 'spoken' => 'صلى الله عليه وسلم'])->assertOk();
        $this->save(['word' => 'Dr.', 'spoken' => 'Doctor'])->assertOk();
        $this->save(['word' => 'Wi-Fi', 'spoken' => 'Why Fy'])->assertOk();
        $this->assertSame(4, Pronunciation::query()->count());
    }

    public function test_the_word_list_reads_both_fields(): void
    {
        $this->actingAs(User::factory()->create());
        $term = (string) collect(config('profanity.lists.en'))->flatten()->first();
        $this->assertTrue(app(ProfanityFilter::class)->containsProfanity($term));

        $this->save(['word' => 'hello', 'spoken' => $term])->assertStatus(422)
            ->assertJsonValidationErrors(['spoken' => __('ui.dashboard.pron.error_prohibited')])->assertJsonMissingValidationErrors('word');
        $this->save(['word' => $term, 'spoken' => 'hello'])->assertStatus(422)->assertJsonValidationErrors('word');
        $this->assertSame(0, Pronunciation::query()->count());
    }

    public function test_invisible_characters_are_left_out_and_keys_keep_letters_apart(): void
    {
        $this->actingAs($member = User::factory()->create());

        $this->save(['word' => "عل\u{200C}م", 'spoken' => "عِل\u{200D}ْم"])->assertOk()->assertJsonPath('items.0.word', 'علم')->assertJsonPath('items.0.spoken', 'عِلْم');
        $this->save(['word' => 'علم', 'spoken' => 'عَلَم'])->assertOk()->assertJsonCount(1, 'items');
        // «على» is another word than «علي», «US» than «us».
        $this->save(['word' => 'علي', 'spoken' => 'عَلِيّ'])->assertOk();
        $this->save(['word' => 'على', 'spoken' => 'عَلَى'])->assertOk();
        $this->save(['word' => 'US', 'spoken' => 'United States'])->assertOk();
        $this->save(['word' => 'us', 'spoken' => 'uhs'])->assertOk()->assertJsonCount(5, 'items');
        $this->assertSame('عَلِيّ', Pronunciation::query()->where('word', 'علي')->value('spoken'));
        $this->assertSame(['علي', 'على'], Pronunciation::query()->whereIn('word', ['علي', 'على'])->orderBy('id')->pluck('word_key')->all());
    }

    public function test_joined_letters_are_kept_only_where_they_can_work(): void
    {
        $this->actingAs(User::factory()->create());

        $this->save(['word' => 'محمد', 'spoken' => 'مُحَمَّد', 'with_prefixes' => true])->assertOk()->assertJsonPath('items.0.with_prefixes', true);
        $this->save(['word' => 'Listen', 'spoken' => 'Lissen', 'with_prefixes' => true])->assertOk()->assertJsonPath('items.0.with_prefixes', false);
        $this->save(['word' => 'من', 'spoken' => 'مَن', 'with_prefixes' => true])->assertOk()->assertJsonPath('items.0.with_prefixes', false);
        $this->save(['word' => 'ليسن', 'spoken' => 'Lissen', 'with_prefixes' => true])->assertOk()->assertJsonPath('items.0.with_prefixes', false);
        $this->save(['word' => 'علم', 'spoken' => 'عِلْم'])->assertOk()->assertJsonPath('items.0.with_prefixes', false);

        $id = (int) Pronunciation::query()->where('word', 'محمد')->value('id');
        $this->save(['id' => $id, 'word' => 'محمد', 'spoken' => 'مُحَمَّد', 'with_prefixes' => false])->assertOk();
        $this->assertFalse((bool) Pronunciation::query()->find($id)->with_prefixes);
    }

    public function test_the_same_word_saved_twice_at_once_never_fails(): void
    {
        $this->actingAs($member = User::factory()->create());
        // The other save lands between this one's look and its insert.
        $raced = false;
        Pronunciation::creating(function (Pronunciation $p) use (&$raced): void {
            if (! $raced) {
                $raced = true;
                throw new UniqueConstraintViolationException('sqlite', 'insert into pronunciations', [], new \RuntimeException('UNIQUE constraint failed'));
            }
        });

        $this->save(['word' => 'Nguyen', 'spoken' => 'Win'])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.spoken', 'Win');
        $this->assertTrue($raced);
    }

    // ──────────────────────────────────────────────────────────────────
    //  C5: who has it
    // ──────────────────────────────────────────────────────────────────

    public function test_test_accounts_only_reaches_the_listed_members_alone(): void
    {
        Plan::factory()->free()->create(['slug' => 'free']);
        $tester = User::factory()->create();
        $other = User::factory()->create();
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::TEST);
        SiteSetting::set(Pronunciations::MEMBERS_SETTING, (string) $tester->id);
        $this->word($tester, 'Nguyen', 'Win');
        $this->word($other, 'Nguyen', 'Win');

        $this->assertFalse(Pronunciations::enabled());
        $this->assertNotNull(Pronunciations::panel($tester->id));
        $this->assertNull(Pronunciations::panel($other->id));
        $this->assertSame('Hi Win', Pronunciations::apply('Hi Nguyen', $tester->id)['text']);
        $this->assertSame('Hi Nguyen', Pronunciations::apply('Hi Nguyen', $other->id)['text']);

        $html = $this->actingAs($other)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('"pron":null', $html);
        $this->save(['word' => 'Listen', 'spoken' => 'Lissen'])->assertNotFound();

        $html = $this->actingAs($tester)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('"spoken":"Win"', $html);
        $this->save(['word' => 'Listen', 'spoken' => 'Lissen'])->assertOk();
    }

    // ──────────────────────────────────────────────────────────────────
    //  B9 and smoothing, C2, C3
    // ──────────────────────────────────────────────────────────────────

    public function test_the_members_words_are_found_before_smoothing_changes_the_text(): void
    {
        $member = User::factory()->create();
        $this->word($member, 'Dr.', 'Doctor');
        $this->word($member, '٢٠٢٤م', '٢٠٢٤ ميلادياً');

        $said = SpeechText::forVoice('Call Dr. Lee now. I saw the Dr.', 'en', $member->id);
        $this->assertSame('Call Doctor Lee now. I saw the Doctor.', $said['text']);
        $said = SpeechText::forVoice('في عام ٢٠٢٤م بدأنا!!', 'ar', $member->id);
        $this->assertSame('في عام ٢٠٢٤ ميلادياً بدأنا!', $said['text'], 'the member\'s word, then smoothing');
        $this->assertSame(['٢٠٢٤ ميلادياً'], $said['keep']);
    }

    public function test_a_full_stop_after_a_saved_word_stays_only_where_smoothing_keeps_it(): void
    {
        $member = User::factory()->create();
        $this->word($member, 'Dr', 'Doctor');
        $this->word($member, 'vs', 'versus');

        $this->assertSame('Call Doctor Lee now. I saw the Doctor.', SpeechText::forVoice('Call Dr. Lee now. I saw the Dr.', 'en', $member->id)['text']);
        $this->assertSame('us versus them.', SpeechText::forVoice('us vs. them.', 'en', $member->id)['text']);
        // The panel underlines the same spans: only the voice's text loses the full stop.
        $this->assertSame([[5, 7]], array_map(fn (array $m): array => [$m['start'], $m['end']], Pronunciations::matches('Call Dr. Lee', [['word' => 'Dr', 'spoken' => 'Doctor']])));
    }

    public function test_smoothing_never_eats_into_a_spelling_with_marks(): void
    {
        $member = User::factory()->create();
        $this->word($member, 'محمد', 'مُحَمَّد');
        $this->word($member, 'علم', 'عِلْم');

        // A spelling ends in a mark, not in «د» or «م»: «. أحمد», a year and a time after it change nothing.
        foreach ([
            'قال محمد. أحمد جاء' => 'قال مُحَمَّد. أحمد جاء',
            'ولد عام ٢٠٢٤ محمد' => 'ولد عام ٢٠٢٤ مُحَمَّد',
            'الساعة ٩ محمد' => 'الساعة ٩ مُحَمَّد',
            'وصلنا الساعة ٩ م. محمد معنا' => 'وصلنا الساعة ٩ مساءً. مُحَمَّد معنا',
            'هذا علم. أحمد يعرفه' => 'هذا عِلْم. أحمد يعرفه',
        ] as $typed => $read) {
            $said = SpeechText::forVoice($typed, 'ar', $member->id);
            $this->assertSame($read, $said['text'], $typed);
            foreach ($said['keep'] as $spelling) {
                $this->assertStringContainsString($spelling, $said['text'], 'the dialect rewrite still finds the word to lock');
                $this->assertNotSame('', Pronunciations::direction($said['text'], $said['keep']));
            }
        }
    }

    public function test_every_spelling_put_in_the_text_is_still_there_after_smoothing(): void
    {
        // The dialect rewrite locks these strings and the direction names them, in the text the voice reads.
        $keepsDot = fn (string $word, string $after): bool => str_starts_with(SpeechText::smooth($word.'.'.$after), $word.'.');
        foreach (PronunciationMatcherTest::cases() as $case) {
            $said = Pronunciations::applyEntries((string) $case['text'], $case['entries'], $case['labels'] ?? [], $keepsDot);
            $smoothed = SpeechText::smooth($said['text']);
            foreach ($said['spoken'] as $spoken) {
                $this->assertStringContainsString($spoken, $smoothed, $case['name']);
            }
        }
    }

    public function test_the_dialect_rewrite_may_put_the_members_words_in_its_own_order(): void
    {
        $protected = GeminiVocalTags::protect('إيه أَحْمَد <laugh> و ومُحَمَّد [calm] دلوقتي', ['أَحْمَد', 'ومُحَمَّد']);
        $this->assertSame(['أَحْمَد', '<laugh>', 'ومُحَمَّد', '[calm]'], $protected['tags']);
        $this->assertSame([0, 2], $protected['words']);

        // The member's words in any order, each once; tags in their order.
        $this->assertTrue(GeminiVocalTags::placeholdersIntact('[[2]] [[1]] [[0]] [[3]]', 4, $protected['words']));
        $this->assertFalse(GeminiVocalTags::placeholdersIntact('[[0]] [[3]] [[2]] [[1]]', 4, $protected['words']), 'tags out of order');
        $this->assertFalse(GeminiVocalTags::placeholdersIntact('[[2]] [[1]] [[0]] [[0]] [[3]]', 4, $protected['words']), 'a word twice');
        $this->assertFalse(GeminiVocalTags::placeholdersIntact('[[1]] [[0]] [[3]]', 4, $protected['words']), 'a word missing');
        $this->assertFalse(GeminiVocalTags::placeholdersIntact('[[1]] [[0]]', 2), 'without words, the strict order');

        config(['services.gemini_tts.api_key' => 'test-key', 'services.gemini_tts.voice_retry_pause' => false]);
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'شفت [[1]] و [[0]] امبارح']]]]],
        ])]);
        $this->assertSame(
            'شفت مُحَمَّد و أَحْمَد امبارح',
            app(VoiceCloningService::class)->speakableText('إيه أَحْمَد و مُحَمَّد دلوقتي', 'ar-SA', ['أَحْمَد', 'مُحَمَّد']),
        );
    }

    public function test_the_automatic_readings_never_mark_a_word_inside_a_members_spelling(): void
    {
        $refused = [];
        $kept = WordReadings::accept('قال إيه آي كلام', [['word' => 'آي', 'marked' => 'آيَ', 'said' => 'aya', 'means' => 'verse']], ['إيه آي'], $refused);

        $this->assertSame([], $kept);
        $this->assertSame(['saved by the member' => 1], $refused);
    }

    // ──────────────────────────────────────────────────────────────────
    //  B10: the key migration
    // ──────────────────────────────────────────────────────────────────

    public function test_the_migration_works_every_key_out_again_and_keeps_the_newer_of_two(): void
    {
        $member = User::factory()->create();
        $row = fn (string $word, string $key, string $spoken, string $at): int => (int) \DB::table('pronunciations')->insertGetId([
            'user_id' => $member->id, 'word' => $word, 'word_key' => $key, 'spoken' => $spoken, 'created_at' => $at, 'updated_at' => $at,
        ]);
        // Keys as the old matcher made them: folded letters, lower case, invisible characters kept.
        $ali = $row('على', 'علي', 'عَلَى', '2026-12-01 10:00:00');
        $us = $row('US', 'us', 'United States', '2026-12-01 10:00:00');
        $older = $row("عل\u{200C}م", "عل\u{200C}م", 'عَلَم', '2026-12-01 10:00:00');
        $newer = $row('علم', 'علم', 'عِلْم', '2026-12-02 10:00:00');

        (require base_path('database/migrations/2026_12_31_120000_pronunciations_with_prefixes_and_exact_keys.php'))->up();

        $this->assertSame('على', \DB::table('pronunciations')->where('id', $ali)->value('word_key'));
        $this->assertSame('US', \DB::table('pronunciations')->where('id', $us)->value('word_key'));
        $this->assertNull(\DB::table('pronunciations')->where('id', $older)->first(), 'the older of two with one key is gone');
        $this->assertSame('علم', \DB::table('pronunciations')->where('id', $newer)->value('word_key'));
        $this->assertFalse((bool) Pronunciation::query()->find($newer)->with_prefixes);
    }

    public function test_rolling_the_migration_back_leaves_one_row_per_old_key(): void
    {
        $member = User::factory()->create();
        $row = fn (string $word, string $spoken, string $at): int => (int) \DB::table('pronunciations')->insertGetId([
            'user_id' => $member->id, 'word' => $word, 'word_key' => Pronunciations::key($word), 'spoken' => $spoken, 'created_at' => $at, 'updated_at' => $at,
        ]);
        // Four rows now, two words for the old code.
        $us = $row('US', 'United States', '2026-12-01 10:00:00');
        $usLower = $row('us', 'uhs', '2026-12-02 10:00:00');
        $ahmad = $row('أحمد', 'أَحْمَد', '2026-12-03 10:00:00');
        $bare = $row('احمد', 'اِحْمِد', '2026-12-01 10:00:00');
        $migration = require base_path('database/migrations/2026_12_31_120000_pronunciations_with_prefixes_and_exact_keys.php');

        $migration->down();

        $this->assertSame([$usLower => 'us', $ahmad => 'احمد'], \DB::table('pronunciations')->orderBy('id')->pluck('word_key', 'id')->all(), 'the newer of each pair, with its old key');
        $this->assertFalse(\Schema::hasColumn('pronunciations', 'with_prefixes'));

        $migration->up();
        $this->assertSame([$usLower => 'us', $ahmad => 'أحمد'], \DB::table('pronunciations')->orderBy('id')->pluck('word_key', 'id')->all());
        $this->assertNull(\DB::table('pronunciations')->where('id', $us)->first());
        $this->assertNull(\DB::table('pronunciations')->where('id', $bare)->first());
    }

    // ──────────────────────────────────────────────────────────────────

    private function word(User $member, string $word, string $spoken, bool $joined = false): void
    {
        Pronunciation::query()->create(['user_id' => $member->id, 'word' => $word, 'word_key' => Pronunciations::key($word), 'spoken' => $spoken, 'with_prefixes' => $joined]);
    }

    /** @param  array<string, mixed>  $more */
    private function generation(User $member, string $text, array $more = []): AudioGeneration
    {
        return AudioGeneration::create($more + [
            'user_id' => $member->id, 'input_text' => $text, 'source_language' => 'en',
            'target_language' => 'en', 'voice_tier' => 'standard', 'voice_name' => 'en-US-Wavenet-C',
            'translate' => false, 'status' => 'queued',
        ]);
    }

    /** The content reader, faked: it refuses any text with this word. */
    private function fakeReader(string $refused): void
    {
        config(['listen.content_check.enabled' => true]);
        $reader = \Mockery::mock(TextContentCheck::class)->makePartial();
        $reader->shouldReceive('check')->andReturnUsing(function (?string $text) use ($refused): array {
            $this->read[] = (string) $text;

            return str_contains((string) $text, $refused)
                ? ['verdict' => TextContentCheck::REFUSED, 'category' => 'sexual', 'reason' => 'A test ruling.']
                : ['verdict' => TextContentCheck::ALLOWED, 'category' => 'none', 'reason' => ''];
        });
        $this->app->instance(TextContentCheck::class, $reader);
    }

    private function fakeSpeech(): void
    {
        Storage::fake('public');
        $translation = $this->createMock(TranslationService::class);
        $translation->method('maybeTranslate')->willReturnArgument(0);
        $this->app->instance(TranslationService::class, $translation);

        $tts = $this->createMock(TtsService::class);
        $tts->method('synthesizeAdvanced')->willReturnCallback(function (string $text, string $language, array $options): array {
            $this->spoken[] = ['text' => $text, 'options' => $options];
            Storage::disk('public')->put('audio/said.mp3', 'audio');

            return ['audio_path' => 'audio/said.mp3', 'duration_seconds' => 2, 'provider' => 'google_cloud', 'model' => 'google-cloud-tts'];
        });
        $this->app->instance(TtsService::class, $tts);
    }

    private function standardVoice(): Voice
    {
        return Voice::query()->firstOrCreate(['internal_voice_id' => 'en-US-Wavenet-C'], [
            'language' => 'en', 'gender' => 'female', 'tier' => 'standard',
            'display_name' => 'Emma', 'provider' => 'google_cloud', 'provider_voice_id' => 'en-US-Wavenet-C', 'is_active' => true,
        ]);
    }

    private function seedFreePlan(): void
    {
        Plan::query()->firstOrCreate(['slug' => 'free'], [
            'name' => 'Free', 'price_cents' => 0, 'monthly_minutes' => 10, 'monthly_chars' => 10000,
            'monthly_requests' => 60, 'max_chars_per_request' => 1200, 'voice_tier' => 'standard',
            'tts_provider_policy' => 'google_cloud', 'dialogue_enabled' => false,
            'custom_prompt_enabled' => false, 'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function save(array $data): TestResponse
    {
        return $this->postJsonLocalizedRoute('dashboard.pronunciations.save', $data);
    }

    private function remove(int $id): TestResponse
    {
        return $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
            ValidateCsrfToken::class,
        ])->deleteJson($this->localizedRoute('dashboard.pronunciations.save').'/'.$id);
    }
}
