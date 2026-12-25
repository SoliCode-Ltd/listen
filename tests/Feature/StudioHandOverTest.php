<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\GeminiKeyManager;
use App\Support\DemoAllowance;
use App\Support\FreeAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** From gift credits to the free characters and back, with the text and every choice kept (App\Support\StudioHandOver). */
class StudioHandOverTest extends TestCase
{
    use RefreshDatabase;

    private const CARD = '<section class="demo-invite" data-demo-invite>';

    /** What a member chose in the studio. */
    private const CHOICES = [
        'title' => 'My ad', 'target_language' => 'en', 'voice_key' => 'voice_2', 'dialect' => 'en-GB', 'performance_style' => 'narration',
        'emotion' => 'happy', 'style_prompt' => 'Slow and warm.', 'speed' => '1.2', 'pitch' => '2', 'audio_effect' => 'hall', 'keep_words' => '1',
        'is_dialogue' => '1', 'dialogue_speakers' => [['name' => 'Sam', 'voice' => 'voice_2'], ['name' => 'Lina', 'voice' => 'voice_1']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000, 'max_chars_per_request' => 1000, 'voice_tier' => 'standard']);
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'voice_tier' => 'hd']);
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
        foreach (['Kore' => 'female', 'Puck' => 'male'] as $name => $gender) {
            Voice::query()->create([
                'language' => 'en', 'gender' => $gender, 'tier' => 'hd', 'display_name' => $name, 'internal_voice_id' => 'en-Gemini-HD-'.$name,
                'provider' => 'gemini', 'provider_voice_id' => $name, 'is_active' => true,
            ]);
        }
        Voice::query()->create([
            'language' => 'en', 'gender' => 'male', 'tier' => 'standard', 'display_name' => 'Adam', 'internal_voice_id' => 'en-Standard-Adam',
            'provider' => 'google_cloud', 'provider_voice_id' => 'en-US-Standard-B', 'is_active' => true,
        ]);
        $key = ['key' => 'test-key', 'name' => 'GEMINI_TTS_API_KEY', 'index' => 1];
        $keys = \Mockery::mock(GeminiKeyManager::class);
        $keys->shouldReceive('getAllKeys')->andReturn([$key]);
        $keys->shouldReceive('getAvailableKey')->andReturn($key);
        $this->app->instance(GeminiKeyManager::class, $keys);
    }

    /** @return array<string, array{int, int, int, bool}> credits, free characters used, length of the text, whether the free characters take over */
    public static function refusals(): array
    {
        return [
            'few credits left, the text fits' => [40, 0, 200, true],
            'few credits left, the text is longer than what is free' => [40, 200, 200, true],
            'more credits left, the text fits' => [160, 0, 290, true],
            'more credits left, the text is longer than what is free' => [160, 200, 290, false],
            'nothing free left' => [40, 300, 200, false],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_text_the_credits_cannot_make_goes_to_the_free_characters(int $credits, int $used, int $length, bool $free): void
    {
        $user = $this->member($credits, $used);
        $text = str_pad('Welcome to our shop.', $length, ' Welcome.');

        $refused = $this->actingAs($user)->postJsonLocalizedRoute('dashboard.queue', ['content' => $text, 'target_language' => 'en'])
            ->assertStatus(422)->assertJsonPath('out_of_credits', true);
        $this->assertSame($free, $refused->json('free_characters') ?? false);
        // Nothing was made or charged.
        $this->assertSame([0, 0], [AudioGeneration::query()->count(), (int) UsageCounter::query()->where('user_id', $user->id)->value('total_chars')]);

        if (! $free) {
            return;
        }
        $this->handOver($user, 'free', ['content' => $text] + self::CHOICES);
        $page = $this->studio($user)->assertSee(self::CARD, false)->assertSee(__('ui.demo_invite.to_free'))->assertDontSee(__('ui.demo_invite.to_free_voice'))
            ->assertSee(__('ui.demo_invite.generate_button'));
        $this->assertKept($page, $text);

        // A standard voice is not among the premium ones the free characters use: another is picked, and said.
        $this->handOver($user, 'free', ['content' => $text, 'target_language' => 'en', 'voice_key' => 'voice_3']);
        $this->studio($user)->assertSee(__('ui.demo_invite.to_free_text').' '.__('ui.demo_invite.to_free_voice'));

        // Said and filled in once.
        $this->studio($user)->assertDontSee('id="handOverNote"', false)->assertDontSee($text);
    }

    public function test_the_credits_that_waited_come_after_the_last_free_character(): void
    {
        $user = $this->member(100, 299);
        // Ready on the page for the moment the last one is used: the credits come before any plan.
        $page = $this->studio($user)->assertSee('id="useCreditsBtn"', false)->assertSee(__('ui.demo_invite.used_up_credits', ['count' => 100]));
        $this->assertStringNotContainsString('id="choosePlanBtn"', $page->getContent());

        $this->used($user, 1);
        $this->handOver($user, 'credits', ['content' => 'Welcome to our shop.'] + self::CHOICES);
        $page = $this->studio($user)->assertDontSee(self::CARD, false)->assertSee(__('ui.demo_invite.to_credits'))
            // The free plan has standard voices only, so its page says that some choices stay behind.
            ->assertSee(__('ui.dashboard.reusing_settings_plan_note'))->assertSee('Welcome to our shop.')
            ->assertSee(__('ui.dashboard.generate_voice_now'));
        $this->assertArrayNotHasKey('performance_style', $page->viewData('reusePreset'));

        // Nothing chosen, nothing left behind: switches that are off do not count.
        $this->handOver($user, 'credits', ['content' => 'Welcome to our shop.', 'target_language' => 'en', 'translate' => '0', 'is_dialogue' => '0', 'keep_words' => '0', 'speed' => '1', 'pitch' => '0']);
        $this->studio($user)->assertSee(__('ui.demo_invite.to_credits'))->assertDontSee(__('ui.dashboard.reusing_settings_plan_note'));

        // Without credits the way on is a plan, as before.
        $this->studio($this->member(14, 299))->assertDontSee('id="useCreditsBtn"', false)->assertSee('id="choosePlanBtn"', false);
    }

    public function test_the_credits_make_a_text_that_is_too_long_to_be_free(): void
    {
        // A few free characters are left and the text is longer: the credits are offered beside it, and the
        // studio opens on them although so few would open it on the free characters.
        $user = $this->member(100, 290);
        // Its price is the one of the voices the credits speak with: the plan's, not the free characters' premium ones.
        $this->studio($user)->assertSee(self::CARD, false)->assertSee('id="freeOrCredits"', false)->assertSee('const creditsTier = "standard"', false);
        Plan::query()->where('slug', 'free')->update(['voice_tier' => 'hd']);
        $this->studio($user)->assertSee(self::CARD, false)->assertSee('const creditsTier = "hd"', false);
        Plan::query()->where('slug', 'free')->update(['voice_tier' => 'standard']);
        $this->handOver($user, 'credits', ['content' => 'Welcome to our new shop.']);
        $this->studio($user)->assertDontSee(self::CARD, false)->assertSee('Welcome to our new shop.')->assertSee('id="handOverNote"', false)
            ->assertSee(__('ui.dashboard.generate_voice_now'));
        $this->studio($user)->assertSee(self::CARD, false);

        // Not without credits that can make a second of voice.
        $this->studio($this->member(14, 290))->assertDontSee('id="freeOrCredits"', false);

        // The credits were spent elsewhere meanwhile: the page does not say that they are in use.
        $spent = $this->member(10, 300);
        $this->handOver($spent, 'credits', ['content' => 'Welcome to our new shop.']);
        $this->studio($spent)->assertDontSee('id="handOverNote"', false)->assertSee(__('ui.demo_invite.used_up'))->assertSee('Welcome to our new shop.');
    }

    public function test_an_unfinished_dialogue_is_kept_as_it_is(): void
    {
        Plan::query()->where('slug', 'free')->update(['voice_tier' => 'hd', 'dialogue_enabled' => true]);
        $user = $this->member(100, 300);
        $this->handOver($user, 'credits', ['content' => 'Welcome.', 'target_language' => 'en', 'is_dialogue' => '1', 'dialogue_speakers' => [['name' => '', 'voice' => 'voice_1'], ['name' => 'Sam', 'voice' => '']]]);

        $preset = $this->studio($user)->assertSee('Welcome.')->viewData('reusePreset');
        $this->assertSame([null, 'Sam'], [$preset['dialogue_speakers'][0]['name'], $preset['dialogue_speakers'][1]['name']]);
    }

    public function test_a_premium_free_plan_keeps_every_choice_with_the_credits_too(): void
    {
        Plan::query()->where('slug', 'free')->update(['voice_tier' => 'hd', 'dialogue_enabled' => true]);
        $user = $this->member(100, 300);
        $this->handOver($user, 'credits', ['content' => 'Welcome to our shop.', 'dialect' => ''] + self::CHOICES);

        $preset = $this->studio($user)->assertSee(__('ui.demo_invite.to_credits'))->viewData('reusePreset');
        $this->assertTrue($preset['dialect_auto']);
        $this->assertSame(['voice_2', 'happy', self::CHOICES['dialogue_speakers']], [$preset['voice_key'], $preset['emotion'], $preset['dialogue_speakers']]);
    }

    public function test_it_is_only_for_the_free_plan_and_only_for_the_page_that_follows(): void
    {
        $user = $this->member(40);
        $this->handOver($user, 'free', ['content' => 'Welcome to our shop.']);
        $this->travel(10)->minutes();
        $this->studio($user)->assertDontSee('id="handOverNote"', false)->assertDontSee('Welcome to our shop.');

        $this->actingAs($user)->postJsonLocalizedRoute('dashboard.hand-over', ['to' => 'elsewhere'])->assertStatus(422);

        // Free characters asked for with none left: the page is the one for the credits.
        $spent = $this->member(200, 300);
        $this->handOver($spent, 'free', ['content' => 'Welcome to our shop.']);
        $this->studio($spent)->assertDontSee(self::CARD, false)->assertSee('Welcome to our shop.');
    }

    public function test_the_words_speak_of_no_plan_and_no_price(): void
    {
        foreach (['ar', 'en'] as $locale) {
            foreach (['used_up_credits', 'use_credits', 'to_free', 'to_free_text', 'to_credits', 'to_credits_text', 'to_free_voice'] as $key) {
                $this->assertDoesNotMatchRegularExpression('/plan|price|\$|subscri|خطة|باقة|سعر|اشتر/iu', (string) trans('ui.demo_invite.'.$key, [], $locale), $key);
            }
        }
    }

    private function assertKept(TestResponse $page, string $text): void
    {
        $page->assertSee($text);
        $preset = $page->viewData('reusePreset');
        foreach (self::CHOICES as $key => $value) {
            $this->assertEquals($value, $preset[$key] ?? null, $key);
        }
        $this->assertFalse($preset['plan_left_out']);
    }

    /** @param  array<string, mixed>  $form */
    private function handOver(User $user, string $to, array $form): void
    {
        $this->actingAs($user)->postJsonLocalizedRoute('dashboard.hand-over', ['to' => $to] + $form)->assertOk();
    }

    private function studio(User $user): TestResponse
    {
        return $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk();
    }

    private function member(int $credits, int $used = 0): User
    {
        $user = User::factory()->create(['subscription_status_checked_at' => now()]);
        UsageCounter::query()->create(['user_id' => $user->id, 'period_ym' => now()->format('Y-m'), 'bonus_chars' => $credits]);
        if ($used > 0) {
            $this->used($user, $used);
        }

        return $user;
    }

    private function used(User $user, int $chars): void
    {
        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id, 'primary_identity_hash' => hash('sha256', 'member-'.$user->id), 'input_text' => 'Hello.', 'speech_text' => 'Hello.', 'source_language' => 'en', 'target_language' => 'en',
            'voice_name' => 'Kore', 'voice_provider' => 'gemini', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.wav', 'billable_chars' => $chars,
        ]);
    }
}
