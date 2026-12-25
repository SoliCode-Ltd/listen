<?php

namespace Tests\Feature\PayLinks;

use App\Console\Commands\SweepPayLinksCommand;
use App\Models\ApiKey;
use App\Models\PayLink;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Billing\ExtraCredits;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\StripePackGateway;
use App\Services\PlanAccessService;
use App\Support\Api\ApiScopes;
use App\Support\CreditPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\FakeStripePackGateway;
use Tests\TestCase;

/**
 * The files go up to live before the migrations are run by hand, and pay links stay switched off
 * until the owner says otherwise. So everything pay links touch that runs on live today works
 * exactly as before: without the pay_links table and the whatsapp_messages.pay_link_id column,
 * and with the table there but the switch off. Sign-in, sign-up, Google joins, the checkout,
 * extra credits, Stripe's webhook and the admin.
 *
 * The test sets nothing up through pay links' own code, so it runs on the code before them too:
 * there it shows the same Stripe calls and the same answers.
 */
class PayLinkNotMigratedTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_MIGRATED = 'not migrated, switch off';

    private const NOT_MIGRATED_SWITCH_ON = 'not migrated, switch on by mistake';

    private const SWITCH_OFF = 'migrated, switch off';

    private FakeStripeHttpClient $stripe;

    private FakeStripePackGateway $packs;

    private Plan $pro;

    /** Whether this test dropped the table or the column (the next test then starts from a fresh database). */
    private bool $dropped = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'services.stripe.webhook_secret' => '',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
        ]);
        $this->stripe = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->stripe);
        $this->packs = new FakeStripePackGateway;
        $this->app->instance(StripePackGateway::class, $this->packs);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Mockery::close();
        // On MySQL a dropped table outlives the test's transaction: the next test migrates afresh.
        if ($this->dropped) {
            RefreshDatabaseState::$migrated = false;
        }

        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return [
            self::NOT_MIGRATED => [self::NOT_MIGRATED],
            self::NOT_MIGRATED_SWITCH_ON => [self::NOT_MIGRATED_SWITCH_ON],
            self::SWITCH_OFF => [self::SWITCH_OFF],
        ];
    }

    #[DataProvider('modes')]
    public function test_signing_in_with_a_password_works_as_before(string $mode): void
    {
        $this->prepare($mode);
        $member = User::factory()->create(['email' => 'back@example.test', 'password' => bcrypt('password123')]);

        $this->postLocalizedRoute('login.submit', ['email' => 'back@example.test', 'password' => 'password123'])->assertRedirect();

        $this->assertAuthenticatedAs($member);
    }

    #[DataProvider('modes')]
    public function test_signing_up_with_and_without_a_chosen_plan_works_as_before(string $mode): void
    {
        $this->prepare($mode);

        $this->openSignUp('plan=pro&billing_cycle=yearly')->assertOk();
        $checkout = route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'yearly']);
        $this->assertSame($checkout, session('url.intended'));
        $this->signUp('picked@example.test')->assertRedirect($checkout);
        $this->assertAuthenticatedAs(User::query()->where('email', 'picked@example.test')->sole());

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->openSignUp('')->assertOk();
        $this->assertNull(session('url.intended'));
        $this->signUp('plain@example.test')->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs(User::query()->where('email', 'plain@example.test')->sole());
    }

    #[DataProvider('modes')]
    public function test_the_checkout_offers_the_saved_card_and_charges_it_as_before(string $mode): void
    {
        $this->prepare($mode);
        $member = $this->cardMember();
        $this->stripe->answer('get', '/v1/customers/cus_member', $this->customer());

        $this->checkout($member)
            ->assertSee('const hasDefaultPaymentMethod = true;', false)
            ->assertSee('•••• 4242', false);

        // A plan bought with no card typed: the saved card, as before. The fake Stripe stops at the
        // subscription itself; every call before it is the checkout's own.
        $this->stripe->answer('get', '/v1/subscriptions', ['object' => 'list', 'has_more' => false, 'url' => '/v1/subscriptions', 'data' => []]);
        $this->stripe->answer('get', '/v1/payment_methods/pm_saved', $this->card());
        $this->stripe->answer('post', '/v1/customers/cus_member', $this->customer());
        $before = count($this->stripe->requests);

        $response = $this->actingAs($member)->postJsonLocalizedRoute('billing.subscribe', ['plan' => 'pro', 'billing_cycle' => 'monthly']);

        $this->assertNotSame('For your safety, enter your card to pay this time.', $response->json('message'));
        // The checkout's own calls: a live subscription looked for, the saved card read, no second
        // subscription made, then Cashier's (the customer, the card made the default, the plan).
        $this->assertSame([
            'get /v1/subscriptions',
            'get /v1/customers/cus_member',
            'get /v1/subscriptions',
            'get /v1/customers/cus_member',
            'get /v1/customers/cus_member',
            'get /v1/payment_methods/pm_saved',
            'post /v1/customers/cus_member',
            'post /v1/subscriptions',
        ], array_slice($this->stripePaths(), $before, 8));
    }

    #[DataProvider('modes')]
    public function test_extra_credits_charge_the_saved_card_as_before(string $mode): void
    {
        $this->prepare($mode);
        SiteSetting::set(CreditPeriod::SWITCH_SETTING, now()->subMonths(2)->toDateTimeString(), 'billing');
        SiteSetting::set(ExtraCredits::ENABLED_SETTING, '1', 'billing');
        $member = $this->cardMember();
        $this->packs->card = ['id' => 'pm_saved', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 8, 'exp_year' => 2030];

        $this->actingAs($member)->withHeaders(['CF-IPCountry' => 'US'])->withoutMiddleware($this->localization())
            ->getJson($this->localizedRoute('billing.extra-credits'))
            ->assertOk()
            ->assertJsonPath('card.last4', '4242');
        $this->actingAs($member)->postJsonLocalizedRoute('billing.extra-credits.card', ['minutes' => 30])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertCount(1, $this->packs->charges);
        $this->assertSame('pm_saved', $this->packs->charges[0]['paymentMethodId']);
    }

    #[DataProvider('modes')]
    public function test_a_google_join_to_an_existing_account_works_as_before(string $mode): void
    {
        $this->prepare($mode);
        // Its email confirmed (one never confirmed is taken back at its first join: the next test).
        $member = User::factory()->create(['email' => 'member@gmail.com', 'remember_token' => 'members-token', 'email_verified_at' => now()->subDay()]);
        DB::table('sessions')->insert(['id' => 'member-phone', 'user_id' => $member->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        $google = (new SocialiteUser)->setRaw(['sub' => 'google-123', 'email' => 'member@gmail.com', 'email_verified' => true])->map([
            'id' => 'google-123', 'name' => 'Google Member', 'nickname' => null, 'email' => 'member@gmail.com', 'avatar' => null,
        ]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($google);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $member->refresh();
        $this->assertSame('google-123', $member->google_id);
        $this->assertNotNull($member->email_verified_at);
        $this->assertSame('members-token', (string) $member->remember_token);
        $this->assertTrue(DB::table('sessions')->where('id', 'member-phone')->exists());
    }

    #[DataProvider('modes')]
    public function test_the_first_google_join_of_a_never_confirmed_account_takes_it_back_in_every_mode(string $mode): void
    {
        $this->prepare($mode);
        $member = User::factory()->create(['email' => 'member@gmail.com', 'password' => Hash::make('someone elses 1'),
            'remember_token' => 'members-token', 'email_verified_at' => null]);
        DB::table('sessions')->insert(['id' => 'member-phone', 'user_id' => $member->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        $google = (new SocialiteUser)->setRaw(['sub' => 'google-123', 'email' => 'member@gmail.com', 'email_verified' => true])->map([
            'id' => 'google-123', 'name' => 'Google Member', 'nickname' => null, 'email' => 'member@gmail.com', 'avatar' => null,
        ]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($google);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->getLocalizedRoute('auth.social.callback')->assertRedirect();

        $this->assertAuthenticatedAs($member);
        $member->refresh();
        $this->assertSame('google-123', $member->google_id);
        $this->assertNotNull($member->email_verified_at);
        $this->assertFalse(Hash::check('someone elses 1', (string) $member->password));
        $this->assertNotSame('members-token', (string) $member->remember_token);
        $this->assertFalse(DB::table('sessions')->where('id', 'member-phone')->exists());
    }

    #[DataProvider('modes')]
    public function test_a_password_reset_works_as_before(string $mode): void
    {
        $this->prepare($mode);
        $member = User::factory()->create(['email' => 'reset@example.test', 'password' => Hash::make('old password 1'), 'remember_token' => 'members-token']);
        DB::table('sessions')->insert(['id' => 'member-phone', 'user_id' => $member->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        $key = ApiKey::issue($member, 'mine', [ApiScopes::HISTORY_READ]);

        $this->postLocalizedRoute('password.update', ['token' => Password::broker()->createToken($member), 'email' => 'reset@example.test',
            'password' => 'a new password 1', 'password_confirmation' => 'a new password 1'])->assertRedirect(route('login'));

        $member->refresh();
        $this->assertTrue(Hash::check('a new password 1', (string) $member->password));
        $this->assertNotSame('members-token', (string) $member->remember_token);
        $this->assertFalse(DB::table('sessions')->where('id', 'member-phone')->exists());
        $this->assertNotNull(ApiKey::findActiveByPlain($key['plain']), 'a member\'s own keys stay');
    }

    #[DataProvider('modes')]
    public function test_a_paid_invoice_for_a_members_subscription_is_handled_as_before(string $mode): void
    {
        $this->prepare($mode);
        $member = $this->cardMember();
        Subscription::query()->where('user_id', $member->id)->update(['billing_failed_notice_sent_at' => now()->subDay()]);
        if ($mode !== self::SWITCH_OFF && class_exists(PayLinkCheckout::class)) {
            // Not even asked before the table is there.
            $this->mock(PayLinkCheckout::class, fn ($mock) => $mock->shouldNotReceive('fromWebhook'));
        }

        $this->deliver('invoice.paid', $this->invoice())->assertOk()->assertSee('Webhook Handled');

        // handlePaymentRecovered found the member's plan and settled it.
        $this->assertNull(Subscription::query()->where('user_id', $member->id)->latest('id')->value('billing_failed_notice_sent_at'));
        $this->assertTrue(Cache::has('stripe_webhook_event_processed:evt_not_migrated'));
        if ($mode === self::SWITCH_OFF) {
            $this->assertSame(0, PayLink::query()->count());
        }
    }

    #[DataProvider('modes')]
    public function test_a_failed_invoice_payment_is_handled_as_before(string $mode): void
    {
        $this->prepare($mode);
        if ($mode !== self::SWITCH_OFF && class_exists(PayLinkCheckout::class)) {
            // Not even asked before the table is there.
            $this->mock(PayLinkCheckout::class, fn ($mock) => $mock->shouldNotReceive('fromWebhook'));
        }
        $failed = ['status' => 'open', 'amount_paid' => 0, 'customer' => 'cus_nobody', 'billing_reason' => 'subscription_create'] + $this->invoice();

        $this->deliver('invoice.payment_failed', $failed)->assertOk()->assertSee('Webhook Handled');

        $this->assertTrue(Cache::has('stripe_webhook_event_processed:evt_not_migrated'));
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_a_pay_link_step_that_throws_still_lets_the_event_be_handled(): void
    {
        if (! class_exists(PayLinkCheckout::class)) {
            $this->markTestSkipped('No pay links in this code.');
        }
        $this->seedPlans();
        $member = $this->cardMember();
        Subscription::query()->where('user_id', $member->id)->update(['billing_failed_notice_sent_at' => now()->subDay()]);
        $this->mock(PayLinkCheckout::class, fn ($mock) => $mock->shouldReceive('fromWebhook')->once()
            ->andThrow(new RuntimeException('The card of someone@example.com could not be read.')));
        Log::spy();

        $this->deliver('invoice.paid', $this->invoice())->assertOk()->assertSee('Webhook Handled');

        $this->assertNull(Subscription::query()->where('user_id', $member->id)->latest('id')->value('billing_failed_notice_sent_at'));
        $this->assertTrue(Cache::has('stripe_webhook_event_processed:evt_not_migrated'));
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Stripe webhook: the pay link step failed.'
            && $context === ['event_id' => 'evt_not_migrated', 'type' => 'invoice.paid', 'error' => 'RuntimeException'])->once();
    }

    #[DataProvider('modes')]
    public function test_the_minute_sweep_does_nothing_and_asks_stripe_nothing(string $mode): void
    {
        if (! class_exists(SweepPayLinksCommand::class)) {
            $this->markTestSkipped('No pay links in this code.');
        }
        $this->prepare($mode);
        $this->cardMember();

        // Scheduled every minute from the upload on, before the migration is run.
        $this->artisan('pay-links:sweep')->assertSuccessful();

        $this->assertSame([], $this->stripe->requests);
        if ($mode !== self::SWITCH_OFF) {
            $this->assertFalse(Schema::hasTable('pay_links'));
        }
    }

    #[DataProvider('modes')]
    public function test_the_admin_list_of_pay_links_waits_for_its_table(string $mode): void
    {
        $this->prepare($mode);
        $admin = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);

        $status = $this->actingAs($admin)->get('/admin/pay-links')->getStatusCode();
        if ($mode === self::SWITCH_OFF) {
            // Paid links still finish with the switch off: the team still sees them.
            $this->assertSame(200, $status);
            $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Pay links');
        } else {
            $this->assertContains($status, [403, 404]);
            $this->actingAs($admin)->get('/admin')->assertOk()->assertDontSee('Pay links');
        }
    }

    #[DataProvider('modes')]
    public function test_a_whatsapp_message_is_written_as_before(string $mode): void
    {
        $this->prepare($mode);

        $attributes = (new WhatsAppMessage)->fill(['direction' => WhatsAppMessage::OUT, 'body' => 'Hello', 'pay_link_id' => 7])->getAttributes();

        $this->assertSame('Hello', $attributes['body']);
        if ($mode === self::SWITCH_OFF) {
            $this->assertSame(7, $attributes['pay_link_id']);
        } else {
            $this->assertArrayNotHasKey('pay_link_id', $attributes, 'never a column the table lacks');
        }
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * The database and the switch as the mode says. "Not migrated" undoes the two migrations as
     * their own down() does, then forgets what this request already asked of the schema.
     */
    private function prepare(string $mode): void
    {
        if (in_array($mode, [self::NOT_MIGRATED, self::NOT_MIGRATED_SWITCH_ON], true)) {
            $this->dropped = true;
            foreach (['2026_12_28_090100_add_pay_link_to_whatsapp_messages.php', '2026_12_28_090000_create_pay_links_table.php'] as $file) {
                $path = database_path('migrations/'.$file);
                if (is_file($path)) {
                    (require $path)->down();
                }
            }
            // MySQL ends the test's transaction on a schema change: a new one keeps its rows out of the next test.
            if (DB::getDriverName() === 'mysql' && ! DB::getPdo()->inTransaction()) {
                DB::getPdo()->beginTransaction();
            }
            $this->assertFalse(Schema::hasTable('pay_links'));
            $this->assertFalse(Schema::hasColumn('whatsapp_messages', 'pay_link_id'));
        } elseif (! class_exists(PayLink::class)) {
            $this->markTestSkipped('No pay links in this code: nothing to switch off.');
        }
        Once::flush();

        config([
            'listen.pay_links.enabled' => $mode === self::NOT_MIGRATED_SWITCH_ON,
            'listen.live_actions' => true,
        ]);
        $this->seedPlans();
    }

    private function seedPlans(): void
    {
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        $this->pro = Plan::factory()->create([
            'slug' => 'pro', 'name' => 'Pro', 'price_cents' => 1000, 'is_active' => true, 'monthly_chars' => 500000, 'monthly_requests' => 0,
            'stripe_price_monthly' => 'price_pro_m', 'stripe_price_yearly' => 'price_pro_y',
        ]);
        Cache::put('stripe_price_meta:price_pro_m', ['amount_cents' => 1000, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addHours(12));
        Cache::put('stripe_price_meta:price_pro_y', ['amount_cents' => 9600, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addHours(12));
    }

    /** A member on Pro who pays by card: a Stripe customer with a saved card. */
    private function cardMember(): User
    {
        $member = User::factory()->create(['email' => 'card@example.test', 'stripe_id' => 'cus_member', 'subscription_status_checked_at' => now()]);
        app(PlanAccessService::class)->assignPlan($member, $this->pro, 'active', now()->addMonth(), now()->subDay());

        return $member->fresh();
    }

    /** @return array<string, mixed> */
    private function card(): array
    {
        return [
            'id' => 'pm_saved', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_member',
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 8, 'exp_year' => 2030, 'fingerprint' => 'fp_saved', 'funding' => 'credit', 'country' => 'US'],
        ];
    }

    /** @return array<string, mixed> */
    private function customer(): array
    {
        return ['id' => 'cus_member', 'object' => 'customer', 'email' => 'card@example.test', 'default_source' => null, 'invoice_settings' => ['default_payment_method' => $this->card()]];
    }

    /** @return array<string, mixed> */
    private function invoice(): array
    {
        return [
            'id' => 'in_member', 'object' => 'invoice', 'customer' => 'cus_member', 'status' => 'paid',
            'amount_due' => 1000, 'amount_paid' => 1000, 'currency' => 'usd', 'billing_reason' => 'subscription_cycle',
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_member']],
        ];
    }

    /** @param  array<string, mixed>  $object */
    private function deliver(string $type, array $object): TestResponse
    {
        return $this->postJson('/api/stripe/webhook', ['id' => 'evt_not_migrated', 'type' => $type, 'data' => ['object' => $object]]);
    }

    private function checkout(User $member): TestResponse
    {
        return $this->actingAs($member)->withoutMiddleware($this->localization())->get($this->localizedRoute('billing.page'))->assertOk();
    }

    private function openSignUp(string $query): TestResponse
    {
        return $this->withoutMiddleware($this->localization())->get($this->localizedRoute('register').($query !== '' ? '?'.$query : ''));
    }

    private function signUp(string $email): TestResponse
    {
        return $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member', 'email' => $email, 'password' => 'password123', 'password_confirmation' => 'password123',
        ]);
    }

    /**
     * Every Stripe request so far, as "method path".
     *
     * @return list<string>
     */
    private function stripePaths(): array
    {
        return array_map(fn (array $request): string => strtolower($request['method']).' '.$request['path'], $this->stripe->requests);
    }

    /** @return list<class-string> */
    private function localization(): array
    {
        return [LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class];
    }
}
