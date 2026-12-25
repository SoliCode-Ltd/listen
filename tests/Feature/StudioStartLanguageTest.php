<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Support\VoiceTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The studio and the free demo start in the page's language: English on the English site,
 * Arabic on the Arabic site. A visitor on the English site asked for Ghanaian English and
 * did not find it, because the studio opened on Arabic and listed only Arabic dialects.
 * A reused voice and a form sent back keep the language they had.
 */
class StudioStartLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        $plan = Plan::factory()->paid()->create(['slug' => 'creator', 'voice_tier' => VoiceTier::HD]);
        app(PlanAccessService::class)->assignPlan($member, $plan);

        return $member;
    }

    private function startLanguage(string $html): ?string
    {
        if (! preg_match('/<select name="target_language" id="target_language">(.*?)<\/select>|<select id="target_language" name="target_language">(.*?)<\/select>/s', $html, $m)) {
            return null;
        }
        $options = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');

        return preg_match('/<option value="(ar|en)"\s+selected/', $options, $s) ? $s[1] : null;
    }

    public function test_the_studio_starts_in_english_on_the_english_site(): void
    {
        $html = $this->actingAs($this->member())->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertSame('en', $this->startLanguage($html));
    }

    public function test_the_studio_starts_in_arabic_on_the_arabic_site(): void
    {
        $member = $this->member();
        app()->setLocale('ar');

        $html = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertSame('ar', $this->startLanguage($html));
    }

    public function test_a_reused_arabic_voice_stays_arabic_on_the_english_site(): void
    {
        $member = $this->member();
        $voice = AudioGeneration::create([
            'user_id' => $member->id, 'user_sequence_number' => 1, 'input_text' => 'مرحبا', 'target_language' => 'ar', 'voice_tier' => VoiceTier::HD,
            'voice_name' => 'ar-Gemini-HD-Schedar', 'performance_style' => 'podcast', 'emotion' => 'warm', 'status' => 'done',
            'settings_snapshot' => ['voice_name' => 'ar-Gemini-HD-Schedar', 'voice_tier' => VoiceTier::HD, 'target_language' => 'ar', 'performance_style' => 'podcast', 'emotion' => 'warm'],
        ]);
        $number = $voice->fresh()->displayNumber();

        $html = $this->actingAs($member)
            ->withoutMiddleware([\Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class, \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class, \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('dashboard').'?reuse='.$number)
            ->assertOk()->assertSee('settings and text of voice #'.$number.' are loaded', false)->getContent();

        $this->assertSame('ar', $this->startLanguage($html));
    }

    public function test_a_form_sent_back_keeps_the_language_chosen(): void
    {
        $html = $this->actingAs($this->member())
            ->withSession(['_old_input' => ['target_language' => 'ar']])
            ->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertSame('ar', $this->startLanguage($html));
    }

    public function test_a_free_members_studio_starts_in_the_pages_language(): void
    {
        $free = User::factory()->create();

        $english = $this->actingAs($free)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertSame('en', $this->startLanguage($english));

        app()->setLocale('ar');
        $arabic = $this->actingAs($free)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertSame('ar', $this->startLanguage($arabic));
    }
}
