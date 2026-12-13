<?php

namespace Tests\Feature;

use App\Mcp\ConnectedApps;
use App\Models\ApiKey;
use App\Models\AppDevice;
use App\Models\BillingSubscription;
use App\Models\BillingTrial;
use App\Models\ClonedVoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\FirebaseTokenVerifier;
use App\Services\Auth\FirstJoin;
use App\Services\Auth\PhoneAuthBridgeService;
use App\Services\BlockedUserService;
use App\Services\PlanAccessService;
use App\Support\Api\ApiScopes;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mockery;
use Tests\TestCase;

/**
 * Google sign-in (OAuth callback): signing in and making new accounts work as
 * before, but an existing account found by its email is only joined to the
 * Google identity when Google says outright that it verified the address.
 *
 * The first Google, Apple or Firebase Google join of an account whose email was never
 * confirmed takes it back from whoever made it (App\Services\Auth\FirstJoin): someone may
 * have signed up first with the mailbox owner's address and a password of their own. The
 * password becomes a random one, every other session ends, and keys and connected AI apps go
 * while the account never paid. A confirmed account, or a join that is not the first, is
 * left exactly as before.
 */
class GoogleSignInLinkingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret']);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_an_existing_account_is_joined_when_google_says_the_email_is_verified(): void
    {
        $member = User::factory()->create(['email' => 'member@gmail.com']);
        $this->fakeGoogleUser(['email_verified' => true]);

        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-123', $member->fresh()->google_id);
    }

    public function test_the_older_verified_email_claim_also_counts(): void
    {
        $member = User::factory()->create(['email' => 'member@gmail.com']);
        $this->fakeGoogleUser(['verified_email' => 'true']);

        $this->getLocalizedRoute('auth.social.callback');

        $this->assertAuthenticatedAs($member);
    }

    public function test_an_existing_account_is_not_joined_without_the_verified_claim(): void
    {
        $member = User::factory()->create(['email' => 'member@gmail.com']);
        $this->fakeGoogleUser([]);

        $this->getLocalizedRoute('auth.social.callback')
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHasErrors(['email' => __('ui.backend.auth_social_unverified_email')]);

        $this->assertGuest();
        $this->assertNull($member->fresh()->google_id);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_new_account_is_still_made_without_the_claim(): void
    {
        $this->fakeGoogleUser([]);

        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $user = User::query()->where('email', 'member@gmail.com')->firstOrFail();
        $this->assertSame('google-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_account_already_joined_to_this_google_identity_signs_in_without_the_claim(): void
    {
        $member = User::factory()->create(['email' => 'member@gmail.com', 'google_id' => 'google-123']);
        $this->fakeGoogleUser([]);

        $this->getLocalizedRoute('auth.social.callback');

        $this->assertAuthenticatedAs($member);
    }

    public function test_an_address_google_marks_unverified_is_still_refused(): void
    {
        $this->fakeGoogleUser(['email_verified' => false]);

        $this->getLocalizedRoute('auth.social.callback')
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHasErrors(['email' => __('ui.backend.auth_social_no_email')]);

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_the_first_google_join_of_an_unconfirmed_account_that_never_paid_takes_it_back(): void
    {
        // A stranger signed up first with the mailbox owner's address and a password of their own,
        // stayed signed in on two devices with remember-me, and left keys and a connected app.
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        $voice = ClonedVoice::factory()->create(['user_id' => $member->id]);

        // The mailbox's owner signs in with Google.
        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-123', $member->google_id);
        $this->assertNotNull($member->email_verified_at, 'the email is confirmed');
        $this->assertFalse(Hash::check('the strangers password 1', (string) $member->password), 'the stranger\'s password is gone');
        $this->assertNotSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->whereIn('id', ['stranger-phone', 'stranger-laptop'])->count());
        // Never paid: the keys, the extension's key, the connected app and the phone go.
        $this->assertNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertNull($member->api_key_hash);
        $this->assertTrue($ways['app']->fresh()->isRevoked());
        $this->assertSame(0, AppDevice::query()->where('user_id', $member->id)->count());
        // What the account holds is untouched, and nothing is mailed.
        $this->assertTrue($voice->fresh()->exists);
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());

        // The owner's own browser stays signed in on its next page.
        $this->get($this->localizedRoute('dashboard'))->assertSuccessful();
        $this->assertAuthenticatedAs($member);

        // The stranger's password no longer opens the account.
        $this->signOutHere();
        $this->postLocalizedRoute('login.submit', ['email' => 'member@gmail.com', 'password' => 'the strangers password 1']);
        $this->assertGuest();
    }

    public function test_an_unconfirmed_account_that_paid_is_joined_exactly_as_before(): void
    {
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        // A card payment kept in the payments ledger.
        Payment::query()->create(['user_id' => $member->id, 'reference' => 'charge:ch_join', 'method' => Payment::METHOD_CARD,
            'amount_minor' => 900, 'currency' => 'USD', 'paid_at' => now()->subMonth()]);

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-123', $member->google_id);
        // Paid: the password, the remember-me token, the other devices and the integrations all stay.
        $this->assertNotNull($member->email_verified_at, 'Google confirms the email, as it already did');
        $this->assertTrue(Hash::check('the strangers password 1', (string) $member->password), 'the member\'s own password still works');
        $this->assertSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertTrue(DB::table('sessions')->where('id', 'stranger-phone')->exists(), 'the member\'s other devices stay signed in');
        $this->assertNotNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertNotNull($member->api_key_hash);
        $this->assertFalse($ways['app']->fresh()->isRevoked());
        $this->assertSame(1, AppDevice::query()->where('user_id', $member->id)->count());
    }

    public function test_a_live_paid_plan_or_stripe_subscription_counts_as_paid(): void
    {
        // A Stripe subscription that is active.
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        BillingSubscription::query()->create(['user_id' => $member->id, 'type' => 'default', 'stripe_id' => 'sub_join',
            'stripe_status' => 'active', 'stripe_price' => 'price_x', 'quantity' => 1]);
        $plan = Plan::factory()->paid()->create();
        app(PlanAccessService::class)->assignPlan($member, $plan, 'active', now()->addMonth(), now()->subDay());
        $planBefore = DB::table('subscriptions')->where('user_id', $member->id)->get()->toArray();

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $this->assertNotNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertFalse($ways['app']->fresh()->isRevoked());
        $this->assertEquals($planBefore, DB::table('subscriptions')->where('user_id', $member->id)->get()->toArray(), 'the plan is untouched');
    }

    public function test_a_free_trial_that_has_not_charged_is_not_a_payment(): void
    {
        // The stranger started a free trial with a card: its plan has a price, but nothing was paid.
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        $plan = Plan::factory()->paid()->create();
        app(PlanAccessService::class)->assignPlan($member, $plan, 'active', now()->addDays(7), now()->subDay());
        BillingTrial::query()->create(['user_id' => $member->id, 'plan_id' => $plan->id, 'quota_plan_id' => $plan->id,
            'billing_cycle' => 'monthly', 'status' => BillingTrial::STATUS_TRIALING, 'amount_cents' => 2900,
            'stripe_subscription_id' => 'sub_trial', 'started_at' => now(), 'trial_ends_at' => now()->addDays(7)]);
        BillingSubscription::query()->create(['user_id' => $member->id, 'type' => 'default', 'stripe_id' => 'sub_trial',
            'stripe_status' => 'trialing', 'stripe_price' => 'price_x', 'quantity' => 1, 'trial_ends_at' => now()->addDays(7)]);
        $this->assertFalse(FirstJoin::hasPaid($member));

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $this->assertNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertTrue($ways['app']->fresh()->isRevoked());
        // Its trial and plan stay as they were.
        $this->assertSame(BillingTrial::STATUS_TRIALING, BillingTrial::query()->where('user_id', $member->id)->value('status'));
        $this->assertSame($plan->id, app(PlanAccessService::class)->resolveActivePlanForUserId($member->id)?->id);
    }

    public function test_what_counts_as_a_payment(): void
    {
        $paid = fn (callable $make): bool => FirstJoin::hasPaid(tap(User::factory()->create(['email_verified_at' => null]), $make));

        $this->assertFalse($paid(fn () => null), 'a free account');
        $this->assertTrue($paid(fn (User $u) => Payment::query()->create(['user_id' => $u->id, 'reference' => 'charge:ch_'.$u->id,
            'method' => Payment::METHOD_CARD, 'amount_minor' => 500, 'currency' => 'USD', 'paid_at' => now()])), 'a charge in the ledger');
        $this->assertTrue($paid(fn (User $u) => BillingTrial::query()->create(['user_id' => $u->id, 'plan_id' => Plan::factory()->paid()->create()->id,
            'billing_cycle' => 'monthly', 'status' => BillingTrial::STATUS_PAID, 'amount_cents' => 900, 'paid_at' => now(),
            'started_at' => now()->subWeek(), 'trial_ends_at' => now()])), 'a trial that charged');
        $this->assertTrue($paid(fn (User $u) => BillingSubscription::query()->create(['user_id' => $u->id, 'type' => 'default',
            'stripe_id' => 'sub_c'.$u->id, 'stripe_status' => 'canceled', 'stripe_price' => 'p', 'quantity' => 1])), 'a cancelled subscription that charged');
        $this->assertFalse($paid(fn (User $u) => BillingSubscription::query()->create(['user_id' => $u->id, 'type' => 'default',
            'stripe_id' => 'sub_i'.$u->id, 'stripe_status' => 'incomplete', 'stripe_price' => 'p', 'quantity' => 1])), 'a checkout whose payment failed');
        $this->assertTrue($paid(fn (User $u) => app(PlanAccessService::class)->assignPlan($u, Plan::factory()->paid()->create(), 'active',
            now()->addMonth(), now()->subDay())), 'a paid plan the team granted');
        $this->assertFalse($paid(fn (User $u) => $this->cancelledUnpaidTrial($u, 'sub_ct'.$u->id)), 'a free trial cancelled before it charged');
    }

    public function test_a_free_trial_cancelled_before_it_charged_is_not_a_payment(): void
    {
        // The stranger started a free trial with their own card and cancelled it at once: its plan
        // runs to the trial's end date, but nothing was ever charged.
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        $plan = $this->cancelledUnpaidTrial($member, 'sub_trial_cancelled');
        $this->assertFalse(FirstJoin::hasPaid($member));
        $trialBefore = BillingTrial::query()->where('user_id', $member->id)->get()->toArray();
        $planBefore = DB::table('subscriptions')->where('user_id', $member->id)->get()->toArray();

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $this->assertNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertTrue($ways['app']->fresh()->isRevoked());
        $this->assertSame(0, AppDevice::query()->where('user_id', $member->id)->count());
        // Its trial and plan stay as they were.
        $this->assertEquals($trialBefore, BillingTrial::query()->where('user_id', $member->id)->get()->toArray());
        $this->assertEquals($planBefore, DB::table('subscriptions')->where('user_id', $member->id)->get()->toArray());
        $this->assertSame($plan->id, app(PlanAccessService::class)->resolveActivePlanForUserId($member->id)?->id);
    }

    public function test_a_confirmed_account_is_joined_exactly_as_before(): void
    {
        $member = $this->strangersAccount(['email_verified_at' => now()->subYear()]);
        $password = (string) $member->password;
        $ways = $this->waysIn($member);

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-123', $member->google_id);
        $this->assertSame($password, (string) $member->password);
        $this->assertSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertTrue(DB::table('sessions')->where('id', 'stranger-phone')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'stranger-laptop')->exists());
        $this->assertNotNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertNotNull($member->api_key_hash);
        $this->assertFalse($ways['app']->fresh()->isRevoked());
        $this->assertSame(1, AppDevice::query()->where('user_id', $member->id)->count());
    }

    public function test_a_join_that_is_not_the_first_changes_nothing(): void
    {
        // Already joined to another identity (here Apple), its email somehow still unconfirmed.
        $member = $this->strangersAccount(['apple_id' => 'apple-earlier']);
        $password = (string) $member->password;
        $ways = $this->waysIn($member);

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-123', $member->google_id);
        $this->assertSame($password, (string) $member->password);
        $this->assertSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertTrue(DB::table('sessions')->where('id', 'stranger-phone')->exists());
        $this->assertNotNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertFalse($ways['app']->fresh()->isRevoked());

        // Nor does signing in again with the Google identity it is joined to.
        $this->signOutHere();
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();
        $member->refresh();
        $this->assertSame($password, (string) $member->password);
        $this->assertTrue(DB::table('sessions')->where('id', 'stranger-laptop')->exists());
    }

    public function test_apple_on_the_website_takes_an_unconfirmed_account_back_too(): void
    {
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);

        $this->appleWebFinish('member@gmail.com', 'apple-owner')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('apple-owner', $member->apple_id);
        $this->assertNotNull($member->email_verified_at);
        $this->assertFalse(Hash::check('the strangers password 1', (string) $member->password));
        $this->assertNotSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertFalse(DB::table('sessions')->where('id', 'stranger-phone')->exists());
        $this->assertNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertTrue($ways['app']->fresh()->isRevoked());
    }

    public function test_the_firebase_google_button_takes_an_unconfirmed_account_back_too(): void
    {
        $member = $this->strangersAccount();
        $ways = $this->waysIn($member);
        $verifier = Mockery::mock(FirebaseTokenVerifier::class);
        $verifier->shouldReceive('verify')->with('google-token', 'google.com')->andReturn([
            'uid' => 'firebase-owner', 'phone_number' => null, 'email' => 'member@gmail.com', 'email_verified' => true,
            'display_name' => 'Owner', 'photo_url' => null, 'provider_ids' => ['google.com'], 'provider_emails' => ['google.com' => 'member@gmail.com'],
        ]);
        $this->app->instance(FirebaseTokenVerifier::class, $verifier);

        $joined = app(PhoneAuthBridgeService::class)->resolveUserFromGoogleIdToken('google-token', '127.0.0.1');

        $this->assertSame($member->id, $joined->id);
        $member->refresh();
        $this->assertSame('firebase-owner', $member->firebase_uid);
        $this->assertNotNull($member->email_verified_at);
        $this->assertFalse(Hash::check('the strangers password 1', (string) $member->password));
        $this->assertNotSame('strangers-remember-token', (string) $member->remember_token);
        $this->assertFalse(DB::table('sessions')->where('id', 'stranger-laptop')->exists());
        $this->assertNull(ApiKey::findActiveByPlain($ways['key']));
        $this->assertTrue($ways['app']->fresh()->isRevoked());
    }

    public function test_the_strangers_session_kept_outside_the_database_ends_too(): void
    {
        // A server whose sessions are files: deleting the session table's rows reaches none of them.
        $dir = sys_get_temp_dir().'/first-join-sessions-'.Str::random(8);
        mkdir($dir, 0777, true);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        app('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');

        try {
            $member = $this->strangersAccount();
            // The stranger's browser, signed in.
            $id = Str::random(40);
            $store = new Store((string) config('session.cookie'), new FileSessionHandler(new Filesystem, $dir, 120), $id, (string) config('session.serialization', 'php'));
            $store->start();
            $store->put(Auth::guard('web')->getName(), $member->id);
            $store->put('password_hash_web', (string) $member->password);
            $store->put('_token', Str::random(40));
            $store->save();
            $this->assertSame(200, $this->asSession($id)->status(), 'signed in before');

            // The mailbox's owner joins with Google, in their own browser.
            $this->signOutHere();
            $this->defaultCookies = [];
            $this->fakeGoogleUser(['email_verified' => true]);
            $this->getLocalizedRoute('auth.social.callback')->assertRedirect();
            $this->assertSame('google-123', $member->fresh()->google_id);

            // The stranger's next page: signed out.
            $this->assertSame(401, $this->asSession($id)->status(), 'the stranger no longer holds the account');
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }
    }

    public function test_a_blocked_unconfirmed_account_is_still_refused_without_an_error(): void
    {
        $member = $this->strangersAccount();
        app(BlockedUserService::class)->block($member, 'abuse');

        $this->fakeGoogleUser(['email_verified' => true]);
        $this->getLocalizedRoute('auth.social.callback')
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHas('blocked_notice');

        $this->assertGuest();
        $this->assertFalse(Hash::check('the strangers password 1', (string) $member->fresh()->password));
    }

    /**
     * An account made with an email and a password, the email never confirmed, signed in on two
     * devices with remember-me.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function strangersAccount(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge([
            'email' => 'member@gmail.com', 'email_verified_at' => null, 'password' => Hash::make('the strangers password 1'),
            'remember_token' => 'strangers-remember-token', 'google_id' => null, 'apple_id' => null, 'firebase_uid' => null,
            'subscription_status_checked_at' => now(),
        ], $attrs));
        foreach (['stranger-phone', 'stranger-laptop'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }

        return $user->fresh();
    }

    /**
     * A free trial cancelled at period end before it charged (TrialOutcomeService: canceled, paid_at
     * empty), its priced plan still on until the trial's end date, as Stripe still calls it trialing.
     */
    private function cancelledUnpaidTrial(User $user, string $stripeId): Plan
    {
        $plan = Plan::factory()->paid()->create();
        app(PlanAccessService::class)->assignPlan($user, $plan, 'active', now()->addDays(7), now()->subDay());
        BillingTrial::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'quota_plan_id' => $plan->id,
            'billing_cycle' => 'monthly', 'status' => BillingTrial::STATUS_CANCELED, 'amount_cents' => 2900, 'canceled_at' => now(),
            'stripe_subscription_id' => $stripeId, 'started_at' => now(), 'trial_ends_at' => now()->addDays(7)]);
        BillingSubscription::query()->create(['user_id' => $user->id, 'type' => 'default', 'stripe_id' => $stripeId,
            'stripe_status' => 'trialing', 'stripe_price' => 'price_x', 'quantity' => 1, 'trial_ends_at' => now()->addDays(7)]);

        return $plan;
    }

    /**
     * A developer key, the extension's key, an AI app connected with "Sign in with Listen", and a
     * phone with the app.
     *
     * @return array{key: string, app: ApiKey}
     */
    private function waysIn(User $user): array
    {
        $issued = ApiKey::issue($user, 'key', [ApiScopes::HISTORY_READ, ApiScopes::USER_READ]);
        $user->issueApiKey();
        $app = ApiKey::forConnectedApp($user, 'An AI app', (string) Str::uuid(), ConnectedApps::SCOPES);
        AppDevice::query()->create(['user_id' => $user->id, 'platform' => 'android', 'token_hash' => AppDevice::hashOf('push-token-1'),
            'token' => 'push-token-1', 'last_seen_at' => now()]);

        return ['key' => $issued['plain'], 'app' => $app];
    }

    /** "Sign in with Apple" on the website, back in this browser with Apple's checked answer. */
    private function appleWebFinish(string $email, string $sub): \Illuminate\Testing\TestResponse
    {
        $ticket = Str::random(48);
        Cache::put('listen:apple_web_ticket:'.hash('sha256', $ticket), [
            'outcome' => 'signed', 'nonce' => 'nonce-apple', 'name' => '', 'refresh' => null,
            'claims' => ['sub' => $sub, 'email' => $email, 'email_verified' => true],
        ], now()->addMinutes(2));

        return $this->withSession(['apple_web.nonce' => 'nonce-apple'])
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('auth.apple.finish').'?ticket='.$ticket);
    }

    /** A request from the browser holding this session (its cookie), signed in or not by it alone. */
    private function asSession(string $sessionId): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];

        return $this->withCredentials()->withCookie((string) config('session.cookie'), $sessionId)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->getJson($this->localizedRoute('billing.extra-credits'));
    }

    /** This browser signs out without touching the account. */
    private function signOutHere(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    /**
     * @param  array<string, mixed>  $claims  what Google's user info says about the email
     */
    private function fakeGoogleUser(array $claims): void
    {
        $googleUser = (new SocialiteUser)->setRaw(['sub' => 'google-123', 'email' => 'member@gmail.com'] + $claims)->map([
            'id' => 'google-123',
            'name' => 'Google Member',
            'nickname' => null,
            'email' => 'member@gmail.com',
            'avatar' => 'https://example.test/avatar.png',
        ]);

        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }
}
