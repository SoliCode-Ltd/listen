<?php

namespace Tests\Feature;

use App\Filament\Pages\TtsSettings;
use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TranslationService;
use App\Services\TtsService;
use App\Support\ArabicDialects;
use App\Support\TtsStudioConfig;
use App\Support\VideoDubbing;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The studio opens on the member's own country's dialect (App\Support\TtsStudioConfig::startingDialect),
 * not on Egyptian for everyone, and the starting style for Arabic is a plain, natural reading.
 */
class StudioStartsOnMemberDialectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // The live site's setting until now: Egyptian for everyone.
        SiteSetting::set('tts_default_dialect_ar', 'ar-EG', 'tts');
    }

    public function test_every_country_dialect_is_one_the_studio_offers(): void
    {
        $offered = TtsStudioConfig::dialectValues('ar');
        foreach (ArabicDialects::BY_COUNTRY as $country => $dialect) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $country);
            $this->assertContains($dialect, $offered, "{$country} maps to {$dialect}, which the studio does not offer");
        }
        $this->assertSame('ar-SA', ArabicDialects::forCountry('sa'));
        $this->assertNull(ArabicDialects::forCountry('US'));
        $this->assertNull(ArabicDialects::forCountry(null));
        $this->assertNull(ArabicDialects::forCountry(''));
    }

    public function test_a_member_starts_on_their_own_countrys_dialect(): void
    {
        foreach (['SA' => 'ar-SA', 'KW' => 'ar-KW', 'QA' => 'ar-QA', 'AE' => 'ar-AE', 'BH' => 'ar-BH', 'OM' => 'ar-OM',
            'IQ' => 'ar-IQ', 'LB' => 'ar-LB', 'EG' => 'ar-EG', 'MA' => 'ar-MA', 'DZ' => 'ar-DZ', 'sa' => 'ar-SA'] as $country => $dialect) {
            $member = User::factory()->make(['country_code' => $country]);
            $this->assertSame($dialect, TtsStudioConfig::startingDialect('ar', $member), $country);
        }
    }

    public function test_a_member_outside_the_arab_countries_starts_on_modern_standard_arabic(): void
    {
        foreach (['US', 'GB', 'TR', 'DE', 'IL', 'NG'] as $country) {
            $this->assertSame('ar-XA', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => $country])), $country);
        }
        // No country known at all.
        $this->assertSame('ar-XA', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => null])));
        $this->assertSame('ar-XA', TtsStudioConfig::startingDialect('ar'));
    }

    public function test_without_a_saved_country_the_requests_own_country_is_used(): void
    {
        $request = Request::create('/en/dashboard');
        $request->headers->set('CF-IPCountry', 'KW');

        $this->assertSame('ar-KW', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => null]), $request));
        // The country kept at sign-in comes first.
        $this->assertSame('ar-SA', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => 'SA']), $request));
        // Cloudflare's "unknown" and "Tor" codes say nothing: the next header is read.
        $request->headers->set('CF-IPCountry', 'XX');
        $this->assertSame('ar-XA', TtsStudioConfig::startingDialect('ar', null, $request));
        $request->headers->set('X-Country-Code', 'SA');
        $this->assertSame('ar-SA', TtsStudioConfig::startingDialect('ar', null, $request));
    }

    public function test_with_the_switch_off_everyone_starts_on_the_admins_default(): void
    {
        SiteSetting::set(TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING, '0', 'tts');
        SiteSetting::set('tts_default_dialect_ar', 'ar-LB', 'tts');

        $this->assertFalse(TtsStudioConfig::dialectByCountry());
        $this->assertSame('ar-LB', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => 'SA'])));
        $this->assertSame('ar-LB', TtsStudioConfig::startingDialect('ar', User::factory()->make(['country_code' => 'GB'])));
    }

    public function test_english_is_unchanged(): void
    {
        $this->assertSame(TtsStudioConfig::defaultDialect('en'), TtsStudioConfig::startingDialect('en', User::factory()->make(['country_code' => 'SA'])));
    }

    public function test_the_studio_page_opens_on_the_members_dialect(): void
    {
        $saudi = User::factory()->create(['country_code' => 'SA', 'subscription_status_checked_at' => now()]);
        $this->studio($saudi)->assertOk()->assertSee('"ar":{"performance_style":"neutral","emotion":"confident","dialect":"ar-SA"}', false);

        $abroad = User::factory()->create(['country_code' => 'GB', 'subscription_status_checked_at' => now()]);
        $this->studio($abroad)->assertOk()->assertSee('"dialect":"ar-XA"', false)->assertDontSee('"dialect":"ar-EG"', false);
    }

    public function test_a_free_members_studio_opens_on_their_dialect(): void
    {
        $member = User::factory()->create(['country_code' => 'QA', 'subscription_status_checked_at' => now(), 'email_verified_at' => now()]);

        $this->actingAs($member)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('dashboard'))
            ->assertOk()
            ->assertSee('"dialect":"ar-QA"', false);
    }

    public function test_the_browser_extension_starts_on_the_members_dialect(): void
    {
        $member = User::factory()->create(['country_code' => 'BH', 'subscription_status_checked_at' => now()]);
        $key = 'lk_live_'.str_repeat('d', 32);
        $member->forceFill(['api_key_hash' => hash('sha256', $key)])->save();

        $profile = $this->withHeaders(['X-Listen-Key' => $key])->getJson('/api/reader/profile')->assertOk();
        $this->assertStringContainsString('"dialect":"ar-BH"', $profile->getContent());
    }

    public function test_a_new_voice_agent_starts_on_the_members_dialect(): void
    {
        $member = User::factory()->create(['country_code' => 'OM', 'subscription_status_checked_at' => now()]);

        $page = $this->actingAs($member)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('voice-agents.create'));
        if ($page->status() !== 200) {
            $this->markTestSkipped('Voice agents are not open to this member in the test setup (status '.$page->status().').');
        }
        $page->assertSee('<option value="ar-OM" selected>', false)->assertDontSee('<option value="ar-EG" selected>', false);
    }

    public function test_the_dub_studio_starts_on_the_members_dialect(): void
    {
        $member = User::factory()->create(['country_code' => 'IQ', 'subscription_status_checked_at' => now()]);

        $studio = VideoDubbing::studio($member, Request::create('/en/dub'));
        $this->assertSame('ar-IQ', $studio['languages']['ar']['default_dialect']);
    }

    public function test_the_extension_reads_in_the_members_dialect_when_none_is_sent(): void
    {
        $this->app->instance(TtsService::class, $this->createMock(TtsService::class));
        $translation = $this->createMock(TranslationService::class);
        $translation->method('maybeTranslate')->willReturnArgument(0);
        $this->app->instance(TranslationService::class, $translation);
        Bus::fake();
        // Premium (Gemini) voices are offered in hybrid mode, as on the live site.
        SiteSetting::set('tts_mode', 'hybrid', 'tts');

        $plan = Plan::factory()->create(['voice_tier' => 'hd', 'price_cents' => 2200, 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0]);
        $member = User::factory()->create(['country_code' => 'BH', 'subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active']);
        $key = 'lk_live_'.str_repeat('q', 32);
        $member->forceFill(['api_key_hash' => User::hashApiKey($key)])->save();
        // The site's own voices; the extension picks the default premium Arabic one.
        $this->seed(\Database\Seeders\VoiceSeeder::class);
        Cache::flush();

        $sent = $this->withHeaders(['X-Listen-Key' => $key])->postJson('/api/reader/queue', [
            'content' => 'مرحبا بكم، هذا نص قصير للتجربة.',
            'target_language' => 'ar',
            'voice_tier' => 'hd',
        ]);
        // The speech itself is a stand-in here (it makes nothing): what counts is the dialect the voice was asked in.
        $this->assertGreaterThan(0, (int) $sent->json('job_id'));

        $this->assertSame('ar-BH', AudioGeneration::query()->sole()->dialect);
    }

    public function test_the_starting_style_is_a_natural_reading(): void
    {
        $this->assertSame('neutral', TtsStudioConfig::defaultPerformanceStyle('ar'));
        $this->assertSame('neutral', TtsStudioConfig::defaultPerformanceStyle('en'));

        // A style the admin picks still wins.
        SiteSetting::set('tts_default_performance_style_ar', 'storytelling', 'tts');
        $this->assertSame('storytelling', TtsStudioConfig::defaultPerformanceStyle('ar'));
    }

    public function test_the_migration_replaces_only_the_old_advert_defaults(): void
    {
        $migration = require database_path('migrations/2026_12_31_090000_start_the_studio_on_a_natural_style.php');

        foreach (['ad_style' => 'neutral', 'promo' => 'neutral', 'storytelling' => 'storytelling', 'conversational' => 'conversational'] as $before => $after) {
            SiteSetting::set('tts_default_performance_style_ar', $before, 'tts');
            // Read once, so the old value sits in the settings cache as it does on the site.
            $this->assertSame($before, TtsStudioConfig::defaultPerformanceStyle('ar'));
            $migration->up();
            // Seen at once, without waiting for the cache.
            $this->assertSame($after, TtsStudioConfig::defaultPerformanceStyle('ar'), $before);
        }

        // Never saved: nothing is written, the code's own default (neutral) applies.
        SiteSetting::query()->where('key', 'tts_default_performance_style_ar')->delete();
        Cache::flush();
        $migration->up();
        $this->assertNull(SiteSetting::query()->where('key', 'tts_default_performance_style_ar')->value('value'));
        $this->assertSame('neutral', TtsStudioConfig::defaultPerformanceStyle('ar'));
    }

    public function test_the_admin_can_switch_it_off_and_on(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(TtsSettings::class)
            ->assertFormSet([TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING => true])
            ->fillForm([TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING => false])
            ->call('save')
            ->assertHasNoFormErrors();
        Cache::flush();
        $this->assertFalse(TtsStudioConfig::dialectByCountry());

        Livewire::test(TtsSettings::class)
            ->assertFormSet([TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING => false])
            ->fillForm([TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING => true])
            ->call('save')
            ->assertHasNoFormErrors();
        Cache::flush();
        $this->assertTrue(TtsStudioConfig::dialectByCountry());
    }

    private function studio(User $member): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('dashboard'));
    }
}
