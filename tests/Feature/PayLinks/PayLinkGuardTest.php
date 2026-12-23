<?php

namespace Tests\Feature\PayLinks;

use App\Mcp\ConnectedApps;
use App\Models\ApiKey;
use App\Models\AppDevice;
use App\Models\CharPackPurchase;
use App\Models\PayLink;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\FirebaseTokenVerifier;
use App\Services\Auth\PhoneAuthBridgeService;
use App\Services\Billing\ExtraCredits;
use App\Services\Billing\StripePackGateway;
use App\Services\PlanAccessService;
use App\Support\Api\ApiScopes;
use App\Support\CreditPeriod;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mockery;
use Tests\Support\FakeStripePackGateway;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * An account a pay link made pays with its saved card only once that card can be its own
 * (PayLinks::needsCardAgain): extra credits, the checkout page and a plan bought
 * without a card all ask for a card while its email is unconfirmed, or while the card is still
 * the one the link paid with. Its first Google, Apple or Firebase sign-in ends every other way
 * into it. Every other member is left exactly as before.
 */
class PayLinkGuardTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    private FakeStripePackGateway $packs;

    /** The Google identity the faked callback answers with. */
    private SocialiteUser $googleUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret']);

        SiteSetting::set(CreditPeriod::SWITCH_SETTING, now()->subMonths(2)->toDateTimeString(), 'billing');
        SiteSetting::set(ExtraCredits::ENABLED_SETTING, '1', 'billing');
        $this->packs = new FakeStripePackGateway;
        $this->app->instance(StripePackGateway::class, $this->packs);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();
        Mockery::close();

        parent::tearDown();
    }

    public function test_extra_credits_never_charge_the_saved_card_of_an_unconfirmed_pay_link_account(): void
    {
        $member = $this->payLinkAccount();
        $this->packs->card = $this->packCard('pm_card_x');

        $this->actingAs($member)->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', __('pay_link.card_again'));

        $this->assertSame([], $this->packs->charges, 'nothing was charged');
        $this->assertSame(CharPackPurchase::STATUS_FAILED, CharPackPurchase::query()->sole()->status);
        // The dialog asks for a card: it shows no saved one.
        $this->offer($member)->assertOk()->assertJsonPath('card', null);

        // Even when Stripe cannot be asked and only Billing's copy of the card is known.
        Cache::flush();
        $member->forceFill(['pm_type' => 'visa', 'pm_last_four' => '4242'])->save();
        $this->packs->card = null;
        $this->app->instance(StripePackGateway::class, new class extends FakeStripePackGateway
        {
            public function savedCard(string $customerId): ?array
            {
                throw new \RuntimeException('Stripe is unreachable (test).');
            }
        });
        $this->offer($member->fresh())->assertOk()->assertJsonPath('card', null);

        // A card typed in the dialog is never stopped.
        $this->app->instance(StripePackGateway::class, $this->packs);
        $this->actingAs($member->fresh())->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30, 'payment_method' => 'pm_typed'])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame('pm_typed', $this->packs->charges[0]['paymentMethodId']);
    }

    public function test_the_checkout_asks_such_an_account_for_a_card(): void
    {
        $member = $this->payLinkAccount();
        $this->customerWithCard('cus_pl', 'pm_card_x');

        $this->checkoutPage($member)
            ->assertSee('const hasDefaultPaymentMethod = false;', false)
            ->assertDontSee('•••• 4242', false);

        $before = count($this->stripe->requests);
        $this->actingAs($member)->postJsonLocalizedRoute('billing.subscribe', ['plan' => 'pro', 'billing_cycle' => 'monthly'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', __('pay_link.card_again'));

        // Only the card was read: nothing created, nothing charged.
        $this->assertSame(['get /v1/customers/cus_pl'], array_slice($this->stripe->paths(), $before));
    }

    public function test_a_confirmed_email_does_not_free_the_pay_links_own_card(): void
    {
        $member = $this->payLinkAccount();
        // The mailbox's owner confirmed the email through the link (or a Google join did).
        $member->forceFill(['email_verified_at' => now()])->save();
        $member = $member->fresh();
        $this->packs->card = $this->packCard('pm_card_x');

        $this->actingAs($member)->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30])
            ->assertStatus(422)
            ->assertJsonPath('message', __('pay_link.card_again'));
        $this->assertSame([], $this->packs->charges);

        $this->customerWithCard('cus_pl', 'pm_card_x');
        $this->actingAs($member)->postJsonLocalizedRoute('billing.subscribe', ['plan' => 'pro', 'billing_cycle' => 'monthly'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('pay_link.card_again'));

        // The member saved another card as the default: the normal path.
        $this->packs->card = $this->packCard('pm_own');
        $this->actingAs($member)->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame('pm_own', $this->packs->charges[0]['paymentMethodId']);

        $this->customerWithCard('cus_pl', 'pm_own');
        $this->checkoutPage($member)
            ->assertSee('const hasDefaultPaymentMethod = true;', false)
            ->assertSee('•••• 4242', false);
        $response = $this->actingAs($member)->postJsonLocalizedRoute('billing.subscribe', ['plan' => 'pro', 'billing_cycle' => 'monthly']);
        $this->assertNotSame(__('pay_link.card_again'), $response->json('message'), 'past the guard');
    }

    public function test_other_members_keep_their_saved_card(): void
    {
        $member = User::factory()->create(['stripe_id' => 'cus_member', 'email_verified_at' => null, 'subscription_status_checked_at' => now()]);
        app(PlanAccessService::class)->assignPlan($member, $this->pro, 'active', now()->addMonth(), now()->subDay());
        // A pay link made some other account.
        $this->payLinkAccount();
        $this->packs->card = $this->packCard('pm_card_x');

        $this->actingAs($member)->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame('pm_card_x', $this->packs->charges[0]['paymentMethodId']);
        $this->offer($member)->assertOk()->assertJsonPath('card.last4', '4242');

        $this->customerWithCard('cus_member', 'pm_card_x');
        $this->checkoutPage($member)
            ->assertSee('const hasDefaultPaymentMethod = true;', false)
            ->assertSee('•••• 4242', false);

        // A plan bought without a card: no extra Stripe call for them (the checkout reads the card once, as before).
        $this->customerWithoutCard('cus_member');
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([]));
        $before = count($this->stripe->requests);
        $response = $this->actingAs($member)->postJsonLocalizedRoute('billing.subscribe', ['plan' => 'pro', 'billing_cycle' => 'monthly'])
            ->assertStatus(422);
        $this->assertNotSame(__('pay_link.card_again'), $response->json('message'));
        $customerReads = array_filter(array_slice($this->stripe->paths(), $before), fn (string $path): bool => $path === 'get /v1/customers/cus_member');
        $this->assertCount(1, $customerReads);
    }

    public function test_the_first_google_join_of_a_pay_link_account_ends_its_other_sessions(): void
    {
        // The payer's browser, signed in with remember-me on an email that is someone else's.
        $member = $this->payLinkAccount(['remember_token' => 'payers-remember-token', 'password' => Hash::make('set-by-the-link')]);
        $password = (string) $member->password;
        $this->savedSessions($member, ['payer-phone', 'payer-laptop']);

        // The mailbox's owner signs in with Google.
        $this->fakeGoogle('ali@example.com', 'google-owner');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('google-owner', $member->google_id);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $member->id)->count(), 'the payer\'s sessions ended');
        $this->assertNotSame('payers-remember-token', (string) $member->remember_token);
        // Still the password the link set, which nobody knows: it changes too, so a session kept
        // anywhere else ends on its next page.
        $this->assertNotSame($password, (string) $member->password, 'the password nobody knows is changed');

        // A second join (Apple after Google) does nothing more.
        $this->signOutHere();
        $this->savedSessions($member, ['owner-tablet']);
        $token = (string) $member->remember_token;
        $this->appleWebFinish('ali@example.com', 'apple-owner')->assertRedirect();
        $member->refresh();
        $this->assertSame('apple-owner', $member->apple_id);
        $this->assertTrue(DB::table('sessions')->where('id', 'owner-tablet')->exists());
        $this->assertSame($token, (string) $member->remember_token);
    }

    public function test_a_password_the_mailbox_owner_chose_is_left_alone_at_the_join(): void
    {
        $member = $this->payLinkAccount(['remember_token' => 'payers-remember-token']);
        $this->savedSessions($member, ['payer-phone']);
        // The mailbox's owner reset the password first (the reset itself ended the payer's sessions).
        $member->forceFill(['password' => Hash::make('the-mailbox-owners-own-password')])->save();
        $password = (string) $member->fresh()->password;

        $this->fakeGoogle('ali@example.com', 'google-owner');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertSame('google-owner', $member->google_id);
        $this->assertSame($password, (string) $member->password, 'theirs: they still sign in with it');
        $this->assertTrue(Hash::check('the-mailbox-owners-own-password', (string) $member->password));
        $this->assertFalse(DB::table('sessions')->where('id', 'payer-phone')->exists());
        $this->assertNotSame('payers-remember-token', (string) $member->remember_token);
    }

    public function test_the_first_join_ends_a_session_kept_outside_the_database(): void
    {
        // A server whose sessions are files: deleting the session table's rows reaches none of them.
        $dir = sys_get_temp_dir().'/pay-link-sessions-'.Str::random(8);
        mkdir($dir, 0777, true);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        app('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');

        try {
            $member = $this->payLinkAccount(['remember_token' => 'payers-remember-token']);
            // The payer's browser, signed in as the paying browser's one sign-in left it.
            $id = Str::random(40);
            $store = new Store((string) config('session.cookie'), new FileSessionHandler(new Filesystem, $dir, 120), $id, (string) config('session.serialization', 'php'));
            $store->start();
            $store->put(Auth::guard('web')->getName(), $member->id);
            $store->put('_token', Str::random(40));
            $store->save();
            $this->assertSame(200, $this->asSession($id)->status(), 'signed in before');

            // The mailbox's owner joins with Google, in their own browser.
            $this->signOutHere();
            $this->defaultCookies = [];
            $this->fakeGoogle('ali@example.com', 'google-owner');
            $this->getLocalizedRoute('auth.social.callback')->assertRedirect();
            $this->assertSame('google-owner', $member->fresh()->google_id);

            // The payer's next page: signed out.
            $this->assertSame(401, $this->asSession($id)->status(), 'the payer no longer holds the account');
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }
    }

    public function test_the_first_join_ends_the_payers_keys_and_apps(): void
    {
        // A plan that includes the developer API.
        $this->pro->forceFill(['api_access_enabled' => true, 'commercial_use_allowed' => true, 'voice_tier' => 'hd'])->save();
        $member = $this->payLinkAccount();
        $other = $this->payersWaysIn($member);
        $this->withHeaders(['X-Listen-Api-Key' => $other['key']])->getJson('/v1/history')->assertOk();

        // The mailbox's owner joins with Google.
        $this->fakeGoogle('ali@example.com', 'google-owner');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();
        $this->assertSame('google-owner', $member->fresh()->google_id);

        $this->assertNull(ApiKey::findActiveByPlain($other['key']), 'the payer\'s developer key');
        $this->assertNull($member->fresh()->api_key_hash, 'the payer\'s extension key');
        $this->assertTrue($other['app']->fresh()->isRevoked(), 'the AI app the payer connected');
        $this->assertSame(0, AppDevice::query()->where('user_id', $member->id)->count(), 'the payer\'s phone gets no more notices');
        $this->signOutHere();
        $this->withHeaders(['X-Listen-Api-Key' => $other['key']])->getJson('/v1/history')->assertUnauthorized();
    }

    public function test_keys_made_after_a_reset_survive_the_join(): void
    {
        $this->pro->forceFill(['api_access_enabled' => true, 'commercial_use_allowed' => true, 'voice_tier' => 'hd'])->save();
        $member = $this->payLinkAccount();
        $payers = $this->payersWaysIn($member);

        // The mailbox's owner resets the password: the payer's keys, apps and phone go with it.
        $this->postLocalizedRoute('password.update', ['token' => Password::broker()->createToken($member), 'email' => $member->email,
            'password' => 'the owners own password', 'password_confirmation' => 'the owners own password'])->assertRedirect(route('login'));
        $this->assertNull(ApiKey::findActiveByPlain($payers['key']));
        $this->assertNull($member->fresh()->api_key_hash);
        $this->assertTrue($payers['app']->fresh()->isRevoked());
        $this->assertSame(0, AppDevice::query()->where('user_id', $member->id)->count());

        // The owner, signed in with their password, makes their own; a Google join later leaves them alone.
        $owners = $this->payersWaysIn($member->fresh(), 'owner');
        $this->signOutHere();
        $this->fakeGoogle('ali@example.com', 'google-owner');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $member->refresh();
        $this->assertSame('google-owner', $member->google_id);
        $this->assertNotNull(ApiKey::findActiveByPlain($owners['key']));
        $this->assertNotNull($member->api_key_hash);
        $this->assertFalse($owners['app']->fresh()->isRevoked());
        $this->assertSame(1, AppDevice::query()->where('user_id', $member->id)->count());
        $this->assertTrue(Hash::check('the owners own password', (string) $member->password));
    }

    public function test_a_reset_of_any_other_account_keeps_its_keys(): void
    {
        $member = User::factory()->create(['email' => 'member@example.com', 'password' => Hash::make('old password 1')]);
        // A pay link made some other account.
        $this->payLinkAccount();
        $theirs = $this->payersWaysIn($member);

        $this->postLocalizedRoute('password.update', ['token' => Password::broker()->createToken($member), 'email' => $member->email,
            'password' => 'a new password 1', 'password_confirmation' => 'a new password 1'])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('a new password 1', (string) $member->fresh()->password));
        $this->assertNotNull(ApiKey::findActiveByPlain($theirs['key']));
        $this->assertNotNull($member->fresh()->api_key_hash);
        $this->assertFalse($theirs['app']->fresh()->isRevoked());
        $this->assertSame(1, AppDevice::query()->where('user_id', $member->id)->count());
    }

    public function test_a_join_after_the_email_was_confirmed_through_the_link_still_ends_the_sessions(): void
    {
        $member = $this->payLinkAccount(['remember_token' => 'payers-remember-token', 'email_verified_at' => now()]);
        $this->savedSessions($member, ['payer-phone']);

        $this->fakeGoogle('ali@example.com', 'google-owner');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertFalse(DB::table('sessions')->where('id', 'payer-phone')->exists());
        $this->assertNotSame('payers-remember-token', (string) $member->fresh()->remember_token);
    }

    public function test_apple_and_the_firebase_google_button_end_them_too(): void
    {
        // Apple on the website, as the first join.
        $apple = $this->payLinkAccount(['remember_token' => 'payers-remember-token']);
        $this->savedSessions($apple, ['payer-phone']);
        $this->appleWebFinish('ali@example.com', 'apple-owner')->assertRedirect();
        $this->assertFalse(DB::table('sessions')->where('id', 'payer-phone')->exists());
        $this->assertNotSame('payers-remember-token', (string) $apple->fresh()->remember_token);

        // The Firebase Google button, on another pay-link account.
        $this->signOutHere();
        $firebase = $this->payLinkAccount(['email' => 'sara@example.com', 'stripe_id' => 'cus_pl2', 'remember_token' => 'payers-remember-token'], 'cus_pl2');
        $this->savedSessions($firebase, ['payer-laptop']);
        $verifier = Mockery::mock(FirebaseTokenVerifier::class);
        $verifier->shouldReceive('verify')->with('google-token', 'google.com')->andReturn([
            'uid' => 'firebase-owner', 'phone_number' => null, 'email' => 'sara@example.com', 'email_verified' => true,
            'display_name' => 'Sara', 'photo_url' => null, 'provider_ids' => ['google.com'], 'provider_emails' => ['google.com' => 'sara@example.com'],
        ]);
        $this->app->instance(FirebaseTokenVerifier::class, $verifier);

        $joined = app(PhoneAuthBridgeService::class)->resolveUserFromGoogleIdToken('google-token', '127.0.0.1');

        $this->assertSame($firebase->id, $joined->id);
        $this->assertSame('firebase-owner', $joined->fresh()->firebase_uid);
        $this->assertFalse(DB::table('sessions')->where('id', 'payer-laptop')->exists());
        $this->assertNotSame('payers-remember-token', (string) $joined->fresh()->remember_token);
    }

    public function test_other_accounts_joined_the_same_way_keep_their_sessions(): void
    {
        // Its email confirmed: a confirmed account a pay link did not make is joined as before. (One whose
        // email was never confirmed is taken back at its first join: GoogleSignInLinkingTest.)
        $member = User::factory()->create(['email' => 'ali@example.com', 'remember_token' => 'members-remember-token', 'email_verified_at' => now()]);
        $this->savedSessions($member, ['member-phone']);

        $this->fakeGoogle('ali@example.com', 'google-member');
        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $this->assertTrue(DB::table('sessions')->where('id', 'member-phone')->exists());
        $this->assertSame('members-remember-token', (string) $member->fresh()->remember_token);
    }

    public function test_a_way_to_pay_by_hand_chosen_before_signing_up_is_kept(): void
    {
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('register').'?plan=pro&billing_cycle=monthly&payment_method=instapay')->assertOk();
        $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly', 'payment_method' => 'instapay']), session('url.intended'));

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('register').'?plan=pro&billing_cycle=yearly&payment_method=vodafone_cash')->assertOk();
        $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'yearly', 'payment_method' => 'vodafone_cash']), session('url.intended'));

        // Anything else is left out, as before.
        foreach (['card', 'javascript:alert(1)'] as $other) {
            $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
                ->get($this->localizedRoute('register').'?plan=pro&billing_cycle=monthly&payment_method='.urlencode($other))->assertOk();
            $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly']), session('url.intended'));
        }
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('register').'?plan=pro&billing_cycle=monthly&payment_method[]=instapay')->assertOk();
        $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly']), session('url.intended'));
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * An account a pay link made: its email not yet confirmed, its Stripe customer the link's, its
     * plan on, and the link claimed with the card it paid with (pm_card_x).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function payLinkAccount(array $attrs = [], string $customer = 'cus_pl'): User
    {
        $user = User::factory()->create(array_merge([
            'email' => 'ali@example.com', 'email_verified_at' => null, 'stripe_id' => $customer,
            'google_id' => null, 'apple_id' => null, 'firebase_uid' => null,
            'subscription_status_checked_at' => now(),
        ], $attrs));
        app(PlanAccessService::class)->assignPlan($user, $this->pro, 'active', now()->addMonth(), now()->subDay());
        $this->payLink([
            'status' => PayLink::CLAIMED, 'email' => $user->email, 'user_id' => $user->id, 'created_account' => true,
            'stripe_customer_id' => $customer, 'stripe_subscription_id' => 'sub_'.$customer, 'stripe_payment_method_id' => 'pm_card_x',
            'paid_at' => now(), 'claimed_at' => now(), 'claimed_via' => 'browser',
            // The password as finish() made it: nobody knows it.
            'password_check' => hash('sha256', (string) $user->password),
        ]);

        return $user->fresh();
    }

    /**
     * What a signed-in member can leave behind on an account: a developer key, the extension's
     * key, an AI app connected with "Sign in with Listen", and a phone with the app.
     *
     * @return array{key: string, app: ApiKey}
     */
    private function payersWaysIn(User $user, string $name = 'payer'): array
    {
        $issued = ApiKey::issue($user, $name, [ApiScopes::HISTORY_READ, ApiScopes::USER_READ]);
        $user->issueApiKey();
        $app = ApiKey::forConnectedApp($user, 'An AI app', (string) Str::uuid(), ConnectedApps::SCOPES);
        $push = $name.'-push-token';
        AppDevice::query()->create(['user_id' => $user->id, 'platform' => 'android', 'token_hash' => AppDevice::hashOf($push), 'token' => $push, 'last_seen_at' => now()]);

        return ['key' => $issued['plain'], 'app' => $app];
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

    /** @return array{id: string, brand: string, last4: string, exp_month: int, exp_year: int} */
    private function packCard(string $id): array
    {
        return ['id' => $id, 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 8, 'exp_year' => 2030];
    }

    private function customerWithCard(string $customer, string $card): void
    {
        $this->stripe->answer('get', '/v1/customers/'.$customer, [
            'id' => $customer, 'object' => 'customer', 'default_source' => null,
            'invoice_settings' => ['default_payment_method' => $this->stripeCard($card, $customer)],
        ]);
    }

    private function customerWithoutCard(string $customer): void
    {
        $this->stripe->answer('get', '/v1/customers/'.$customer, [
            'id' => $customer, 'object' => 'customer', 'default_source' => null, 'invoice_settings' => ['default_payment_method' => null],
        ]);
    }

    private function checkoutPage(User $member): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($member)->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('billing.page'))
            ->assertOk();
    }

    private function offer(User $member): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($member)->withHeaders(['CF-IPCountry' => 'US'])
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->getJson($this->localizedRoute('billing.extra-credits'));
    }

    /** @param  list<string>  $ids */
    private function savedSessions(User $user, array $ids): void
    {
        foreach ($ids as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }
    }

    /** Google's callback answers with this identity, its email verified (the join tests' way). */
    private function fakeGoogle(string $email, string $id): void
    {
        $this->googleUser = (new SocialiteUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => true])->map([
            'id' => $id, 'name' => 'Mailbox Owner', 'nickname' => null, 'email' => $email, 'avatar' => null,
        ]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturnUsing(fn (): SocialiteUser => $this->googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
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

    /** This browser signs out without touching the account (a logout would change its remember token). */
    private function signOutHere(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
