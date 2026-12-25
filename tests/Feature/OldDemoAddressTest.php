<?php

namespace Tests\Feature;

use App\Http\Controllers\OpenDashboardController;
use App\Http\Middleware\CaptureAdClickId;
use App\Http\Middleware\CaptureReferralVisit;
use App\Models\Plan;
use App\Models\ReferralCampaign;
use App\Models\ReferralVisit;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\CharPackService;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralService;
use App\Support\HomeRedirect;
use App\Support\InApp\AiConsent;
use App\Support\InApp\InApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GET /demo, the address of the free demo page that used to be there: one redirect to the dashboard
 * for a member, to sign-up or sign-in for a visitor (App\Http\Controllers\OpenDashboardController).
 *
 * Every request here is a plain one, never through TestCase's helpers that take the language redirects
 * off: so each test also proves that this address skips them by itself. The redirect is read, not
 * followed: tests have no pages under /en or /ar.
 */
class OldDemoAddressTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 ListenApp/1.0.0 (iOS)';

    private const ANDROID_APP = 'Mozilla/5.0 (Linux; Android 14; wv) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36 ListenApp/1.0.0 (Android)';

    /** A click marker as long as real ones get (they come near 200 characters). */
    private const LONG_CLICK = 'Cj0KCQiA-_abc123';

    protected function setUp(): void
    {
        parent::setUp();
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Signed out
    // ──────────────────────────────────────────────────────────────────

    public function test_the_plain_address_leads_a_visitor_to_sign_in_and_then_the_dashboard(): void
    {
        $this->assertSentTo('/en/login', $this->get('/demo'))
            ->assertSessionHas('url.intended', url('/en/dashboard'))
            ->assertSessionMissing('came_for_demo');
    }

    public function test_the_sites_old_demo_buttons_lead_to_sign_up_without_their_mark(): void
    {
        foreach (['try=1', 'try=', 'try'] as $query) {
            $this->assertSentTo('/en/register', $this->get('/demo?'.$query))
                ->assertSessionHas('url.intended', url('/en/dashboard'))
                ->assertSessionMissing('came_for_demo');
        }
    }

    public function test_an_invitation_leads_to_sign_up_and_is_kept_on_the_way(): void
    {
        $code = $this->invitationOf(User::factory()->create());

        $visit = $this->assertSentTo('/en/register?utm_source=friend&ref='.$code, $this->get('/demo?ref='.$code.'&utm_source=friend'))
            ->assertSessionHas('url.intended', url('/en/dashboard'));

        $this->assertSame($code, $visit->getCookie(CaptureReferralVisit::COOKIE_NAME)?->getValue());
        $this->assertSame(1, ReferralVisit::query()->where('referral_code', $code)->count());
    }

    public function test_an_invitation_that_is_not_one_still_leads_to_sign_up(): void
    {
        $visit = $this->assertSentTo('/en/register?ref=NOBODY99', $this->get('/demo?ref=NOBODY99'));
        $this->assertNull($visit->getCookie(CaptureReferralVisit::COOKIE_NAME));

        // No campaign running: nothing is promised, so nothing is recorded.
        $code = $this->invitationOf(User::factory()->create(), running: false);
        $visit = $this->assertSentTo('/en/register?ref='.$code, $this->get('/demo?ref='.$code));
        $this->assertNull($visit->getCookie(CaptureReferralVisit::COOKIE_NAME));
        $this->assertSame(0, ReferralVisit::query()->count());
    }

    /** @return array<string, array{0: string}> */
    public static function clicks(): array
    {
        $names = ['gclid', 'gbraid', 'wbraid', 'gad_source', 'fbclid', 'ttclid', 'oppref', 'msclkid', 'twclid', 'li_fat_id', 'sccid', 'ScCid', 'gclsrc', 'dclid'];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    #[DataProvider('clicks')]
    public function test_an_ads_click_leads_to_sign_up_with_its_marker(string $marker): void
    {
        $this->assertSentTo("/en/register?{$marker}=Ab-1_x", $this->get("/demo?{$marker}=Ab-1_x"))
            ->assertSessionHas('url.intended', url('/en/dashboard'));

        // An empty one says nothing.
        $this->assertSentTo('/en/login', $this->get("/demo?{$marker}="));
    }

    public function test_an_ads_click_is_kept_on_the_redirect_itself_and_its_campaign_goes_along(): void
    {
        $this->visitorFrom('EG');
        $click = str_repeat(self::LONG_CLICK, 12);
        $query = 'utm_source=google&utm_medium=cpc&utm_campaign=arabic%20voices&utm_content=a&utm_term=b&gad_campaignid=222&gclid='.$click.'&gbraid=0AAA&oppref=op-1';

        $arrival = $this->assertSentTo('/en/register?'.$query, $this->get('/demo?'.$query));

        $arrival->assertCookie(CaptureAdClickId::COOKIE, $click)->assertCookie(CaptureAdClickId::OPPREF_COOKIE, 'op-1');
    }

    public function test_where_consent_is_asked_for_no_click_is_kept(): void
    {
        $this->visitorFrom('DE');

        $this->assertSentTo('/en/register?gclid=abc&oppref=op-1', $this->get('/demo?gclid=abc&oppref=op-1'))
            ->assertCookieMissing(CaptureAdClickId::COOKIE)
            ->assertCookieMissing(CaptureAdClickId::OPPREF_COOKIE);
    }

    public function test_only_a_campaigns_names_lead_to_sign_in(): void
    {
        // A newsletter's button: whoever taps it has an account.
        $this->assertSentTo('/en/login?utm_source=listen&utm_medium=email', $this->get('/demo?utm_medium=email&utm_source=listen'));
    }

    public function test_long_values_go_along_whole_or_not_at_all(): void
    {
        $linker = '1*abc123*_ga*'.str_repeat('MTIzNDU2Nzg5MC4xNzY2', 30).'..*_ga_X1*czE3NjY.';
        $this->assertGreaterThan(600, strlen($linker));

        $this->assertSentTo('/en/login?_gl='.$linker, $this->get('/demo?_gl='.$linker));
        $this->assertSentTo('/en/login', $this->get('/demo?utm_campaign='.str_repeat('x', 1001)));
    }

    public function test_nothing_but_the_campaign_goes_along(): void
    {
        $others = 'plan=creator&next=agents&reuse_demo=5&reuse=5&cloned_voice=3&extra_credits=1&billing_cycle=yearly&redirect=https://example.test&email=a@example.test';

        $this->assertSentTo('/en/login', $this->get('/demo?'.$others));
        $this->assertSentTo('/en/register', $this->get('/demo?try=1&'.$others));
        $this->assertSentTo('/en/dashboard', $this->actingAs(User::factory()->create())->get('/demo?try=1&'.$others));
    }

    public function test_a_hand_made_link_neither_breaks_it_nor_reaches_the_address(): void
    {
        $this->assertSentTo('/en/login', $this->get('/demo?utm_source[]=x&ref[]=y&fbclid[a]=b'));
        $this->assertSentTo('/en/login', $this->get('/demo?gclid[]=x&oppref[]=y'));
        // A "#" in a value stays inside that value.
        $this->assertSentTo('/en/login?utm_campaign=a%23b%26plan%3Dpro%0D%0AX-Y%3A1', $this->get('/demo?utm_campaign=a%23b%26plan%3Dpro%0D%0AX-Y%3A1'));
    }

    // ──────────────────────────────────────────────────────────────────
    //  Signed in
    // ──────────────────────────────────────────────────────────────────

    public function test_every_member_goes_to_the_dashboard_in_one_step(): void
    {
        $plans = app(PlanAccessService::class);

        $paid = User::factory()->create();
        $plans->assignPlan($paid, Plan::factory()->paid()->create(['slug' => 'creator']));

        $holder = User::factory()->create();
        $packs = app(CharPackService::class);
        $packs->markPaid($packs->startPurchase($holder, Plan::factory()->create([
            'slug' => 'pack', 'name' => 'Premium Pack', 'kind' => Plan::KIND_PACK, 'pack_days' => 30,
            'price_cents' => 200, 'monthly_chars' => 20000, 'monthly_requests' => 0, 'max_chars_per_request' => 5000, 'voice_tier' => 'hd',
        ]), 'card', 200, 'USD'));

        $members = [
            'free' => User::factory()->create(),
            'email not confirmed' => User::factory()->unverified()->create(),
            'a pack' => $holder,
            'paid' => $paid,
            'admin' => User::factory()->create(['is_admin' => true]),
        ];
        foreach ($members as $who => $member) {
            $this->flushSession();
            $this->assertSentTo('/en/dashboard', $this->actingAs($member)->get('/demo'), $who)->assertSessionMissing('url.intended');
            $this->assertSentTo('/en/dashboard', $this->actingAs($member)->get('/demo?try=1'), $who);
            $this->assertSentTo('/en/dashboard?gclid=abc&_gl=1*x', $this->actingAs($member)->get('/demo?_gl=1*x&gclid=abc'), $who);
        }
    }

    public function test_a_member_who_opens_a_friends_invitation_is_recorded_but_not_with_their_own(): void
    {
        $friend = User::factory()->create();
        $code = $this->invitationOf($friend);

        $this->assertSentTo('/en/dashboard', $this->actingAs($friend)->get('/demo?ref='.$code));
        $this->assertSame(0, ReferralVisit::query()->count());

        // The code itself stays out of the dashboard's address.
        $visit = $this->assertSentTo('/en/dashboard?utm_source=x', $this->actingAs(User::factory()->create())->get('/demo?utm_source=x&ref='.$code));
        $this->assertNotNull($visit->getCookie(CaptureReferralVisit::COOKIE_NAME));
        $this->assertSame(1, ReferralVisit::query()->count());
    }

    public function test_a_blocked_member_is_signed_out_and_told_why(): void
    {
        $blocked = User::factory()->create(['is_blocked' => true, 'blocked_at' => now(), 'blocked_reason_en' => 'Test reason']);

        $this->actingAs($blocked)->get('/demo?try=1')
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHas('blocked_notice');
        $this->assertGuest();
    }

    // ──────────────────────────────────────────────────────────────────
    //  The language
    // ──────────────────────────────────────────────────────────────────

    public function test_without_a_language_in_the_address_it_is_the_one_last_read_else_the_browsers(): void
    {
        $member = User::factory()->create();
        $arabicBrowser = ['Accept-Language' => 'ar-EG,ar;q=0.9,en;q=0.5'];

        $this->assertSentTo('/ar/login', $this->get('/demo', $arabicBrowser))->assertSessionHas('url.intended', url('/ar/dashboard'));
        $this->assertSentTo('/en/login', $this->get('/demo', ['Accept-Language' => 'en-GB,en;q=0.9,ar;q=0.5']));
        $this->assertSentTo('/ar/login', $this->get('/demo', ['Accept-Language' => 'fr-FR,fr;q=0.9']));
        $this->assertSentTo('/ar/login', $this->get('/demo', ['Accept-Language' => '']));

        // The language last read on the site comes before the browser's...
        $this->assertSentTo('/en/dashboard', $this->actingAs($member)->withSession(['locale' => 'en'])->get('/demo', $arabicBrowser));
        // ...and the page itself says which that was, whatever the session holds (RememberedLocale).
        $this->assertSentTo('/ar/dashboard', $this->actingAs($member)->withSession(['locale' => 'en'])
            ->withUnencryptedCookie(HomeRedirect::LOCALE_COOKIE, 'ar')->get('/demo', ['Accept-Language' => 'en-GB,en;q=0.9']));
    }

    public function test_the_addresss_own_language_always_wins(): void
    {
        // Tests have no /en/demo (TestCase), so the controller is asked as the site asks it.
        foreach (['en' => 'ar', 'ar' => 'en'] as $named => $last) {
            foreach (['Mozilla/5.0', self::IPHONE_APP] as $userAgent) {
                $request = Request::create("/{$named}/demo?utm_source=x", server: ['HTTP_USER_AGENT' => $userAgent, 'HTTP_ACCEPT_LANGUAGE' => $last]);
                $request->cookies->set(InApp::LANGUAGE_COOKIE, $last);
                $request->setLaravelSession(app('session')->driver());
                $request->session()->put('locale', $last);

                $this->assertSame($named, OpenDashboardController::language($request));
                $this->assertSame(url("/{$named}/login").'?utm_source=x', app(OpenDashboardController::class)($request)->getTargetUrl());
                $this->assertSame(url("/{$named}/dashboard"), session('url.intended'));
            }
        }
    }

    // ──────────────────────────────────────────────────────────────────
    //  The phone apps
    // ──────────────────────────────────────────────────────────────────

    public function test_the_apps_keep_their_own_sign_in_screen_whatever_the_link_carries(): void
    {
        $code = $this->invitationOf(User::factory()->create());

        foreach ([self::IPHONE_APP, self::ANDROID_APP] as $userAgent) {
            $this->flushSession();
            $app = ['User-Agent' => $userAgent];
            $this->assertSentTo('/en/login', $this->get('/demo', $app))->assertSessionHas('url.intended', url('/en/dashboard'));
            $this->assertSentTo('/en/login', $this->get('/demo?try=1', $app));
            $this->assertSentTo('/en/login?gclid=abc', $this->get('/demo?gclid=abc', $app));
            $this->assertNotNull($this->assertSentTo('/en/login?ref='.$code, $this->get('/demo?ref='.$code, $app))->getCookie(CaptureReferralVisit::COOKIE_NAME));
        }

        // Known by the app's cookie alone (a request it makes without its name).
        $this->assertSentTo('/en/login', $this->withUnencryptedCookie(InApp::COOKIE, InApp::COOKIE_ANDROID)->get('/demo?try=1'));
    }

    public function test_in_the_apps_a_member_goes_to_the_dashboard_in_the_apps_language(): void
    {
        $member = User::factory()->create([AiConsent::COLUMN => now()]);

        foreach ([self::IPHONE_APP, self::ANDROID_APP] as $userAgent) {
            // The phone's language, English when it is neither.
            $this->assertSentTo('/ar/dashboard', $this->actingAs($member)->get('/demo', ['User-Agent' => $userAgent, 'Accept-Language' => 'ar-EG']));
            $this->assertSentTo('/en/dashboard', $this->actingAs($member)->get('/demo', ['User-Agent' => $userAgent, 'Accept-Language' => 'fr-FR,ar;q=0.8']));
        }
        // The member's own choice in the app comes first.
        $this->assertSentTo('/ar/dashboard', $this->actingAs($member)->withUnencryptedCookie(InApp::LANGUAGE_COOKIE, 'ar')
            ->get('/demo', ['User-Agent' => self::ANDROID_APP, 'Accept-Language' => 'en-GB']));
    }

    public function test_the_iphone_apps_question_comes_first_and_agreeing_leads_straight_to_the_dashboard(): void
    {
        $member = User::factory()->create([AiConsent::COLUMN => null]);
        $iphone = ['User-Agent' => self::IPHONE_APP, 'Accept-Language' => 'ar-EG'];

        // A HEAD leaves no page to come back to.
        $this->actingAs($member)->head('/demo', $iphone)->assertRedirect($this->localizedRoute('app.consent'))->assertSessionMissing('app_consent.intended');

        $this->actingAs($member)->get('/demo?utm_source=x', $iphone)
            ->assertRedirect($this->localizedRoute('app.consent'))
            ->assertSessionHas('app_consent.intended', '/ar/dashboard');
        $this->post($this->localizedRoute('app.consent.agree'), [], $iphone)->assertRedirect(url('/ar/dashboard'));

        $this->assertSentTo('/ar/dashboard', $this->actingAs($member->fresh())->get('/demo', $iphone));
    }

    // ──────────────────────────────────────────────────────────────────
    //  The request itself
    // ──────────────────────────────────────────────────────────────────

    public function test_a_head_request_is_answered_alike_and_leaves_nothing_behind(): void
    {
        $code = $this->invitationOf(User::factory()->create());

        $visit = $this->assertSentTo('/en/register?ref='.$code, $this->head('/demo?ref='.$code))->assertSessionMissing('url.intended');
        $this->assertNull($visit->getCookie(CaptureReferralVisit::COOKIE_NAME));
        $this->assertSame(0, ReferralVisit::query()->count());

        $this->assertSentTo('/en/login', $this->head('/demo'))->assertSessionMissing('url.intended');
        $this->assertSentTo('/en/dashboard', $this->actingAs(User::factory()->create())->head('/demo'));
    }

    public function test_a_request_for_data_is_answered_alike(): void
    {
        $this->assertSentTo('/en/login', $this->getJson('/demo'));
        $this->assertSentTo('/en/dashboard', $this->actingAs(User::factory()->create())->getJson('/demo'));
    }

    public function test_a_message_meant_for_the_next_page_reaches_the_dashboard(): void
    {
        // A demo page left open since before asks for a new confirmation link, and goes back to its address.
        $notice = ['type' => 'success', 'message' => 'We sent a confirmation link.'];

        $response = $this->actingAs(User::factory()->unverified()->create())
            ->withSession(['verify_email_notice' => $notice, '_flash' => ['old' => ['verify_email_notice'], 'new' => []]])
            ->get('/demo');

        $this->assertSentTo('/en/dashboard', $response)->assertSessionHas('verify_email_notice', $notice);
        // For that one page, and gone after it.
        $this->assertSame(['verify_email_notice'], session('_flash.old'));
    }

    public function test_it_waits_for_nothing_and_the_demos_own_requests_keep_their_checks(): void
    {
        $routes = app('router')->getRoutes();

        $page = $routes->match(Request::create('/demo'));
        $this->assertSame('demo.page', $page->getName());
        $run = app('router')->gatherRouteMiddleware($page);
        $this->assertContains(CaptureReferralVisit::class, $run);
        foreach (['auth', 'demo.free', 'demo.verified', 'subscription.sync', 'localeSessionRedirect', 'localizationRedirect'] as $alias) {
            $this->assertNotContains(app('router')->getMiddleware()[$alias], $run, $alias);
        }

        // (Signed out, using the free tries is refused as before, never sent to sign-up.)
        foreach (['demo.quota', 'demo.run', 'demo.preview', 'demo.voice-design', 'demo.agent-call', 'demo.agent-left'] as $name) {
            $middleware = $routes->getByName($name)->gatherMiddleware();
            foreach (['auth', 'subscription.sync', 'demo.free'] as $check) {
                $this->assertContains($check, $middleware, $name);
            }
        }
        $this->postJsonLocalizedRoute('demo.quota')->assertUnauthorized();
        $this->postLocalizedRoute('demo.quota')->assertRedirect($this->localizedRoute('login'));
    }

    // ──────────────────────────────────────────────────────────────────

    /** One temporary redirect to exactly this address, that no cache or search engine keeps. */
    public function test_the_sites_main_buttons_and_an_invitation_lead_to_the_studio_and_not_to_a_checkout_left_before(): void
    {
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class]);
        $left = url('/en/billing?plan=creator&billing_cycle=monthly');
        foreach (['next=studio', 'ref=FRIEND99'] as $query) {
            $this->withSession(['url.intended' => $left])->get($this->localizedRoute('register').'?'.$query)->assertOk()
                ->assertSessionHas('url.intended', route('dashboard'));
        }

        // Any other way to sign-up keeps where the visitor was going, and a plan chosen now wins.
        $this->withSession(['url.intended' => $left])->get($this->localizedRoute('register'))->assertOk()->assertSessionHas('url.intended', $left);
        Plan::factory()->create(['slug' => 'creator', 'price_cents' => 1900, 'is_active' => true]);
        $this->withSession(['url.intended' => url('/en/dashboard')])->get($this->localizedRoute('register').'?plan=creator&ref=FRIEND99')->assertOk()
            ->assertSessionHas('url.intended', fn (string $address): bool => str_starts_with($address, route('billing.page')) && str_contains($address, 'plan=creator'));

        foreach (['landing', 'pricing', 'samples'] as $page) {
            $this->assertStringContainsString("route('register', ['next' => 'studio'])", (string) file_get_contents(resource_path("views/{$page}.blade.php")), $page);
        }
    }

    private function assertSentTo(string $address, TestResponse $response, string $who = ''): TestResponse
    {
        $this->assertSame(302, $response->getStatusCode(), $who);
        $location = (string) $response->headers->get('Location');
        $this->assertSame(url('/').$address, $location, $who);
        $this->assertStringNotContainsString('#', $location, $who);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), $who);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'), $who);
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'), $who);

        return $response;
    }

    private function visitorFrom(string $country): void
    {
        SiteSetting::set('pricing_forced_country_code', $country, 'billing');
    }

    /** This member's invitation code, with a campaign that rewards it (or none). */
    private function invitationOf(User $member, bool $running = true): string
    {
        ReferralCampaign::query()->updateOrCreate(['slug' => 'default'], [
            'name' => 'Default', 'is_active' => $running, 'qualification_step' => ReferralCampaign::QUALIFICATION_SIGNUP, 'reward_chars' => 100,
            'visit_window_days' => 30, 'max_conversions_per_referrer_per_day' => 100, 'max_conversions_per_referrer_total' => 10000,
        ]);
        ReferralCampaign::forgetCache();

        return app(ReferralService::class)->ensureProfile($member)->referral_code;
    }
}
