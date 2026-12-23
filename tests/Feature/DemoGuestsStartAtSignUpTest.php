<?php

namespace Tests\Feature;

use App\Http\Middleware\SendDemoGuestsToSignUp;
use App\Models\Plan;
use App\Models\User;
use App\Support\InApp\InApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The home page's main button, "Try the demo", is most often tapped by someone new. Signed out,
 * they are sent to "create your account", not to the sign-in page that says "welcome back", and
 * they still land on the demo afterwards. The phone apps and every other page are as before.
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

    public function test_a_signed_out_visitor_at_the_demo_is_sent_to_sign_up_and_told_why(): void
    {
        foreach (['ar' => 'أنشئ حسابك المجاني لتجرّب العرض التجريبي', 'en' => 'Create your free account to try the demo'] as $locale => $line) {
            app()->setLocale($locale);
            $this->flushSession();

            $this->getLocalizedRoute('demo.page')
                ->assertRedirect($this->localizedRoute('register'))
                ->assertSessionHas(SendDemoGuestsToSignUp::CAME_FOR_DEMO, true);

            // The page says why they see a form, and still offers sign-in to a member who was only signed out.
            $this->getLocalizedRoute('register')
                ->assertOk()
                ->assertSee($line)
                ->assertSee($this->localizedRoute('login'), false);

            // Opened on its own, the sign-up page keeps its usual line.
            $this->getLocalizedRoute('register')->assertOk()->assertDontSee($line);
        }
    }

    public function test_signing_in_from_there_still_lands_on_the_demo(): void
    {
        $member = User::factory()->create(['password' => Hash::make('Password123!')]);

        $this->getLocalizedRoute('demo.page')->assertRedirect($this->localizedRoute('register'));

        $this->postLocalizedRoute('login.submit', ['email' => $member->email, 'password' => 'Password123!'])
            ->assertRedirect($this->localizedRoute('demo.page'));
    }

    public function test_a_signed_in_member_opens_the_demo_as_before(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member);
        $this->getLocalizedRoute('demo.page')->assertOk();
    }

    public function test_the_phone_apps_keep_their_own_sign_in_screen(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) ListenApp/1.0.0')
            ->getLocalizedRoute('demo.page')
            ->assertRedirect($this->localizedRoute('login'));

        $this->flushSession();
        $this->withHeader('User-Agent', 'Mozilla/5.0')->withUnencryptedCookie(InApp::COOKIE, InApp::COOKIE_ANDROID)
            ->getLocalizedRoute('demo.page')
            ->assertRedirect($this->localizedRoute('login'));
    }

    public function test_only_the_demo_page_itself_changes(): void
    {
        // Another page that needs an account still leads to sign-in.
        $this->getLocalizedRoute('dashboard')->assertRedirect($this->localizedRoute('login'));

        // A request that wants data, not a page, gets the usual answer.
        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ])->getJson($this->localizedRoute('demo.page'))->assertUnauthorized();

        // Using the demo while signed out is refused as before, never sent to sign-up.
        $this->postLocalizedRoute('demo.quota')->assertRedirect($this->localizedRoute('login'));
    }
}
