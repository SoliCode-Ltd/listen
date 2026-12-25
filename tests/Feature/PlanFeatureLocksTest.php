<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Support\AudioFormats;
use App\Support\PlanFeatures;
use App\Support\VoiceTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanFeatureLocksTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_member_on_a_plan_sees_each_missing_option_with_the_plan_that_has_it(): void
    {
        $creator = Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 2200, 'dialogue_enabled' => false, 'sound_effects_enabled' => true]);
        Plan::factory()->create(['slug' => 'pro', 'name' => 'Pro', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 4900, 'dialogue_enabled' => true, 'custom_prompt_enabled' => true, 'sound_effects_enabled' => true]);

        $html = $this->actingAs($this->memberOf($creator))->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('name="emotion"', $html);
        // Dialogue: only Pro has it.
        $this->assertStringContainsString('Available on Pro', $html);
        $this->assertStringContainsString('billing?plan=pro', $html);
        $this->assertSame(1, substr_count($html, 'data-vs-locked>'));
        $this->assertStringNotContainsString('class="vs-plan-line', $html);
        // The custom prompt is not offered in the dashboard.
        $this->assertStringNotContainsString('name="style_prompt"', $html);
    }

    public function test_a_member_on_the_free_plan_is_told_once_in_each_card_and_not_on_every_option(): void
    {
        // Only the free plan has the standard voices: every paid plan gets the premium ones.
        $free = Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'voice_tier' => VoiceTier::STANDARD, 'is_active' => true, 'price_cents' => 0]);
        Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'name_ar' => 'المبدع', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 2200, 'sound_effects_enabled' => true]);
        Plan::factory()->create(['slug' => 'pro', 'name' => 'Pro', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 4900, 'dialogue_enabled' => true, 'custom_prompt_enabled' => true, 'sound_effects_enabled' => true]);
        $member = $this->memberOf($free);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->format('Y-m'), 'bonus_chars' => 1000]);

        foreach (['en' => 'Available on Creator', 'ar' => 'متاح في المبدع'] as $locale => $button) {
            app()->setLocale($locale);
            $html = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk()->getContent();

            // The options are there, dimmed: dialect, style and emotion, speed and pitch, dialogue.
            $this->assertStringContainsString('name="emotion"', $html);
            $this->assertStringContainsString('name="speed"', $html);
            $this->assertGreaterThanOrEqual(3, substr_count($html, 'data-vs-locked>'));
            if (AudioFormats::serverCanConvert()) {
                $this->assertStringContainsString('data-vs-pick="audio_effect"', $html);
            }
            // One line in the text box and one under "Delivery and sound", each to the plans; no button on each option.
            $this->assertSame(2, substr_count($html, 'class="vs-plan-line'), $locale);
            $this->assertSame(1, substr_count($html, '<span>'.__('ui.dashboard.plan_options').'</span>'), $locale);
            // Dialogue is not on the cheapest plan here, so the second line does not promise it with every plan.
            $this->assertSame(1, substr_count($html, '<span>'.__('ui.dashboard.plan_options_higher').'</span>'), $locale);
            $this->assertStringNotContainsString('class="vs-upgrade', $html);
            $this->assertStringNotContainsString($button, $html);
            // The words about dialects belong to members who can choose one.
            $this->assertStringNotContainsString(e(__('ui.dashboard.library.hint')).'</small>', $html);
        }
    }

    public function test_options_no_plan_sells_stay_hidden_and_owned_options_are_not_locked(): void
    {
        $pro = Plan::factory()->create(['slug' => 'pro', 'name' => 'Pro', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 4900, 'dialogue_enabled' => true, 'custom_prompt_enabled' => true, 'sound_effects_enabled' => true]);

        $html = $this->actingAs($this->memberOf($pro))->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-vs-locked', $html);
        $this->assertStringNotContainsString('vs-upgrade', $html);

        $this->assertNull(PlanFeatures::lock(PlanFeatures::DIALOGUE, true, false));
        $pro->update(['dialogue_enabled' => false]);
        $this->assertTrue(PlanFeatures::lock(PlanFeatures::DIALOGUE, false, false)['none'] ?? false, 'no plan on sale has it');
    }

    public function test_the_arabic_button_names_the_plan_in_arabic(): void
    {
        $small = Plan::factory()->create(['slug' => 'small', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 500, 'dialogue_enabled' => false]);
        Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'name_ar' => 'المبدع', 'voice_tier' => VoiceTier::HD, 'is_active' => true, 'price_cents' => 2200, 'dialogue_enabled' => true]);
        app()->setLocale('ar');

        $html = $this->actingAs($this->memberOf($small))->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('متاح في المبدع', $html);
    }

    private function memberOf(Plan $plan): User
    {
        $user = User::factory()->create(['subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }
}
