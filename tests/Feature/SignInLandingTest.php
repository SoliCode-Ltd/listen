<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\AuthSettingsService;
use App\Services\Auth\PhoneAuthBridgeService;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Where a member lands after signing in or up, whichever way they do it: the page they were heading
 * to, else the dashboard, on any plan.
 */
class SignInLandingTest extends TestCase
{
    use RefreshDatabase;

    private Plan $starter;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'slug' => 'free', 'name' => 'FREE', 'price_cents' => 0, 'monthly_minutes' => 5,
            'monthly_chars' => 4500, 'monthly_requests' => 50, 'max_chars_per_request' => 600, 'is_active' => true,
        ]);
        $this->starter = Plan::create([
            'slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_minutes' => 250,
            'monthly_chars' => 225000, 'monthly_requests' => 3000, 'max_chars_per_request' => 3000, 'is_active' => true,
        ]);
    }

    private function landedOn(TestResponse $response): string
    {
        $url = (string) ($response->headers->get('Location') ?: $response->json('redirect'));

        return (string) preg_replace('#^/[a-z]{2}(?=/|$)#', '', (string) parse_url($url, PHP_URL_PATH));
    }

    private function signIn(User $user): TestResponse
    {
        return $this->postLocalizedRoute('login.submit', ['email' => $user->email, 'password' => 'password']);
    }

    private function signUp(): TestResponse
    {
        return $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member', 'email' => 'new@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ]);
    }

    private function signInByPhone(): TestResponse
    {
        SiteSetting::set(AuthSettingsService::KEY_PHONE_ENABLED, '1', AuthSettingsService::GROUP);
        SiteSetting::set(AuthSettingsService::KEY_FIREBASE_PHONE_ENABLED, '1', AuthSettingsService::GROUP);
        SiteSetting::set(AuthSettingsService::KEY_FIREBASE_API_KEY, 'AIzaSyMockKey', AuthSettingsService::GROUP);
        SiteSetting::set(AuthSettingsService::KEY_FIREBASE_AUTH_DOMAIN, 'listen.firebaseapp.com', AuthSettingsService::GROUP);
        SiteSetting::set(AuthSettingsService::KEY_FIREBASE_PROJECT_ID, 'listen-project', AuthSettingsService::GROUP);
        SiteSetting::set(AuthSettingsService::KEY_FIREBASE_APP_ID, '1:123456789:web:abcdef012345', AuthSettingsService::GROUP);
        $user = User::factory()->create(['phone_number' => '+201234567890', 'phone_verified_at' => now()]);
        $bridge = Mockery::mock(PhoneAuthBridgeService::class);
        $bridge->shouldReceive('resolveUserFromIdToken')->andReturn($user);
        $this->app->instance(PhoneAuthBridgeService::class, $bridge);

        return $this->postJsonLocalizedRoute('auth.phone.verify', ['id_token' => 'token', 'intent' => 'login'])->assertOk();
    }

    private function signInWithGoogle(): TestResponse
    {
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret']);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn((new SocialiteUser)->setRaw(['sub' => 'google-1', 'email' => 'member@gmail.com', 'email_verified' => true])->map([
            'id' => 'google-1', 'name' => 'Google Member', 'nickname' => null, 'email' => 'member@gmail.com', 'avatar' => null,
        ]));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        return $this->getLocalizedRoute('auth.social.callback');
    }

    public function test_a_new_member_starts_on_the_dashboard(): void
    {
        $response = $this->signUp();

        $this->assertAuthenticated();
        $this->assertSame('/dashboard', $this->landedOn($response));
    }

    public function test_every_member_signs_in_to_the_dashboard(): void
    {
        $paid = User::factory()->create();
        app(PlanAccessService::class)->assignPlan($paid, $this->starter, 'active', now()->addMonth());

        $members = ['free' => User::factory()->create(), 'paid' => $paid, 'admin' => User::factory()->create(['is_admin' => true])];
        foreach ($members as $who => $member) {
            $this->flushSession();
            auth()->logout();
            $this->assertSame('/dashboard', $this->landedOn($this->signIn($member)), $who);
        }
    }

    public function test_signing_in_by_phone_or_with_google_lands_on_the_dashboard_too(): void
    {
        $this->assertSame('/dashboard', $this->landedOn($this->signInByPhone()));

        $this->flushSession();
        auth()->logout();
        $this->assertSame('/dashboard', $this->landedOn($this->signInWithGoogle()));
    }

    public function test_the_page_a_member_was_heading_to_comes_first(): void
    {
        $user = User::factory()->create();
        // Another page whose address only begins like the old demo's is another page.
        foreach (['/en/pricing', '/en/billing?plan=creator', '/ar/demo-voices', '/demo/anything'] as $page) {
            $this->flushSession();
            auth()->logout();
            $this->withSession(['url.intended' => url($page)]);

            $this->signIn($user)->assertRedirect(url($page));
        }
    }

    public function test_only_an_admin_is_taken_on_to_the_admin(): void
    {
        $this->withSession(['url.intended' => url('/admin/users')]);
        $this->signIn(User::factory()->create())->assertRedirect(route('dashboard'));

        $this->flushSession();
        auth()->logout();
        $this->withSession(['url.intended' => url('/admin/users')]);
        $this->signIn(User::factory()->create(['is_admin' => true]))->assertRedirect(url('/admin/users'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function oldDemoAddresses(): array
    {
        return [
            'English' => ['/en/demo', '/en/dashboard'],
            'Arabic' => ['/ar/demo', '/ar/dashboard'],
            'with a query' => ['/ar/demo?try=1&gclid=abc', '/ar/dashboard'],
            'with a slash' => ['/en/demo/', '/en/dashboard'],
            // Without a language: the one of the page they sign in on.
            'without a language' => ['/demo', '/dashboard'],
        ];
    }

    /** A visit that was heading to the demo page when it moved into the dashboard. */
    #[DataProvider('oldDemoAddresses')]
    public function test_a_visit_still_heading_to_the_old_demo_page_lands_on_the_dashboard(string $heading, string $landing): void
    {
        $member = User::factory()->create();
        $ways = [
            'sign in' => fn (): TestResponse => $this->signIn($member),
            'sign up' => fn (): TestResponse => $this->signUp(),
            'phone' => fn (): TestResponse => $this->signInByPhone(),
            'google' => fn (): TestResponse => $this->signInWithGoogle(),
        ];

        foreach ($ways as $how => $way) {
            $this->flushSession();
            auth()->logout();
            $this->withSession(['url.intended' => url($heading)]);
            $response = $way();

            $this->assertSame(url($landing), $response->headers->get('Location') ?: $response->json('redirect'), $how);
        }
    }
}
