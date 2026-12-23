<?php

namespace Tests\Feature;

use App\Http\Middleware\CaptureReferralVisit;
use App\Http\Middleware\SendDemoGuestsToSignUp;
use App\Models\Plan;
use App\Models\User;
use App\Services\Referral\ReferralService;
use App\Support\InApp\InApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * "Try the demo" on the site's own pages is most often tapped by someone new. Signed out, they are
 * sent to "create your account", not to the sign-in page that says "welcome back", and they still
 * land on the demo afterwards. Only those buttons (their link carries a mark) and a friend's
 * invitation: the demo's plain address, which members keep and newsletters link, leads to sign-in
 * as before.
 */
class DemoGuestsStartAtSignUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Plan::query()->create([
            'slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_minutes' => 10, 'monthly_chars' => 10000,
            'monthly_requests' => 60, 'max_chars_per_request' => 1200, 'voice_tier' => 'standard',
            'tts_provider_policy' => 'google_cloud', 'dialogue_enabled' => false, 'custom_prompt_enabled' => false, 'is_active' => true,
        ]);
    }

    public function test_the_sites_try_the_demo_buttons_send_a_signed_out_visitor_to_sign_up_and_say_why(): void
    {
        foreach (['ar' => 'أنشئ حسابك المجاني لتجرّب العرض التجريبي', 'en' => 'Create your free account to try the demo'] as $locale => $line) {
            app()->setLocale($locale);
            $this->flushSession();

            $this->get($this->buttonLink())
                ->assertRedirect($this->localizedRoute('register'))
                ->assertSessionHas(SendDemoGuestsToSignUp::CAME_FOR_DEMO, true)
                // Where signing up or signing in leads next: the demo at its own address, without the mark.
                ->assertSessionHas('url.intended', route('demo.page'));

            // The page says why they see a form, and still offers sign-in to a member who was only signed out.
            $this->getLocalizedRoute('register')
                ->assertOk()
                ->assertSee($line)
                ->assertSee($this->localizedRoute('login'), false);

            // Opened on its own, the sign-up page keeps its usual line.
            $this->getLocalizedRoute('register')->assertOk()->assertDontSee($line);
        }
    }

    public function test_the_buttons_on_the_sites_pages_carry_the_mark_for_a_signed_out_visitor(): void
    {
        $marked = 'href="'.e(route('demo.page', [SendDemoGuestsToSignUp::MARK => 1])).'"';

        foreach (['home', 'pricing', 'samples'] as $page) {
            $html = $this->getLocalizedRoute($page)->assertOk()->getContent();

            $this->assertStringContainsString($marked, $html, "The {$page} page's button does not lead to sign-up.");
            // No link on the page is left on the demo's plain address.
            $this->assertStringNotContainsString('href="'.route('demo.page').'"', $html, "The {$page} page still has a plain demo link.");
        }
    }

    public function test_the_demos_plain_address_still_leads_a_signed_out_visitor_to_sign_in(): void
    {
        $member = User::factory()->create(['password' => Hash::make('Password123!')]);

        // A member's bookmark, a newsletter's button, the video page's button.
        $this->getLocalizedRoute('demo.page')
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionMissing(SendDemoGuestsToSignUp::CAME_FOR_DEMO);

        $this->postLocalizedRoute('login.submit', ['email' => $member->email, 'password' => 'Password123!'])
            ->assertRedirect($this->localizedRoute('demo.page'));
    }

    public function test_a_friends_invitation_leads_a_signed_out_visitor_to_sign_up_and_is_kept(): void
    {
        $member = User::factory()->create();
        $code = app(ReferralService::class)->ensureProfile($member)->referral_code;
        $invitation = $this->localizedRoute('demo.page').'?ref='.$code;
        $this->buttonLink();

        // Someone invited is new: sign-up, with the invitation remembered for when they do.
        $visit = $this->get($invitation)
            ->assertRedirect($this->localizedRoute('register'))
            ->assertSessionHas('url.intended', route('demo.page'));
        $this->assertNotNull($visit->getCookie(CaptureReferralVisit::COOKIE_NAME));

        // A member who opens one gets the demo, as always.
        $this->actingAs($member)->get($invitation)->assertOk();
    }

    public function test_signing_in_from_the_sign_up_page_lands_on_the_demo_and_it_opens(): void
    {
        $member = User::factory()->create(['password' => Hash::make('Password123!')]);

        $this->get($this->buttonLink())->assertRedirect($this->localizedRoute('register'));

        $this->postLocalizedRoute('login.submit', ['email' => $member->email, 'password' => 'Password123!'])
            ->assertRedirect($this->localizedRoute('demo.page'));

        // The next page is read from the session alone, as in a browser, not from a member the test put in place.
        Auth::forgetGuards();
        $this->getLocalizedRoute('demo.page')->assertOk();
    }

    public function test_a_signed_in_member_gets_the_demo_at_its_own_address(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);

        $this->getLocalizedRoute('demo.page')->assertOk();

        // A marked link (a page kept open from before signing in) leads to the same place, without the mark.
        $this->get($this->buttonLink(signedOut: true))->assertRedirect($this->localizedRoute('demo.page'));

        // And the site's own links are plain for a member.
        $this->assertSame(route('demo.page'), SendDemoGuestsToSignUp::link());
    }

    public function test_the_phone_apps_keep_their_own_sign_in_screen(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) ListenApp/1.0.0')
            ->get($this->buttonLink())
            ->assertRedirect($this->localizedRoute('login'));

        $this->flushSession();
        $this->withHeader('User-Agent', 'Mozilla/5.0')->withUnencryptedCookie(InApp::COOKIE, InApp::COOKIE_ANDROID)
            ->get($this->buttonLink())
            ->assertRedirect($this->localizedRoute('login'));
    }

    public function test_only_the_demo_page_itself_changes(): void
    {
        // Another page that needs an account still leads to sign-in, with the mark or without.
        $this->getLocalizedRoute('dashboard')->assertRedirect($this->localizedRoute('login'));
        $this->get($this->localizedRoute('dashboard').'?'.SendDemoGuestsToSignUp::MARK.'=1')->assertRedirect($this->localizedRoute('login'));

        // A request that wants data, not a page, gets the usual answer.
        $this->getJson($this->buttonLink())->assertUnauthorized();

        // Using the demo while signed out is refused as before, never sent to sign-up.
        $this->postLocalizedRoute('demo.quota')->assertRedirect($this->localizedRoute('login'));
    }

    /** The link of a "Try the demo" button as a signed-out visitor is given it, opened without the language redirects. */
    private function buttonLink(bool $signedOut = false): string
    {
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class]);

        $link = $signedOut ? route('demo.page', [SendDemoGuestsToSignUp::MARK => 1]) : SendDemoGuestsToSignUp::link();

        return (string) parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY);
    }
}
