<?php

namespace Tests\Feature\PayLinks;

use App\Mail\NewsletterMail;
use App\Models\PayLink;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\PayLinks;
use App\Services\LocalizedPricingService;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * The pay link page end to end, over HTTP (App\Http\Controllers\PayLinkController with
 * App\Services\Billing\PayLinkCheckout behind it, Stripe faked): a visitor pays and is signed
 * in, an email that has an account is sent to sign in, the bank's check, and every way a
 * browser that did not pay, or a payer who comes back too late, is kept out of the account.
 */
class PayLinkFlowTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
        Mail::fake();
        // Routes have no locale prefix in tests (TestCase::localizedRoute).
        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);
        $this->visiting();
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    public function test_a_new_email_pays_and_is_signed_in(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeFirstPayPaid($link);
        $quote = $this->shownQuote($token);

        $this->step('email', ['email' => 'ali@example.com'], $token)->assertOk()->assertExactJson(['ok' => true, 'state' => 'new']);
        $this->assertSame([], $this->stripe->requests, 'The email step asks Stripe nothing.');
        $this->assertNull($link->fresh()->session_hash, 'Nor does it bind the link.');

        $response = $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'state' => 'success',
                'account' => ['email' => 'ali@example.com'],
                'plan' => ['name' => 'Pro', 'cycle' => 'monthly'],
                'can_change' => true,
                'signed_in' => true,
                'studio_url' => route('dashboard'),
                'csrf' => session()->token(),
            ])
            ->assertCookie('listen_demo_device');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $user = User::query()->where('email', 'ali@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('cus_pl', $user->stripe_id);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertSame('browser', $link->claimed_via);
        $this->assertNotNull($link->signed_in_at);
        $this->assertTrue(session()->has('pay_links.'.$link->id));

        // A reload shows the same, with Change: the payer is signed in as the account this payment made.
        $html = (string) $this->page($token)->assertOk()
            ->assertSee('<h1>'.e(__('pay_link.success_title')).'</h1>', false)
            ->assertSee('<bdi dir="ltr" id="pay-account-email">ali@example.com</bdi>', false)
            ->assertSee('<button class="pay-link-btn" type="button" id="pay-change-open" >', false)
            ->getContent();
        $this->assertStringNotContainsString('js.stripe.com', $html);
        $this->assertSame(1, User::query()->count());
    }

    public function test_three_d_secure_then_finish_signs_in(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeNeedsAction($link);
        $quote = $this->shownQuote($token);

        $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)
            ->assertStatus(402)
            ->assertExactJson(['ok' => false, 'requires_action' => true, 'client_secret' => 'pi_pl_secret_test']);
        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'ali@example.com')->count());

        // The bank's check is done: Stripe holds the paid subscription, and the page posts finish.
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'succeeded'));
        $this->stripeLive($link, amount: $this->expectedCents($link));

        $this->step('finish', [], $token)->assertOk()->assertJson(['ok' => true, 'state' => 'success', 'signed_in' => true, 'account' => ['email' => 'ali@example.com']]);
        $user = User::query()->where('email', 'ali@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
    }

    public function test_a_bank_check_left_open_is_offered_again_not_called_paid(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeNeedsAction($link);
        $quote = $this->shownQuote($token);
        $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)->assertStatus(402);

        // The bank's window was closed: Stripe still holds the attempt, its payment waiting for the bank.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl', 'price_pro_m', 'open', 'cus_pl', null, $this->expectedCents($link)),
        ], '/v1/subscriptions'));

        foreach ([1, 2] as $poll) {
            $this->step('finish', [], $token)
                ->assertStatus(402)
                ->assertExactJson(['ok' => false, 'requires_action' => true, 'client_secret' => 'pi_pl_secret_test', 'message' => __('pay_link.bank_not_done')]);
        }
        // Never "your payment went through", nothing let go, nothing counted, no account.
        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'ali@example.com')->count());
        $this->assertSame(0, (int) $link->fresh()->declines);
        $this->assertSame(PayLink::PAYING, $link->fresh()->status);
        foreach ($this->stripe->requests as $request) {
            $this->assertFalse(strtolower($request['method']) === 'delete' || str_ends_with($request['path'], '/void'), 'Nothing is cancelled while the bank may still say yes: '.$request['path']);
        }
        // A reload of the page offers the card again, with the email kept: never the success or pending state.
        $this->page($token)->assertOk()->assertSee('data-state="pay"', false)->assertSee('value="ali@example.com"', false);
    }

    public function test_a_declined_card_charges_nothing_keeps_the_email_and_three_lock_the_link(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeDeclined($link);
        $quote = $this->shownQuote($token);

        $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'state' => 'declined', 'decline' => 'no_funds', 'message' => __('ui.billing.decline_no_funds'), 'locked' => false]);
        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
        $this->assertSame(1, (int) $link->fresh()->declines);
        // The page, reloaded, still has the email: "Use another card" is all that is left to do.
        $this->page($token)->assertOk()->assertSee('data-state="pay"', false)->assertSee('value="ali@example.com"', false);

        // A link that had two declines already: the third stops it, and the page says so without the email.
        [$second, $secondToken] = $this->payLink(['declines' => 2]);
        $this->stripeDeclined($second, 'insufficient_funds', 'cus_2', 'sub_2', 'pi_2');
        $this->step('pay', $this->payBody(['email' => 'sam@example.com', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $secondToken)
            ->assertStatus(422)->assertJson(['state' => 'declined', 'locked' => true]);
        $this->assertSame(PayLink::LOCKED, $second->fresh()->status);
        $html = (string) $this->page($secondToken)->assertOk()->assertSee('<h1>'.e(__('pay_link.locked_title')).'</h1>', false)->getContent();
        $this->assertStringNotContainsString('sam@example.com', $html);
        $this->step('pay', $this->payBody(['email' => 'sam@example.com', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $secondToken)
            ->assertStatus(410)->assertJson(['state' => 'locked', 'message' => __('pay_link.locked_body')]);

        // A card tester at one address, whatever link it tries next: the address's declines stop it before Stripe.
        Cache::put('pay-link-declines-ip:'.hash('sha256', $this->visitorIp), 5, now()->addDay());
        [$third, $thirdToken] = $this->payLink();
        $before = count($this->stripe->requests);
        $this->step('pay', $this->payBody(['email' => 'kim@example.com', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $thirdToken)
            ->assertStatus(429)->assertExactJson(['ok' => false, 'message' => __('ui.auth.phone_too_many_requests')]);
        $this->assertCount($before, $this->stripe->requests);
        $this->assertSame(PayLink::OPEN, $third->fresh()->status);
    }

    public function test_an_email_with_an_account_signs_in_and_finds_the_plan_waiting(): void
    {
        $owner = User::factory()->create(['email' => 'Ali@Example.com']);
        [$link, $token] = $this->payLink();

        // Typed in another case: the account is still found (any database), and nothing is charged.
        $this->step('email', ['email' => 'ali@example.com'], $token)->assertOk()->assertExactJson(['ok' => true, 'state' => 'existing']);
        // Pressing Pay with it anyway (or a wallet giving it) is refused the same way, before Stripe.
        $quote = $this->shownQuote($token);
        $this->step('pay', $this->payBody(['email' => 'ali@example.com', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)
            ->assertStatus(409)->assertExactJson(['ok' => false, 'state' => 'existing']);

        $this->postLocalizedRoute('billing.pay-link.sign-in', ['email' => 'ali@example.com'], ['token' => $token])
            ->assertRedirect(route('login'))
            ->assertSessionHasInput('email', 'ali@example.com');
        $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly']), session('url.intended'));
        $this->assertNotNull($link->fresh()->handed_over_at);
        // The sign-in page has the email filled in.
        $this->getLocalizedRoute('login')->assertOk()->assertSee('value="ali@example.com"', false);

        // Nothing was made: no account, no customer, no subscription, no card.
        $this->assertSame(1, User::query()->count());
        $this->assertNothingMadeAtStripe();
        $this->assertNull($link->fresh()->session_hash);
        $this->assertSame($owner->id, User::query()->value('id'));

        // An email with no account is not handed over: back to the page, and no plan waits anywhere.
        session()->forget('url.intended');
        $this->postLocalizedRoute('billing.pay-link.sign-in', ['email' => 'nobody@example.com'], ['token' => $token])
            ->assertRedirect(route('billing.pay-link.show', ['token' => $token]));
        $this->assertNull(session('url.intended'));
    }

    public function test_finish_from_another_browser_is_refused(): void
    {
        [$link, $token, $user] = $this->claimedBySweep();

        // A browser that holds only the address: told the link was used, nothing of the account.
        $this->anotherBrowser();
        $this->step('finish', [], $token)->assertForbidden()->assertExactJson(['ok' => false, 'state' => 'used']);
        $this->assertGuest();
        $html = (string) $this->page($token)->assertOk()->assertSee(e(__('pay_link.used_title')), false)->getContent();
        $this->assertStringNotContainsString($user->email, $html);
        // Nor can it change the account's email.
        $this->step('email/change', ['email' => 'attacker@example.com'], $token)->assertForbidden()->assertJson(['state' => 'closed']);
        $this->assertSame('payer@example.com', $user->fresh()->email);

        // A browser with a value of its own for this link, not the payer's, is no better.
        $this->withSession(['pay_links' => [$link->id => Str::random(40)]]);
        $this->step('finish', [], $token)->assertForbidden()->assertExactJson(['ok' => false, 'state' => 'used']);
        $this->assertGuest();
        $this->assertNull($link->fresh()->signed_in_at);

        // The same while the link is still being paid: no secret, no state, from another browser.
        [$paying, $payingToken] = $this->payLink(['status' => PayLink::PAYING, 'email' => 'other@example.com', 'session_hash' => hash('sha256', 'someone-else'),
            'stripe_customer_id' => 'cus_9', 'stripe_subscription_id' => 'sub_9', 'touched_at' => now()]);
        $this->anotherBrowser();
        $this->step('finish', [], $payingToken)->assertForbidden()->assertExactJson(['ok' => false, 'state' => 'used']);
        $this->assertSame([], $this->stripe->requests, 'A browser that did not pay makes the server ask Stripe nothing.');
        $this->assertSame(PayLink::PAYING, $paying->fresh()->status);
    }

    public function test_the_email_can_be_changed_only_by_the_payer_before_it_is_confirmed(): void
    {
        [$link, $token, $user] = $this->claimedBySweep();
        $this->stripe->answer('post', '/v1/customers/cus_1', ['id' => 'cus_1', 'object' => 'customer', 'email' => 'fixed@example.com']);

        // The payer comes back and is signed in once (the page posts finish), with Change offered.
        $this->step('finish', [], $token)->assertOk()->assertJson(['state' => 'success', 'signed_in' => true, 'can_change' => true]);
        $this->assertAuthenticatedAs($user);
        // Someone else signed in to the same account elsewhere, kept in a saved session.
        DB::table('sessions')->insert(['id' => 'elsewhere', 'user_id' => $user->id, 'ip_address' => '10.0.0.9', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        $rememberToken = (string) $user->fresh()->remember_token;

        $this->step('email/change', ['email' => 'fixed@example.com'], $token)->assertOk()->assertJson([
            'ok' => true,
            'account' => ['email' => 'fixed@example.com'],
            'message' => __('pay_link.change_done', ['email' => "\u{2066}fixed@example.com\u{2069}"]),
        ]);
        $user->refresh();
        $this->assertSame('fixed@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('fixed@example.com', $this->stripe->last('post', '/v1/customers/cus_1')['email'] ?? null);
        // A new confirmation link goes to the new address, and none to the old (whose link dies: its hash was the old address's).
        $confirmation = fn (string $to) => fn (NewsletterMail $mail): bool => $mail->hasTo($to) && $mail->envelope()->subject === __('ui.verify_email.mail_subject', [], 'en');
        Mail::assertSent(NewsletterMail::class, $confirmation('fixed@example.com'));
        Mail::assertNotSent(NewsletterMail::class, $confirmation('payer@example.com'));
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($user));
        // Every other way into the account ended; this browser stays signed in.
        $this->assertFalse(DB::table('sessions')->where('id', 'elsewhere')->exists());
        $this->assertNotSame($rememberToken, (string) $user->remember_token);
        $this->assertSame(hash('sha256', (string) $user->password), $link->fresh()->password_check);
        $this->page($token)->assertOk()->assertSee('fixed@example.com', false);
        $this->assertAuthenticatedAs($user);

        // To an email that has an account: refused, nothing changed.
        User::factory()->create(['email' => 'taken@example.com']);
        $this->travel(1)->minutes();
        $this->step('email/change', ['email' => 'taken@example.com'], $token)->assertStatus(422)
            ->assertExactJson(['ok' => false, 'field' => 'email', 'message' => __('pay_link.change_taken')]);
        $this->assertSame('fixed@example.com', $user->fresh()->email);

        // Three changes at most: the fourth is closed.
        $this->step('email/change', ['email' => 'second@example.com'], $token)->assertOk();
        $this->step('email/change', ['email' => 'third@example.com'], $token)->assertOk();
        $this->travel(1)->minutes();
        $this->step('email/change', ['email' => 'fourth@example.com'], $token)->assertForbidden()->assertJson(['state' => 'closed']);
        $this->assertSame('third@example.com', $user->fresh()->email);
    }

    public function test_the_email_cannot_be_changed_once_confirmed_or_from_another_browser(): void
    {
        [$link, $token, $user] = $this->claimedBySweep();
        $this->step('finish', [], $token)->assertOk()->assertJson(['signed_in' => true]);
        $payer = session()->all();

        // The mailbox's owner confirms the address: from then on it is theirs, and Change is gone.
        $user->forceFill(['email_verified_at' => now()])->save();
        app('auth')->forgetGuards(); // the next request reads the account again, as a real one does
        $this->step('email/change', ['email' => 'mine@example.com'], $token)->assertForbidden()->assertJson(['state' => 'closed']);
        $this->assertMatchesRegularExpression('/id="pay-change-open"\s+hidden\b/', (string) $this->page($token)->assertOk()->getContent());
        $this->assertSame('payer@example.com', $user->fresh()->email);

        // Signed in as that account in another browser (a password, Google): no Change either.
        $user->forceFill(['email_verified_at' => null])->save();
        $this->anotherBrowser();
        $this->actingAs($user);
        $this->step('email/change', ['email' => 'mine@example.com'], $token)->assertForbidden();
        $this->assertSame('payer@example.com', $user->fresh()->email);

        // The payer's own browser (its value for the link kept), signed in as another account: no Change.
        $this->anotherBrowser();
        $this->withSession(['pay_links' => [$link->id => $payer['pay_links'][$link->id]]]);
        $this->actingAs(User::factory()->create());
        $this->step('email/change', ['email' => 'mine@example.com'], $token)->assertForbidden();
        $this->assertSame('payer@example.com', $user->fresh()->email);
    }

    public function test_the_steps_are_limited(): void
    {
        [, $token] = $this->payLink();

        // The email step: five a minute from one address, then the limit's own answer.
        for ($i = 1; $i <= 5; $i++) {
            $this->step('email', ['email' => "a{$i}@example.com"], $token)->assertOk();
        }
        $this->step('email', ['email' => 'a6@example.com'], $token)->assertStatus(429)->assertJson(['ok' => false]);

        // Pay: five a minute from one address (a stale quote: nothing reaches Stripe).
        for ($i = 1; $i <= 5; $i++) {
            $this->step('pay', $this->payBody(), $token)->assertStatus(409)->assertJson(['state' => 'price_changed']);
        }
        $this->step('pay', $this->payBody(), $token)->assertStatus(429);

        // A card tester who changes address, or sends a new forwarding header with each try, is
        // still stopped by the link's own limit: ten Pay presses an hour on one link.
        [, $other] = $this->payLink();
        for ($i = 1; $i <= 10; $i++) {
            $this->fromAddress("10.1.0.{$i}", ['CF-Connecting-IP' => "203.0.113.{$i}", 'X-Forwarded-For' => "198.51.100.{$i}"])
                ->step('pay', $this->payBody(), $other)->assertStatus(409);
        }
        $this->fromAddress('10.1.0.99')->step('pay', $this->payBody(), $other)->assertStatus(429);

        // A forwarding header never gives one address a fresh allowance: the limit is on the address the request came from.
        [, $third] = $this->payLink();
        for ($i = 1; $i <= 5; $i++) {
            $this->fromAddress('10.2.0.1', ['CF-Connecting-IP' => "203.0.113.{$i}", 'X-Forwarded-For' => "198.51.100.{$i}"])
                ->step('email', ['email' => "b{$i}@example.com"], $third)->assertOk();
        }
        $this->fromAddress('10.2.0.1', ['CF-Connecting-IP' => '203.0.113.200'])->step('email', ['email' => 'b6@example.com'], $third)->assertStatus(429);
        $this->assertNothingMadeAtStripe();
    }

    public function test_a_changed_price_charges_nothing_and_shows_the_new_one(): void
    {
        [$link, $token] = $this->payLink();
        // The page as it was opened: its price, and the fingerprint Pay must send back.
        $shown = $this->shownQuote($token);
        $this->assertSame(40, strlen($shown['fingerprint']));

        // The offer ends while the page is open.
        $this->pro->forceFill(['discount_percentage' => 0, 'stripe_coupon_id' => null])->save();
        Cache::flush();
        $this->warmPrices();

        $response = $this->step('pay', $this->payBody(['quote' => $shown['fingerprint'], 'amount' => $shown['base_usd_cents']]), $token)
            ->assertStatus(409)->assertJson(['ok' => false, 'state' => 'price_changed']);
        $quote = $response->json('quote');
        $today = app(PayLinks::class)->quote('pro', 'monthly', app(LocalizedPricingService::class)->resolveCountryContext(), 'en');
        $this->assertNotSame($shown['fingerprint'], $quote['fingerprint']);
        $this->assertSame($today['fingerprint'], $quote['fingerprint']);
        $this->assertSame($today['base_usd_cents'], $quote['base_usd_cents']);
        $this->assertGreaterThan($shown['base_usd_cents'], $quote['base_usd_cents']);
        $this->assertSame($quote['base_usd_cents'], $quote['wallet_cents']);
        $this->assertNull($quote['offer']);
        $this->assertStringContainsString($quote['amount_formatted'], (string) $response->json('message'));
        $this->assertArrayNotHasKey('price_id', $quote);
        $this->assertArrayNotHasKey('coupon_id', $quote);

        // Nothing charged, nothing made, the link not even bound to this browser.
        $this->assertNothingMadeAtStripe();
        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(PayLink::OPEN, $link->fresh()->status);
        $this->assertNull($link->fresh()->session_hash);
        $this->assertSame(0, (int) $link->fresh()->attempts);

        // The amount alone changed (a page edited by hand): refused the same way.
        $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => 1]), $token)
            ->assertStatus(409)->assertJson(['state' => 'price_changed']);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_an_account_made_by_the_backstop_signs_in_the_payer_who_comes_back(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeNeedsAction($link);
        $quote = $this->shownQuote($token);
        $this->step('pay', $this->payBody(['quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']]), $token)->assertStatus(402);

        // The bank said yes, but the tab was closed before the page could post finish.
        $amount = $this->expectedCents($link);
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'succeeded'));
        $this->stripeLive($link, amount: $amount);

        // Stripe's webhook, once the paying browser has been quiet for the grace: the account is made, nobody signed in.
        $this->travel(PayLinkCheckout::GRACE_MINUTES + 1)->minutes();
        config(['services.stripe.webhook_secret' => '']);
        $this->postJson('/api/stripe/webhook', [
            'id' => 'evt_pl_paid',
            'type' => 'invoice.paid',
            'data' => ['object' => $this->stripeInvoice('in_sub_pl', 'sub_pl', 'paid', 'pi_pl', 'cus_pl', $amount)],
        ])->assertOk();
        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertSame('webhook', $link->claimed_via);
        $this->assertNull($link->signed_in_at);
        $user = User::query()->where('email', 'ali@example.com')->firstOrFail();
        $this->assertGuest();

        // The payer's browser comes back: the page shows the account and posts finish once, which signs in.
        $this->page($token)->assertOk()->assertSee('data-state="success"', false)->assertSee('"needsSignIn":true', false);
        $this->assertGuest();
        $this->step('finish', [], $token)->assertOk()->assertJson(['ok' => true, 'state' => 'success', 'signed_in' => true, 'account' => ['email' => 'ali@example.com']]);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($link->fresh()->signed_in_at);
    }

    public function test_the_egypt_line_keeps_the_payment_method_through_sign_up(): void
    {
        foreach (['instapay', 'vodafone_cash'] as $method) {
            $this->anotherBrowser();
            // As the pay page's Egypt line links it (localizedRoute keeps only the path).
            $this->get($this->localizedRoute('register').'?'.http_build_query(['plan' => 'pro', 'billing_cycle' => 'monthly', 'payment_method' => $method]))->assertOk();
            $intended = (string) session('url.intended');
            $this->assertStringStartsWith(route('billing.page'), $intended);
            $this->assertSame(['billing_cycle' => 'monthly', 'payment_method' => $method, 'plan' => 'pro'], $this->queryOf($intended));
        }

        // Only those two: anything else in the address is not carried into the checkout.
        $this->anotherBrowser();
        $this->get($this->localizedRoute('register').'?'.http_build_query(['plan' => 'pro', 'billing_cycle' => 'monthly', 'payment_method' => 'card_on_file']))->assertOk();
        $this->assertSame(['billing_cycle' => 'monthly', 'plan' => 'pro'], $this->queryOf((string) session('url.intended')));
    }

    /** An address's query, sorted by name: what it carries, whatever order it is written in. @return array<string, mixed> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        ksort($query);

        return $query;
    }

    public function test_the_payers_session_signs_in_once_and_only_soon(): void
    {
        // A password reset by whoever holds the mailbox, in their own browser.
        [$link, $token, $user] = $this->claimedBySweep();
        $payer = session()->all();
        $this->anotherBrowser();
        $this->postLocalizedRoute('password.update', ['token' => Password::broker()->createToken($user), 'email' => $user->email,
            'password' => 'a new password 1', 'password_confirmation' => 'a new password 1'])->assertRedirect(route('login'));
        $this->assertUsedForThePayer($link, $token, $payer, $user);

        // Google (or Apple) joined to the account.
        [$link, $token, $user] = $this->claimedBySweep('payer2@example.com');
        $payer = session()->all();
        $user->forceFill(['google_id' => 'g-123'])->save();
        $this->assertUsedForThePayer($link, $token, $payer, $user);

        // The confirmation link opened, in any browser.
        [$link, $token, $user] = $this->claimedBySweep('payer3@example.com');
        $payer = session()->all();
        $this->anotherBrowser();
        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ])->get(app(EmailVerificationMailer::class)->verificationUrl($user));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertUsedForThePayer($link, $token, $payer, $user);

        // More than an hour after the account was made.
        [$link, $token, $user] = $this->claimedBySweep('payer4@example.com');
        $payer = session()->all();
        $this->travel(61)->minutes();
        $this->assertUsedForThePayer($link, $token, $payer, $user);
        $this->travelBack();

        // Once only: signed in, then the session as it was before that sign-in (its old cookie) tries again.
        [$link, $token, $user] = $this->claimedBySweep('payer5@example.com');
        $before = session()->all();
        $this->step('finish', [], $token)->assertOk()->assertJson(['state' => 'success', 'signed_in' => true]);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($link->fresh()->signed_in_at);
        $this->assertUsedForThePayer($link, $token, $before, $user);
    }

    /** The payer's browser, holding its value for the link, is refused: not signed in, shown no email. */
    private function assertUsedForThePayer(PayLink $link, string $token, array $payerSession, User $user): void
    {
        $this->anotherBrowser();
        $this->withSession($payerSession);
        $this->assertTrue(session()->has('pay_links.'.$link->id), 'The payer\'s value is still in the session: the answer is about the account, not a lost session.');

        $this->step('finish', [], $token)->assertForbidden()->assertExactJson(['ok' => false, 'state' => 'used']);
        $this->assertGuest();
        $html = (string) $this->page($token)->assertOk()->assertSee(e(__('pay_link.used_title')), false)->getContent();
        $this->assertStringNotContainsString((string) $user->fresh()->email, $html);
        $this->assertStringNotContainsString('var cfg', $html);
    }

    /**
     * A link whose account the sweep made after the paying browser went quiet: the plan is
     * on, the account as finish() left it, and this browser is the one that paid.
     *
     * @return array{0: PayLink, 1: string, 2: User}
     */
    private function claimedBySweep(string $email = 'payer@example.com'): array
    {
        $this->anotherBrowser();
        $user = User::factory()->create([
            'email' => $email,
            'email_verified_at' => null,
            'password' => Hash::make(Str::password(32)),
            'stripe_id' => 'cus_1',
        ]);
        Subscription::query()->where('user_id', $user->id)->delete();
        Subscription::create([
            'user_id' => $user->id, 'plan_id' => $this->pro->id, 'status' => 'active',
            'current_period_start' => now()->subMinute(), 'current_period_end' => now()->addMonth(),
        ]);
        $nonce = Str::random(40);
        [$link, $token] = $this->payLink([
            'status' => PayLink::CLAIMED, 'email' => $email, 'session_hash' => hash('sha256', $nonce), 'bound_at' => now(),
            'stripe_customer_id' => 'cus_1', 'stripe_subscription_id' => 'sub_1', 'stripe_payment_method_id' => 'pm_card_x',
            'amount_cents' => 700, 'currency' => 'USD', 'attempts' => 1, 'user_id' => $user->id, 'created_account' => true,
            'password_check' => hash('sha256', (string) $user->password), 'claimed_via' => 'sweep',
            'touched_at' => now()->subMinutes(6), 'paid_at' => now()->subMinutes(6), 'claimed_at' => now(),
        ]);
        $this->withSession(['pay_links' => [$link->id => $nonce]]);

        return [$link, $token, $user];
    }

    /** Another browser: no session, nobody signed in (at the same address unless told otherwise). */
    private function anotherBrowser(): void
    {
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->visiting();
    }

    /** The visitor the fixtures price for: a public address in a known country, as Cloudflare says it. */
    private function visiting(): void
    {
        $this->flushHeaders();
        $this->serverVariables = ['REMOTE_ADDR' => $this->visitorIp];
        $this->withHeaders(['CF-IPCountry' => 'US']);
    }

    /** Requests from this address (and with these headers) until told otherwise. */
    private function fromAddress(string $ip, array $headers = []): static
    {
        $this->serverVariables = ['REMOTE_ADDR' => $ip];
        $this->flushHeaders();

        return $this->withHeaders(['CF-IPCountry' => 'US'] + $headers);
    }

    /** A POST to one of the link's steps, as the page's script sends it. */
    private function step(string $step, array $body, string $token): TestResponse
    {
        return $this->postJson('/pay/'.$token.'/'.$step, $body);
    }

    private function page(string $token): TestResponse
    {
        return $this->getLocalizedRoute('billing.pay-link.show', ['token' => $token]);
    }

    /** @return array<string, mixed> */
    private function payBody(array $overrides = []): array
    {
        return array_merge(['email' => 'ali@example.com', 'payment_method' => 'pm_card_x', 'quote' => str_repeat('a', 40), 'amount' => 700], $overrides);
    }

    /** The price the page shows for this link today, with the fingerprint Pay sends back. @return array<string, mixed> */
    private function shownQuote(string $token): array
    {
        return $this->scriptConfig((string) $this->page($token)->assertOk()->getContent())['quote'];
    }

    /** @return array<string, mixed> the page script's settings (pay-link/script) */
    private function scriptConfig(string $html): array
    {
        $this->assertSame(1, preg_match('/var cfg = (\{.*?\});\n/', $html, $match), 'No page script.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** Nothing was created at Stripe: no write, and no customer, subscription or card read. */
    private function assertNothingMadeAtStripe(): void
    {
        foreach ($this->stripe->requests as $request) {
            $this->assertNotSame('post', strtolower($request['method']), 'A write to Stripe: '.$request['path']);
            $this->assertDoesNotMatchRegularExpression('#^/v1/(customers|subscriptions|payment_methods|payment_intents)#', $request['path']);
        }
    }
}
