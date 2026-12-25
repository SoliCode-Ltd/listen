<?php

namespace Tests\Feature\InApp;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Tests of the site as the Listen Android app shows it (App\Support\InApp\InApp):
 * requests carry the app's user agent, and every section a member can reach is open.
 */
abstract class InAppTestCase extends TestCase
{
    use RefreshDatabase;

    /** A phone's web view with the token the app adds (mobile/capacitor.config.ts). */
    public const APP_UA = 'Mozilla/5.0 (Linux; Android 14; SM-A546E Build/UP1A; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.0.0 Mobile Safari/537.36 ListenApp/1.0.0 (Android)';

    /** An iPhone's web view with the token the iPhone app adds (mobile/capacitor.config.json). */
    public const IPHONE_APP_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 ListenApp/1.0.0 (iOS)';

    /** The same iPhone's browser. */
    public const IPHONE_BROWSER_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Mobile/15E148 Safari/604.1';

    /** The same phone's browser. */
    public const BROWSER_UA = 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    /** Where something is sold, in any language. */
    protected const PURCHASE_PATHS = '#/(pricing|billing|manage-subscription|premium-pack|free-trial)\b#';

    /** A price, a way to pay, or a call to buy, as a member would read it (English and Arabic). */
    protected const SELLING_WORDS = '/[$€£]\s?\d|\d\s?(EGP|USD|SAR|AED)\b|\b(EGP|USD|SAR|AED)\s?\d|\d\s?(ج\.م|جنيه|ريال|درهم|دولار)'
        .'|\bupgrad|\bsubscrib|\bcheckout\b|\bbuy\b|\bpurchase|\bpricing\b|\bper month\b|\/mo\b|(choose|pick|get) (a|your) plan|see (the )?plans|compare plans|higher plan|bigger plan'
        .'|InstaPay|Vodafone|Visa|Mastercard'
        .'|ترقية|رقِّ|اشترِ|اشترك|الأسعار والخطط|اختر (خطة|باقة|خطتك|باقتك)|(عرض|شاهد) (الخطط|الباقات)|قارن (كل )?(الخطط|الباقات)|إنستا|فودافون|ادفع/iu';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.key' => '', 'services.stripe.secret' => '']);
        // These tests are of the app with plans hidden (the default, and what Google Play's payment
        // rules ask for); AppPlansOnWebTest covers plans shown and bought in the browser.
        config(['services.android_app.plans' => $this->plansMode()]);
        // Routes have no locale prefix in tests (TestCase::localizedRoute).
        $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ]);
    }

    protected function plansMode(): string
    {
        return \App\Support\InApp\InApp::PLANS_HIDDEN;
    }

    protected function seedPlansWithEverythingOpen(): void
    {
        $this->seed(PlanSeeder::class);
        foreach (['voice_design_audience', 'video_dubbing_audience', 'voice_cloning_audience', 'agents_audience'] as $setting) {
            SiteSetting::set($setting, 'everyone');
        }
        // The top plan has every section, so each one is looked at.
        Plan::query()->where('slug', 'studio_max')->firstOrFail()->forceFill([
            'voice_cloning_enabled' => true,
            'voice_cloning_max_voices' => 5,
            'video_dubbing_enabled' => true,
            'voice_design_enabled' => true,
            'voice_design_max_voices' => 10,
            'agents_enabled' => true,
        ])->save();
    }

    protected function memberOn(string $planSlug): User
    {
        $user = User::factory()->create();
        Subscription::query()->where('user_id', $user->id)->delete();
        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => Plan::query()->where('slug', $planSlug)->value('id'),
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        // A member who has already answered the iPhone app's question about AI processing
        // (IphoneAiConsentTest is about the ones who have not): these tests are of the pages behind it.
        if (\App\Support\InApp\AiConsent::available()) {
            $user->forceFill([\App\Support\InApp\AiConsent::COLUMN => now()])->save();
        }

        return $user;
    }

    /** A request as the app's web view makes it, as this member (or signed out), in this language. */
    protected function inApp(?User $user = null, string $locale = 'en'): static
    {
        return $this->as($user, $locale, $this->appUserAgent());
    }

    /** Which app these tests are of: the Android one, unless a test class says the iPhone one. */
    protected function appUserAgent(): string
    {
        return self::APP_UA;
    }

    /** The same from a browser. */
    protected function inBrowser(?User $user = null, string $locale = 'en'): static
    {
        return $this->as($user, $locale, self::BROWSER_UA);
    }

    protected function as(?User $user, string $locale, string $userAgent): static
    {
        app('auth')->forgetGuards();
        app()->setLocale($locale);
        $this->flushHeaders()->withHeader('User-Agent', $userAgent);

        return $user ? $this->actingAs($user) : $this;
    }

    protected function page(string $route, array $parameters = []): TestResponse
    {
        return $this->get($this->localizedRoute($route, $parameters));
    }

    /** The page as a member reads it: no scripts, styles or tags. */
    protected function visibleText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|template)\b.*?</\1>#si', ' ', $html);
        $html = (string) preg_replace('#<[^>]+\bhidden\b[^>]*>[^<]*</[a-z]+>#i', ' ', $html);

        return html_entity_decode(trim((string) preg_replace('/\s+/u', ' ', strip_tags($html))), ENT_QUOTES);
    }

    protected function assertNothingSold(string $html, string $where): void
    {
        // What a voice reads out in a sample (a story, a dialect line) is not the site selling.
        $html = (string) preg_replace('#<(textarea|audio)\b.*?</\1>#si', ' ', $html);
        $html = (string) preg_replace('#<(article|div|section)\b[^>]*class="[^"]*\b(vs-read|vs-card|long-sample|sample-text)[^"]*"[^>]*>.*?</\1>#si', ' ', $html);
        $html = (string) preg_replace('#<p\b[^>]*\blang="[a-z-]+"[^>]*>.*?</p>#si', ' ', $html);
        // The one way to a bigger plan: the account page's button, which opens billing in the browser.
        $html = (string) preg_replace('#<a\b[^>]*data-app-upgrade[^>]*>.*?</a>#si', ' ', $html);
        $text = $this->visibleText($html);
        // The example of what a member's own business may tell its agent ("Teeth whitening: 1,500 EGP").
        $text = (string) preg_replace('/(Teeth whitening|تبييض الأسنان)[^.]*\./u', ' ', $text);
        // Putting the call button on a member's own shop: "every page of your store, except checkout".
        if (str_starts_with($where, 'voice-agents.')) {
            $text = (string) preg_replace('/except checkout|عدا صفحة الدفع|ما عدا الدفع/iu', ' ', $text);
        }
        if (str_starts_with($where, 'samples')) {
            $text = (string) preg_replace('/\b(buy|plan)\b|اشترك|قارن/iu', ' ', $text);
        }

        if (preg_match(self::SELLING_WORDS, $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $this->fail("Something is sold in $where: \"".mb_strcut($text, max(0, $match[0][1] - 80), 220).'"');
        }
        $this->assertTrue(true);
    }
}
