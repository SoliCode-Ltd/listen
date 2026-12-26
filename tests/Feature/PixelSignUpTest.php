<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\PixelSignUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * A new account is told to the Meta pixel once, on the first page it opens in a browser
 * (App\Support\PixelSignUp): never again for the same member, never for a member who was
 * there before, an admin, the Listen app, or a visitor the consent rules protect.
 */
class PixelSignUpTest extends TestCase
{
    use RefreshDatabase;

    private const PIXEL = "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){};}(window,document);fbq('init', '1111');fbq('track', 'PageView');</script>";

    private const EVENT = "fbq('track', 'CompleteRegistration'";

    private const APP = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/125.0 Mobile Safari/537.36 ListenApp/1.0 (Android)';

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'is_active' => true, 'monthly_chars' => 450000]);
        SiteSetting::set('facebook_pixel_code', self::PIXEL);
        // A visitor from Egypt: no consent rules there.
        SiteSetting::set('pricing_forced_country_code', 'EG', 'billing');
    }

    private function signUp(string $email = 'new@example.test'): TestResponse
    {
        return $this->postLocalizedRoute('register.submit', ['name' => 'New Member', 'email' => $email, 'password' => 'password123']);
    }

    private function page(string $route = 'dashboard'): string
    {
        return (string) $this->getLocalizedRoute($route)->assertOk()->getContent();
    }

    private function waiting(string $email = 'new@example.test'): bool
    {
        return Cache::has('pixel_sign_up:'.User::query()->where('email', $email)->value('id'));
    }

    public function test_a_new_member_is_told_once_on_the_first_page_they_open(): void
    {
        $this->signUp()->assertRedirect(route('dashboard'));

        $first = $this->page();
        $this->assertSame(1, substr_count($first, self::EVENT));
        $this->assertLessThan(strpos($first, self::EVENT), strpos($first, "fbq('init', '1111')"), 'The pixel is set up first.');
        // Nothing of the member's is sent with it.
        $this->assertStringNotContainsString('new@example.test', substr($first, strpos($first, self::EVENT) - 600, 900));
        $this->assertMatchesRegularExpression("/fbq\('track', 'CompleteRegistration', \{\}, \{ eventID: 'join-[0-9a-f]{32}' \}\)/", $first);

        // The same page again, another page, and signing in again later: not a second sign-up.
        $this->assertStringNotContainsString(self::EVENT, $this->page());
        $this->assertStringNotContainsString(self::EVENT, $this->page('billing.page'));
        $this->postLocalizedRoute('logout');
        $this->postLocalizedRoute('login.submit', ['email' => 'new@example.test', 'password' => 'password123']);
        $this->assertStringNotContainsString(self::EVENT, $this->page());
    }

    public function test_it_is_told_on_the_checkout_when_that_is_where_they_land(): void
    {
        // The plan picked on the pricing page is carried through sign-up (SignupKeepsChosenPlanTest).
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('register').'?plan=creator&billing_cycle=monthly')->assertOk();
        $this->signUp()->assertRedirect(route('billing.page', ['plan' => 'creator', 'billing_cycle' => 'monthly']));

        $this->assertSame(1, substr_count((string) $this->get(route('billing.page', ['plan' => 'creator', 'billing_cycle' => 'monthly']))->assertOk()->getContent(), self::EVENT));
        $this->assertStringNotContainsString(self::EVENT, $this->page());
    }

    public function test_a_member_who_was_there_before_is_never_told(): void
    {
        $this->actingAs(User::factory()->create(['created_at' => now()->subDays(3)]));
        $this->assertStringNotContainsString(self::EVENT, $this->page());

        // Nor one made a moment ago by anything but their own sign-up (here: no request made it).
        $this->actingAs(User::factory()->create());
        $this->assertStringNotContainsString(self::EVENT, $this->page());
    }

    public function test_an_account_an_admin_makes_is_not_a_sign_up(): void
    {
        $this->actingAs(User::factory()->create()->forceFill(['is_admin' => true]));
        // Made inside a request, with the admin signed in.
        $this->getLocalizedRoute('dashboard')->assertOk();
        $made = User::factory()->create(['email' => 'made@example.test']);
        PixelSignUp::joined($made);

        $this->assertFalse($this->waiting('made@example.test'));
    }

    public function test_an_admin_and_the_listen_app_are_never_told(): void
    {
        $this->signUp('boss@example.test');
        $boss = User::query()->where('email', 'boss@example.test')->first();
        $boss->forceFill(['is_admin' => true])->save();
        $this->actingAs($boss);
        $this->assertStringNotContainsString(self::EVENT, $this->page());

        $this->postLocalizedRoute('logout');
        $this->signUp('phone@example.test');
        $inApp = (string) $this->withHeader('User-Agent', self::APP)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('fbq(', $inApp);
        // Still waiting: the app's page did not use it up.
        $this->assertTrue($this->waiting('phone@example.test'));
    }

    public function test_an_account_made_inside_the_listen_app_is_never_told_from_a_browser(): void
    {
        $this->withHeader('User-Agent', self::APP)->postLocalizedRoute('register.submit', ['name' => 'In App', 'email' => 'app@example.test', 'password' => 'password123']);
        $this->assertTrue(User::query()->where('email', 'app@example.test')->exists());
        $this->assertFalse($this->waiting('app@example.test'));

        // The same member, a moment later, in the phone's browser.
        $this->flushHeaders();
        $this->assertStringNotContainsString(self::EVENT, $this->page());
    }

    public function test_it_waits_one_hour_and_no_longer(): void
    {
        $this->signUp();
        $this->travel(PixelSignUp::MINUTES + 1)->minutes();

        $this->assertStringNotContainsString(self::EVENT, $this->page());
    }

    public function test_nothing_is_told_without_a_pixel_or_where_the_consent_rules_apply(): void
    {
        SiteSetting::set('facebook_pixel_code', '');
        $this->signUp('nopixel@example.test');
        $this->assertStringNotContainsString('CompleteRegistration', $this->page());
        $this->assertTrue($this->waiting('nopixel@example.test'), 'Not used up while there is no pixel to tell.');

        $this->postLocalizedRoute('logout');
        SiteSetting::set('facebook_pixel_code', self::PIXEL);
        foreach (['DE', 'GB', 'CH'] as $n => $country) {
            SiteSetting::set('pricing_forced_country_code', $country, 'billing');
            $this->signUp("eu{$n}@example.test");
            $this->assertStringNotContainsString(self::EVENT, $this->page(), $country);
            $this->postLocalizedRoute('logout');
        }
    }

    public function test_a_part_of_a_page_fetched_by_a_script_does_not_use_it_up(): void
    {
        $this->signUp();

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->getLocalizedRoute('dashboard');
        $this->withHeader('Purpose', 'prefetch')->getLocalizedRoute('dashboard');
        $this->assertTrue($this->waiting());

        $this->flushHeaders();
        $this->assertSame(1, substr_count($this->page(), self::EVENT));
        $this->assertFalse($this->waiting());
    }

    public function test_google_ads_is_still_told_its_own_way(): void
    {
        SiteSetting::set('google_analytics_id', 'G-TEST1');
        SiteSetting::set('google_tag_id', 'AW-123456');
        $this->signUp();

        $page = $this->page();
        $this->assertStringContainsString("gtag('event', 'page_view'", $page);
        $this->assertSame(1, substr_count($page, self::EVENT));
    }
}
