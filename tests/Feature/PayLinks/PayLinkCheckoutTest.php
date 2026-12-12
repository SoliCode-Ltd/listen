<?php

namespace Tests\Feature\PayLinks;

use App\Http\Middleware\CaptureAdClickId;
use App\Mail\NewsletterMail;
use App\Models\AdsPurchase;
use App\Models\ChatGptAdsEvent;
use App\Models\PayLink;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SavedPaymentMethod;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Auth\MemberSignUp;
use App\Services\Billing\ChatGptAdsConversions;
use App\Services\Billing\PayLinkCheckout;
use App\Services\DemoHistoryImporter;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * A "Pay now" link's payment and the account it makes (PayLinkCheckout), against a fake Stripe.
 * Each test plays the attack or the failure it guards against, not only the happy path: the
 * account is made only once Stripe says the money was taken, nothing paid is ever cancelled or
 * handed to another browser, an email that has an account is never charged, and a payment no
 * account can hold waits for the team's refund instead of landing on someone else.
 */
class PayLinkCheckoutTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
        // A browser waiting on a lock sleeps on the test's clock: never on the machine's.
        Sleep::fake(syncWithCarbon: true);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    public function test_paying_makes_the_account_only_once_stripe_says_active(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);
        $this->assertSame(0, User::query()->count());

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $this->assertSame('claimed', $result['status']);
        $this->assertTrue($result['created']);
        $user = User::query()->sole();
        $this->assertSame('ali@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('cus_pl', $user->stripe_id);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);

        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertTrue($link->created_account);
        $this->assertSame('browser', $link->claimed_via);
        $this->assertSame($user->id, (int) $link->user_id);
        $this->assertSame(hash('sha256', (string) $user->password), $link->password_check);
        $this->assertNotNull($link->paid_at);
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($user));
        $this->assertSame([], $this->stripe->missed, 'every Stripe call was one the scenario expects');
    }

    public function test_the_subscription_is_made_as_the_checkout_makes_it(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);

        $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $sub = $this->stripe->last('post', '/v1/subscriptions');
        $this->assertSame('cus_pl', $sub['customer']);
        $this->assertSame('price_pro_m', $sub['items'][0]['price']);
        $this->assertSame('classic', $sub['billing_mode']['type']);
        $this->assertSame('default_incomplete', $sub['payment_behavior']);
        $this->assertSame('create_prorations', $sub['proration_behavior']);
        $this->assertSame('true', $sub['off_session']);
        $this->assertSame('latest_invoice.payments', $sub['expand'][0]);
        $this->assertSame('listen_pro_discount_30_forever', $sub['discounts'][0]['coupon']);
        $this->assertSame('pay_link', $sub['metadata']['listen_purpose']);
        $this->assertSame((string) $link->id, $sub['metadata']['listen_pay_link_id']);

        // The idempotency key carries the host's short hash: ids copied to another server never repeat live's (E14).
        $host = substr(sha1((string) parse_url((string) config('app.url'), PHP_URL_HOST)), 0, 8);
        $this->assertSame('listen-'.$host.'-pay-link-'.$link->id.'-sub-1', $this->stripe->lastHeaders('post', '/v1/subscriptions')['Idempotency-Key'] ?? null);
        $this->assertSame('listen-'.$host.'-pay-link-'.$link->id.'-customer-1', $this->stripe->lastHeaders('post', '/v1/customers')['Idempotency-Key'] ?? null);

        $customer = $this->stripe->last('post', '/v1/customers');
        $this->assertSame('pm_card_x', $customer['payment_method']);
        $this->assertSame('pm_card_x', $customer['invoice_settings']['default_payment_method']);
        $this->assertSame((string) $link->id, $customer['metadata']['listen_pay_link_id']);
        $this->assertSame('ali@example.com', $customer['email']);

        // A yearly link takes no offer.
        [$yearly] = $this->payLink(['billing_cycle' => 'yearly']);
        $this->stripeFirstPayPaid($yearly, 'cus_y', 'sub_y', 'pi_y');
        $this->checkout()->pay($yearly, $request, $this->payInput($yearly, $request, ['email' => 'sara@example.com']), $this->browser('y'));
        $sub = $this->stripe->last('post', '/v1/subscriptions');
        $this->assertSame('price_pro_y', $sub['items'][0]['price']);
        $this->assertArrayNotHasKey('discounts', $sub);
    }

    public function test_one_customer_per_link_across_attempts(): void
    {
        // The first attempt was declined and left its customer and its unpaid subscription.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'first@example.com', 'session_hash' => $this->browser(),
            'bound_at' => now()->subMinutes(3), 'touched_at' => now()->subMinutes(3), 'attempts' => 1, 'declines' => 1,
            'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_old', 'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $request = $this->visitor();
        $this->stripeRetryPaid($link);

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['payment_method' => 'pm2']), $this->browser());

        $this->assertSame('claimed', $result['status']);
        $this->assertSame(0, $this->stripe->count('post', '/v1/customers'), 'never a second customer for the link');
        $this->assertTrue($this->stripe->sent('post', '/v1/customers/cus_pl'));
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm2/attach'));

        // The earlier attempt was let go (void first, then cancelled, its card detached) before the
        // customer took the new email.
        $paths = $this->stripe->paths();
        $void = array_search('post /v1/invoices/in_sub_old/void', $paths, true);
        $cancel = array_search('delete /v1/subscriptions/sub_old', $paths, true);
        $detach = array_search('post /v1/payment_methods/pm_card_x/detach', $paths, true);
        $update = array_search('post /v1/customers/cus_pl', $paths, true);
        $this->assertIsInt($void);
        $this->assertTrue($void < $cancel && $cancel < $update && $detach < $update, implode("\n", $paths));
        $this->assertSame('ali@example.com', $this->firstCustomerUpdate()['email'] ?? null);

        $user = User::query()->sole();
        $this->assertSame('ali@example.com', $user->email);
        $this->assertSame('cus_pl', $user->stripe_id);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
        $this->assertSame(2, (int) $link->fresh()->attempts);
        $this->assertStringEndsWith('-sub-2', $this->stripe->lastHeaders('post', '/v1/subscriptions')['Idempotency-Key'] ?? '');
        $this->assertSame([], $this->stripe->missed);
    }

    public function test_a_declined_card_charges_nothing_and_three_declines_lock_the_link(): void
    {
        // A decline: the attempt is let go, void first, then cancelled (the re-read still says
        // incomplete), and its card goes.
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeDeclined($link);

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $this->assertSame('declined', $result['status']);
        $this->assertSame('no_funds', $result['decline']);
        $paths = $this->stripe->paths();
        $this->assertLessThan(array_search('delete /v1/subscriptions/sub_pl', $paths, true), array_search('post /v1/invoices/in_sub_pl/void', $paths, true));
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $link->refresh();
        $this->assertSame(1, (int) $link->declines);
        $this->assertSame(PayLink::PAYING, $link->status);
        $this->assertNull($link->stripe_subscription_id);
        $this->assertSame(0, User::query()->count());

        // The void refused (Stripe down): still a decline, counted on the link and the address, and
        // the subscription id kept for the sweep to let go later.
        [$second] = $this->payLink();
        $this->stripeDeclined($second, 'insufficient_funds', 'cus_2', 'sub_2', 'pi_2');
        $this->stripe->answer('post', '/v1/invoices/in_sub_2/void', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);
        $this->stripe->answer('get', '/v1/invoices/in_sub_2', ['id' => 'in_sub_2', 'object' => 'invoice', 'status' => 'open']);

        $result = $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b'));

        $this->assertSame('declined', $result['status']);
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_2'));
        $second->refresh();
        $this->assertSame(1, (int) $second->declines);
        $this->assertSame('sub_2', $second->stripe_subscription_id);
        $this->assertSame(2, (int) Cache::get('pay-link-declines-ip:'.hash('sha256', $this->visitorIp)));

        // Three declines on one link lock it, and its cards go.
        [$third] = $this->payLink();
        $this->stripeDeclined($third, 'insufficient_funds', 'cus_3', 'sub_3a', 'pi_3a');
        $input = $this->payInput($third, $request, ['email' => 'third@example.com']);
        $this->assertSame('declined', $this->checkout()->pay($third, $request, $input, $this->browser('c'))['status']);
        $this->pressDeclinedAgain($third->fresh(), 'cus_3', 'sub_3b', 'pi_3b', ['sub_3a']);
        $this->assertSame('declined', $this->checkout()->pay($third->fresh(), $request, $input, $this->browser('c'))['status']);
        $this->pressDeclinedAgain($third->fresh(), 'cus_3', 'sub_3c', 'pi_3c', ['sub_3a', 'sub_3b']);
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', 'cus_3')], '/v1/payment_methods'));
        $result = $this->checkout()->pay($third->fresh(), $request, $input, $this->browser('c'));

        $this->assertSame('declined', $result['status']);
        $this->assertTrue($result['locked']);
        $third->refresh();
        $this->assertSame(PayLink::LOCKED, $third->status);
        $this->assertSame('declines', $third->reason);
        $this->assertSame(3, (int) $third->declines);
        $this->assertSame(['status' => 'locked'], $this->checkout()->pay($third, $request, $input, $this->browser('c')));

        // That address has now had five declines today, across links: a sixth press is refused
        // before Stripe is asked anything.
        [$fourth] = $this->payLink();
        $asked = count($this->stripe->requests);
        $result = $this->checkout()->pay($fourth, $request, $this->payInput($fourth, $request, ['email' => 'fourth@example.com']), $this->browser('d'));
        $this->assertSame('too_many', $result['status']);
        $this->assertCount($asked, $this->stripe->requests);
        $this->assertSame(PayLink::OPEN, $fourth->fresh()->status);
        $this->assertSame(0, User::query()->count());
    }

    public function test_three_d_secure_hands_the_browser_the_secret_then_finishes(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $this->assertSame(['status' => 'requires_action', 'client_secret' => 'pi_pl_secret_test'], $result);
        $this->assertSame(0, User::query()->count());
        $this->assertSame(PayLink::PAYING, $link->fresh()->status);

        // The bank said yes: the page's finish makes the account.
        $this->stripeLive($link);
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId(User::query()->sole()->id)?->slug);

        // The bank said no: the intent is back at requires_payment_method, and the subscription is
        // let go inside finish(), the decline counted.
        [$second] = $this->payLink();
        $this->stripeNeedsAction($second, 'cus_2', 'sub_2', 'pi_2');
        $this->assertSame('requires_action', $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b'))['status']);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_2', 'incomplete', $second->id, 'pi_2', 'price_pro_m', 'open', 'cus_2')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_2', $this->stripeIntent('pi_2', 'requires_payment_method', 'card_declined'));
        $this->stripeRetire($second, 'sub_2', 'pi_2', 'cus_2');

        $result = $this->checkout()->finishFromBrowser($second, $this->browser('b'), $this->visitorIp);

        $this->assertSame('declined', $result['status']);
        $this->assertTrue($this->stripe->sent('post', '/v1/invoices/in_sub_2/void'));
        $this->assertTrue($this->stripe->sent('delete', '/v1/subscriptions/sub_2'));
        $this->assertSame(1, (int) $second->fresh()->declines);
        $this->assertNull($second->fresh()->stripe_subscription_id);
        $this->assertSame(1, User::query()->count());
    }

    public function test_the_price_shown_is_the_price_charged(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();

        // The page showed an older price: nothing is made at Stripe, and the new price is sent back.
        foreach ([['quote' => str_repeat('a', 40)], ['amount' => 1000]] as $stale) {
            $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request, $stale), $this->browser());
            $this->assertSame('price_changed', $result['status']);
            $this->assertSame($this->quoteFor($link, $request)['fingerprint'], $result['quote']['fingerprint']);
        }
        $this->assertSame([], $this->stripe->requests, 'not even a read: the price is cached as the checkout caches it');
        $this->assertSame(PayLink::OPEN, $link->fresh()->status);

        // Stripe's invoice disagrees with the database by 50 cents: the attempt is let go before
        // anything is confirmed.
        Log::spy();
        $this->stripeFirstPay($link, 'succeeded', 'cus_pl', 'sub_pl', 'pi_pl', $this->expectedCents($link) + 50);
        $this->stripeRetire($link, 'sub_pl', 'pi_pl');

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $this->assertSame(['status' => 'price_unconfirmed'], $result);
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_intents/pi_pl/confirm'), 'nothing was charged');
        $paths = $this->stripe->paths();
        $this->assertLessThan(array_search('delete /v1/subscriptions/sub_pl', $paths, true), array_search('post /v1/invoices/in_sub_pl/void', $paths, true));
        $this->assertNull($link->fresh()->stripe_subscription_id);
        $this->assertSame(0, User::query()->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link price did not match Stripe\'s invoice.'
            && $context['pay_link'] === $link->id && (int) $context['amount_due'] === $this->expectedCents($link) + 50)->once();
    }

    public function test_an_email_that_has_an_account_is_never_charged(): void
    {
        User::factory()->create(['email' => 'Ali@Example.com']);
        [$link] = $this->payLink();
        $request = $this->visitor();

        $this->assertSame(['status' => 'existing'], $this->checkout()->checkEmail($link, 'ali@example.com'));
        $this->assertSame(['status' => 'existing'], $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['email' => 'ali@example.com']), $this->browser()));
        $this->assertSame(['status' => 'existing'], $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['email' => ' ALI@example.COM ']), $this->browser()));

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(PayLink::OPEN, $link->fresh()->status);
        $this->assertNull($link->fresh()->email);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(['status' => 'new'], $this->checkout()->checkEmail($link, 'someone.else@example.com'));
    }

    public function test_another_browser_cannot_pay_while_one_is_paying(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser('a'))['status']);
        $asked = count($this->stripe->requests);

        $other = $this->visitor('198.51.100.20');
        $inputB = $this->payInput($link, $other, ['email' => 'b@example.com', 'payment_method' => 'pm_b']);
        $this->assertSame(['status' => 'busy'], $this->checkout()->pay($link, $other, $inputB, $this->browser('b')));
        $this->assertCount($asked, $this->stripe->requests, 'the other browser reaches nothing at Stripe');

        // A is still at its bank check 29 minutes later, and polls: that holds the link again.
        $this->travel(29)->minutes();
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));
        $this->assertSame('requires_action', $this->checkout()->finishFromBrowser($link, $this->browser('a'), $this->visitorIp)['status']);

        // 31 minutes after A took the link, but 2 after its last request: B still waits.
        $this->travel(2)->minutes();
        $this->assertSame(['status' => 'busy'], $this->checkout()->pay($link->fresh(), $other, $inputB, $this->browser('b')));

        // After 31 quiet minutes B takes over: A's unpaid attempt goes first (void, then cancel),
        // every card on the customer is detached, and only then does the customer take B's email.
        $this->travel(31)->minutes();
        $this->stripeRetire($link, 'sub_pl', 'pi_pl');
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', 'cus_pl'), $this->stripeCard('pm_other', 'cus_pl')], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_other/detach', $this->stripeCard('pm_other'));
        $this->stripe->answer('get', '/v1/payment_methods/pm_b', $this->stripeCard('pm_b'));
        $this->stripe->answer('post', '/v1/customers/cus_pl', ['id' => 'cus_pl', 'object' => 'customer']);
        $this->stripe->answer('post', '/v1/payment_methods/pm_b/attach', $this->stripeCard('pm_b', 'cus_pl'));
        $this->stripe->answer('post', '/v1/subscriptions', $this->stripeSub('sub_b', 'incomplete', $link->id, 'pi_b'));
        $this->stripe->queue('get', '/v1/payment_intents/pi_b', $this->stripeIntent('pi_b', 'requires_confirmation', null, 'pm_b'));
        $this->stripe->answer('post', '/v1/payment_intents/pi_b/confirm', $this->stripeIntent('pi_b', 'requires_action', null, 'pm_b'));
        $before = count($this->stripe->requests);

        $result = $this->checkout()->pay($link->fresh(), $other, $inputB, $this->browser('b'));

        $this->assertSame('requires_action', $result['status']);
        $paths = array_slice($this->stripe->paths(), $before);
        $at = fn (string $call): int|false => array_search($call, $paths, true);
        $this->assertTrue($at('post /v1/invoices/in_sub_pl/void') < $at('delete /v1/subscriptions/sub_pl'), implode("\n", $paths));
        $this->assertTrue($at('delete /v1/subscriptions/sub_pl') < $at('get /v1/payment_methods'));
        $this->assertTrue($at('post /v1/payment_methods/pm_other/detach') < $at('post /v1/customers/cus_pl'));
        $this->assertSame('b@example.com', $this->firstCustomerUpdate($before)['email']);
        $link->refresh();
        $this->assertSame($this->browser('b'), $link->session_hash);
        $this->assertSame('b@example.com', $link->email);
        $this->assertSame('sub_b', $link->stripe_subscription_id);
        $this->assertSame([], $this->stripe->missed);
    }

    public function test_a_payment_whose_email_was_taken_meanwhile_is_left_for_the_team(): void
    {
        Log::spy();
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        // While the payer is at their bank, someone signs up with the same address.
        $other = User::factory()->create(['email' => 'ali@example.com']);
        $this->stripeLive($link);

        $result = $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp);

        $this->assertSame(['status' => 'unclaimed'], $result);
        $link->refresh();
        $this->assertSame(PayLink::UNCLAIMED, $link->status);
        $this->assertSame('email_taken', $link->reason);
        $this->assertNull($link->user_id);
        $this->assertSame(1, User::query()->count());
        $this->assertNull($other->fresh()->stripe_id, 'the payment is never attached to the account that holds the address');
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link paid but no account could be made.'
            && $context === ['pay_link' => $link->id, 'reason' => 'email_taken'])->once();

        // Final: a later finish asks Stripe nothing and changes nothing.
        $asked = count($this->stripe->requests);
        $this->assertSame(['status' => 'unclaimed'], $this->checkout()->finish($link, 'sweep'));
        $this->assertCount($asked, $this->stripe->requests);
    }

    public function test_finish_repeats_what_the_webhooks_drop(): void
    {
        Http::fake(['bzr.openai.com/*' => Http::response(['ok' => true])]);
        SiteSetting::set(ChatGptAdsConversions::ENABLED, '1', ChatGptAdsConversions::GROUP);
        SiteSetting::set(ChatGptAdsConversions::PIXEL_ID, 'X3wiXsHtetMpUTppXyHw5b', ChatGptAdsConversions::GROUP);
        app(ChatGptAdsConversions::class)->saveApiKey('test-key');

        [$link] = $this->payLink();
        $request = $this->visitor(null, [CaptureAdClickId::COOKIE => 'gclid_from_ad', CaptureAdClickId::PIXEL_OPPREF_COOKIE => 'oppref_from_ad']);
        $this->stripeFirstPayPaid($link);

        $this->assertSame('claimed', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        $user = User::query()->sole();
        $this->assertSame(1, Payment::query()->where('user_id', $user->id)->count(), 'the payment in the site\'s own record');
        $this->assertTrue(AdsPurchase::query()->where('user_id', $user->id)->where('reference', 'invoice:in_sub_pl')->exists());
        $this->assertTrue(ChatGptAdsEvent::query()->where('user_id', $user->id)->where('reference', 'invoice:in_sub_pl')->exists());
        $this->assertTrue(SavedPaymentMethod::query()->where('user_id', $user->id)->where('stripe_payment_method_id', 'pm_card_x')->exists());
        $this->assertSame('paid:pro', Cache::get('demo_history_plan_state:'.$user->id), 'the demo history was moved for the paid plan');
        $this->assertSame('gclid_from_ad', $user->fresh()->ads_click_id);

        // Run again (a reload): each is kept once.
        $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp);
        $this->assertSame(1, Payment::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, AdsPurchase::query()->where('user_id', $user->id)->count());
    }

    public function test_finish_never_trusts_a_subscription_that_is_not_the_links(): void
    {
        Log::spy();
        $starter = Plan::create([
            'slug' => 'starter', 'name' => 'Starter', 'price_cents' => 500, 'monthly_chars' => 100000, 'monthly_minutes' => 60,
            'monthly_requests' => 500, 'max_chars_per_request' => 3000, 'is_active' => true, 'stripe_price_monthly' => 'price_starter_m',
        ]);
        $paying = fn (string $cus, array $more = []): PayLink => $this->payLink(array_merge([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'touched_at' => now(), 'attempts' => 1, 'stripe_customer_id' => $cus, 'stripe_subscription_id' => 'sub_'.$cus,
            'stripe_payment_method_id' => 'pm_card_x',
        ], $more))[0];

        // A live subscription on the customer that names another link, or another customer's.
        $link = $paying('cus_a');
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub('sub_x', 'active', $link->id + 1000, 'pi_x', 'price_pro_m', 'paid', 'cus_a'),
            $this->stripeSub('sub_y', 'active', $link->id, 'pi_y', 'price_pro_m', 'paid', 'cus_someone_else'),
        ]));
        $this->assertSame(['status' => 'not_paid'], $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp));
        $this->assertSame(PayLink::PAYING, $link->fresh()->status);
        $this->assertSame(0, User::query()->count());

        // The link's own subscription, live, but for another plan: no account is made, the team refunds it.
        $mismatch = $paying('cus_b');
        $this->stripeLive($mismatch, 'cus_b', 'sub_b', 'pi_b', 'price_starter_m', 500);
        $this->assertSame(['status' => 'unclaimed'], $this->checkout()->finishFromBrowser($mismatch, $this->browser(), $this->visitorIp));
        $this->assertSame('mismatch', $mismatch->fresh()->reason);
        $this->assertSame(PayLink::UNCLAIMED, $mismatch->fresh()->status);
        $this->assertSame(0, User::query()->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link paid but no account could be made.'
            && $context === ['pay_link' => $mismatch->id, 'reason' => 'mismatch'])->once();

        // The same once the link's account exists (it waited on its plan, and the plan was changed in
        // the normal checkout meanwhile): it holds a live subscription, so it never goes on the refund
        // list. Noted once, then claimed when the plan's wait is over.
        $member = User::factory()->create(['email' => 'held@example.com', 'stripe_id' => 'cus_c']);
        $held = $paying('cus_c', ['status' => PayLink::PAID, 'paid_at' => now(), 'user_id' => $member->id, 'created_account' => true, 'email' => 'held@example.com']);
        $this->stripeLive($held, 'cus_c', 'sub_c', 'pi_c', 'price_starter_m', 500);

        $this->assertSame(['status' => 'pending'], $this->checkout()->finishFromBrowser($held, $this->browser(), $this->visitorIp));
        $this->assertSame(['status' => 'pending'], $this->checkout()->finishFromBrowser($held, $this->browser(), $this->visitorIp));
        $this->assertSame(PayLink::PAID, $held->fresh()->status);
        $this->assertSame('mismatch', $held->fresh()->reason);
        $this->assertSame('starter', app(PlanAccessService::class)->resolveActivePlanForUserId($member->id)?->slug);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link subscription is for another plan.'
            && $context['pay_link'] === $held->id)->once();

        $this->travel(PayLinkCheckout::PLAN_WAIT_MINUTES + 1)->minutes();
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($held, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame(PayLink::CLAIMED, $held->fresh()->status);
        $this->assertSame('mismatch', $held->fresh()->reason, 'still shown to the team');
        $this->assertSame(1, User::query()->count());
    }

    public function test_the_row_is_claimed_only_once_the_plan_is_on(): void
    {
        Log::spy();
        Mail::fake();
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);
        // The sync cannot read Stripe once: it catches it, and the plan stays Free.
        $this->stripe->queue('get', '/v1/customers/cus_pl', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);

        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));

        $user = User::query()->sole();
        $link->refresh();
        $this->assertSame(PayLink::PAID, $link->status);
        $this->assertSame($user->id, (int) $link->user_id);
        $this->assertSame('free', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
        $this->assertGuest();

        // The next poll: the plan is on, and the row is claimed for the same account.
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(PayLink::CLAIMED, $link->fresh()->status);
        $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp);
        app(DeferredCallbackCollection::class)->invoke();
        $subject = (string) __('ui.verify_email.mail_subject', [], 'en');
        $this->assertSame(1, Mail::sent(NewsletterMail::class, fn (NewsletterMail $mail): bool => str_contains($mail->subjectLine, $subject))->count(), 'one confirmation link');

        // The sync fails for good: the row waits, then is claimed for the billing sync to finish.
        [$second] = $this->payLink();
        $this->stripeFirstPayPaid($second, 'cus_2', 'sub_2', 'pi_2');
        $this->stripe->answer('get', '/v1/customers/cus_2', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);
        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b')));

        $this->travel(PayLinkCheckout::PLAN_WAIT_MINUTES + 1)->minutes();
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($second, $this->browser('b'), $this->visitorIp)['status']);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link paid but the plan is not on; claimed for the billing sync.'
            && $context['pay_link'] === $second->id)->once();
        $this->assertSame(0, PayLink::query()->where('status', PayLink::UNCLAIMED)->count());
    }

    public function test_an_account_whose_row_write_was_lost_is_picked_up(): void
    {
        // The INSERT and the row's user_id went through together; the free plan's write after them failed.
        $this->partialMock(PlanAccessService::class, fn ($mock) => $mock->shouldReceive('ensureFreePlanForUser')->andThrow(new RuntimeException('The free plan could not be written.')));

        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);

        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));
        $user = User::query()->sole();
        $this->assertSame($user->id, (int) $link->fresh()->user_id);
        $this->assertArrayNotHasKey('create_failures', (array) $link->fresh()->capture);

        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame($user->id, (int) $link->fresh()->user_id);
        $this->assertSame(1, User::query()->count());

        // The row's write lost altogether (user_id cleared by hand): found again by its Stripe customer.
        [$second] = $this->payLink();
        $this->stripeFirstPayPaid($second, 'cus_2', 'sub_2', 'pi_2');
        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b')));
        $made = User::query()->where('email', 'second@example.com')->sole();
        $second->forceFill(['user_id' => null, 'created_account' => false])->save();

        $result = $this->checkout()->finishFromBrowser($second, $this->browser('b'), $this->visitorIp);

        $this->assertSame('claimed', $result['status']);
        $this->assertSame($made->id, $result['user']->id);
        $second->refresh();
        $this->assertSame($made->id, (int) $second->user_id);
        $this->assertTrue($second->created_account);
        $this->assertSame(2, User::query()->count());
        $this->assertSame(0, PayLink::query()->where('status', PayLink::UNCLAIMED)->count());
    }

    public function test_a_finish_that_fails_after_the_account_exists_never_leaves_it_for_the_refund_list(): void
    {
        Log::spy();
        // A step after the account keeps throwing (with the email in its message) while the page polls.
        $this->mock(DemoHistoryImporter::class, fn ($mock) => $mock->shouldReceive('syncStorageForPlan')->andThrow(new RuntimeException('Storage failed for ali@example.com.')));
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);

        $this->assertSame('claimed', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId(User::query()->sole()->id)?->slug);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        }
        $this->assertSame(PayLink::CLAIMED, $link->fresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link finish step failed.'
            && $context['pay_link'] === $link->id && $context['step'] === 11 && ! str_contains((string) json_encode($context), 'ali@example.com'))->once();

        // A failure that escapes: the plan check itself throws, after the account was made.
        $this->partialMock(PlanAccessService::class, fn ($mock) => $mock->shouldReceive('resolveActivePlanForUserId')->andThrow(new RuntimeException('Plans could not be read.')));
        [$second] = $this->payLink();
        $this->stripeFirstPayPaid($second, 'cus_2', 'sub_2', 'pi_2');
        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b')));
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(['status' => 'pending'], $this->checkout()->finishFromBrowser($second, $this->browser('b'), $this->visitorIp));
        }
        $second->refresh();
        $this->assertSame(PayLink::PAID, $second->status);
        $this->assertNotNull($second->user_id);
        $this->assertArrayNotHasKey('create_failures', (array) $second->capture);

        // The backstop tries every few minutes: never the refund list.
        $this->travel(6)->minutes();
        foreach ([0, 5, 5] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->checkout()->sweep();
            $this->assertSame(PayLink::PAID, $second->fresh()->status);
        }
        $this->assertArrayNotHasKey('create_failures', (array) $second->fresh()->capture);

        // The plan's wait is over: claimed, with one error for the team, and the billing sync takes over.
        $this->travel(PayLinkCheckout::PLAN_WAIT_MINUTES - 15)->minutes();
        $this->checkout()->sweep();
        $this->assertSame(PayLink::CLAIMED, $second->fresh()->status);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link claimed although its finish did not complete.'
            && $context['pay_link'] === $second->id)->once();

        // The real plans back before the wait is over: claimed, with no such error.
        [$third] = $this->payLink();
        $this->stripeFirstPayPaid($third, 'cus_3', 'sub_3', 'pi_3');
        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($third, $request, $this->payInput($third, $request, ['email' => 'third@example.com']), $this->browser('c')));
        $this->app->forgetInstance(PlanAccessService::class);
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($third, $this->browser('c'), $this->visitorIp)['status']);
        Log::shouldNotHaveReceived('error', fn (string $message, array $context = []): bool => $message === 'Pay link claimed although its finish did not complete.'
            && $context['pay_link'] === $third->id);
        $this->assertSame(0, PayLink::query()->where('status', PayLink::UNCLAIMED)->count());
    }

    public function test_a_create_that_keeps_failing_is_counted_only_by_the_backstop_and_slowly(): void
    {
        Log::spy();
        $this->partialMock(MemberSignUp::class, fn ($mock) => $mock->shouldReceive('create')->andThrow(new RuntimeException('The database went away.')));
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);

        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));
        for ($i = 0; $i < 9; $i++) {
            $this->assertSame(['status' => 'pending'], $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp));
        }
        $this->assertSame(0, User::query()->count());
        $this->assertArrayNotHasKey('create_failures', (array) $link->fresh()->capture, 'the page\'s polls never count');

        $failures = function () use ($link): int {
            return (int) (((array) $link->fresh()->capture)['create_failures'] ?? 0);
        };
        $this->travel(6)->minutes();
        $seen = [];
        for ($minute = 6; $minute <= 16; $minute++) {
            if ($minute > 6) {
                $this->travel(1)->minutes();
            }
            $this->checkout()->sweep();
            $seen[$minute] = $failures();
        }
        $this->assertSame(1, $seen[6]);
        $this->assertSame(1, $seen[10]);
        $this->assertSame(2, $seen[11]);
        $this->assertSame(3, $seen[16]);
        $this->assertSame(PayLink::PAID, $link->fresh()->status, 'not 30 minutes since it was paid yet');

        $this->travel(15)->minutes();
        $this->checkout()->sweep();

        $link->refresh();
        $this->assertSame(PayLink::UNCLAIMED, $link->status);
        $this->assertSame('create_failed', $link->reason);
        $this->assertSame(0, User::query()->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link paid but no account could be made.'
            && $context === ['pay_link' => $link->id, 'reason' => 'create_failed'])->once();
    }

    public function test_an_email_lock_held_elsewhere_is_never_a_failed_create(): void
    {
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'touched_at' => now(), 'attempts' => 1, 'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_pl',
            'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $this->stripeLive($link);
        $this->travel(6)->minutes();
        // Someone else is paying with this email right now.
        $held = Cache::lock('pay-link-email:'.sha1('ali@example.com'), 120);
        $this->assertTrue($held->get());

        $before = now()->copy();
        $this->assertSame(['status' => 'pending'], $this->checkout()->finish($link, 'sweep'));
        $this->assertTrue(now()->equalTo($before), 'the backstop does not wait');
        $this->assertSame(PayLink::PAID, $link->fresh()->status);

        $this->assertSame(['status' => 'pending'], $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp));
        $this->assertGreaterThanOrEqual(7, $before->diffInSeconds(now()), 'the browser waits its few seconds');
        $this->assertSame(0, User::query()->count());
        $this->assertArrayNotHasKey('create_failures', (array) $link->fresh()->capture);

        $held->release();
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame('ali@example.com', User::query()->sole()->email);
    }

    /**
     * Another press on a link that has its customer, which the bank refuses again: its earlier
     * attempts read as cancelled, the card attached again, a new subscription declined and let go.
     *
     * @param  list<string>  $earlier
     */
    private function pressDeclinedAgain(PayLink $link, string $cus, string $sub, string $pi, array $earlier): void
    {
        $this->stripe->queue('get', '/v1/subscriptions', $this->stripeList(array_map(
            fn (string $old): array => $this->stripeSub($old, 'canceled', $link->id, 'pi_'.$old, 'price_pro_m', 'void', $cus),
            $earlier,
        )));
        $this->stripe->answer('get', '/v1/payment_methods/pm_card_x', $this->stripeCard('pm_card_x'));
        $this->stripe->answer('post', '/v1/customers/'.$cus, ['id' => $cus, 'object' => 'customer']);
        $this->stripe->answer('post', '/v1/payment_methods/pm_card_x/attach', $this->stripeCard('pm_card_x', $cus));
        $this->stripe->answer('post', '/v1/subscriptions', $this->stripeSub($sub, 'incomplete', $link->id, $pi, 'price_pro_m', 'open', $cus));
        $this->stripe->queue('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_confirmation'));
        $this->stripe->answer('post', '/v1/payment_intents/'.$pi.'/confirm', ['error' => [
            'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card was declined.',
        ]], 402);
        $this->stripe->answer('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_payment_method', 'insufficient_funds'));
        $this->stripeRetire($link, $sub, $pi, $cus);
    }

    /** The params of the first customer update sent from request number $from on. */
    private function firstCustomerUpdate(int $from = 0): array
    {
        foreach (array_slice($this->stripe->requests, $from) as $request) {
            if ($request['method'] === 'post' && $request['path'] === '/v1/customers/cus_pl') {
                return $request['params'];
            }
        }

        return [];
    }
}
