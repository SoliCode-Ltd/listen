<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Support\TtsStudioConfig;
use App\Support\VoiceTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A long studio history asked for the style and emotion lists again for every voice,
 * and built each one's reuse settings two or three times. The lists are now built once
 * per request, and each voice's "reuse" button is answered from its voice name alone.
 * What the page shows stays the same: a list saved in TTS Settings shows at once, in
 * the page's own language.
 */
class StudioCatalogOncePerRequestTest extends TestCase
{
    use RefreshDatabase;

    private const MEMO = 'tts-studio-config.catalogs';

    public function test_a_list_saved_in_the_middle_of_a_request_shows_on_the_next_call(): void
    {
        app()->setLocale('en');
        $this->assertNull($this->row(TtsStudioConfig::emotionCatalog(), 'custom_joy'));
        $this->assertSame('confident', TtsStudioConfig::defaultEmotion('ar'));

        $this->saveEmotions([['value' => 'custom_joy', 'label' => 'Custom Joy', 'label_ar' => 'فرح خاص']]);
        SiteSetting::set('tts_default_emotion_ar', 'custom_joy', 'tts');

        $this->assertSame('Custom Joy', $this->row(TtsStudioConfig::emotionCatalog(), 'custom_joy')['label']);
        $this->assertContains('custom_joy', TtsStudioConfig::emotionValues());
        $this->assertSame('custom_joy', TtsStudioConfig::defaultEmotion('ar'), 'the new default is known at once');

        // Taken out again: gone at once, and the default falls back as before.
        $this->saveEmotions([]);
        $this->assertNull($this->row(TtsStudioConfig::emotionCatalog(), 'custom_joy'));
        $this->assertSame('confident', TtsStudioConfig::defaultEmotion('ar'));

        // A style too.
        SiteSetting::set('tts_performance_styles_catalog', json_encode([['value' => 'brand_voice', 'label' => 'Brand Voice']]), 'tts');
        $this->assertContains('brand_voice', TtsStudioConfig::performanceStyleValues());
    }

    public function test_a_list_saved_between_two_requests_shows_on_the_second(): void
    {
        $member = $this->member();
        $this->saveEmotions([['value' => 'custom_joy', 'label' => 'Custom Joy', 'label_ar' => 'فرح خاص']]);

        app()->setLocale('en');
        $first = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk();
        $this->assertSame('Custom Joy', $this->row($first->viewData('studioEmotions'), 'custom_joy')['label']);

        $this->saveEmotions([['value' => 'custom_joy', 'label' => 'Joy Renamed', 'label_ar' => 'فرح جديد']]);
        app()->setLocale('en');
        $second = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk();
        $this->assertSame('Joy Renamed', $this->row($second->viewData('studioEmotions'), 'custom_joy')['label']);

        app()->setLocale('ar');
        $arabic = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk();
        $this->assertSame(__('ui.dashboard.emotion_warm', [], 'ar'), $this->row($arabic->viewData('studioEmotions'), 'warm')['label']);
    }

    public function test_each_language_gets_its_own_labels_without_anything_being_cleared(): void
    {
        app()->setLocale('en');
        $english = $this->row(TtsStudioConfig::emotionCatalog(), 'warm')['label'];
        app()->setLocale('ar');
        $arabic = $this->row(TtsStudioConfig::emotionCatalog(), 'warm')['label'];
        app()->setLocale('en');

        $this->assertSame(__('ui.dashboard.emotion_warm', [], 'en'), $english);
        $this->assertSame(__('ui.dashboard.emotion_warm', [], 'ar'), $arabic);
        $this->assertNotSame($english, $arabic);
        $this->assertSame($english, $this->row(TtsStudioConfig::emotionCatalog(), 'warm')['label']);
    }

    public function test_a_list_is_built_once_per_request_and_nothing_is_kept_after_a_job(): void
    {
        app()->setLocale('en');
        $first = TtsStudioConfig::emotionCatalog();
        foreach (range(1, 50) as $row) {
            $this->assertSame($first, TtsStudioConfig::emotionCatalog());
            TtsStudioConfig::defaultEmotion('ar');
            TtsStudioConfig::defaultPerformanceStyle('en');
        }
        // The request it was built for, the emotions and the styles: nothing more.
        $this->assertCount(3, app(self::MEMO));

        // The queue worker starts each job afresh.
        app()->forgetScopedInstances();
        $this->assertCount(0, app(self::MEMO));
        $this->assertSame($first, TtsStudioConfig::emotionCatalog());
    }

    public function test_the_reuse_button_answers_as_the_reuse_settings_do(): void
    {
        $member = $this->member();
        $cases = [
            ['voice_name' => 'ar-Gemini-HD-Schedar', 'settings_snapshot' => null],
            ['voice_name' => '', 'settings_snapshot' => null],
            ['voice_name' => '  ', 'settings_snapshot' => null],
            ['voice_name' => 'en-US-Wavenet-C', 'settings_snapshot' => ['voice_name' => '']],
            ['voice_name' => '', 'settings_snapshot' => ['voice_name' => 'cloned_7']],
            ['voice_name' => 'en-US-Wavenet-C', 'settings_snapshot' => ['target_language' => 'en']],
            ['voice_name' => 'ar-Gemini-HD-Schedar', 'voice_tier' => VoiceTier::HD, 'settings_snapshot' => ['voice_name' => 'ar-Gemini-HD-Schedar', 'emotion' => 'warm', 'on_default' => ['performance_style']]],
        ];
        foreach ($cases as $n => $case) {
            $voice = AudioGeneration::query()->create(array_merge([
                'user_id' => $member->id, 'user_sequence_number' => $n + 1, 'input_text' => 'Hello', 'source_language' => 'en',
                'target_language' => 'en', 'voice_tier' => VoiceTier::STANDARD, 'translate' => false, 'status' => 'done',
            ], $case));
            $this->assertSame($voice->reusableSettings() !== null, $voice->hasReusableSettings(), 'case '.$n);
        }
    }

    /** @param  array<int, array<string, mixed>>  $catalog */
    private function row(array $catalog, string $value): ?array
    {
        return collect($catalog)->firstWhere('value', $value);
    }

    /** @param  array<int, array<string, string>>  $rows */
    private function saveEmotions(array $rows): void
    {
        SiteSetting::set('tts_emotions_catalog', json_encode($rows, JSON_UNESCAPED_UNICODE), 'tts');
    }

    private function member(): User
    {
        $plan = Plan::factory()->create([
            'voice_tier' => 'hd', 'price_cents' => 4500, 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0,
        ]);
        $user = User::factory()->create(['subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }
}
