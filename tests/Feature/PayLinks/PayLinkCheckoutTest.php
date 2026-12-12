<?php

namespace Tests\Feature\PayLinks;

use App\Http\Middleware\CaptureAdClickId;
use App\Http\Middleware\CaptureReferralVisit;
use App\Mail\NewsletterMail;
use App\Models\AdsPurchase;
use App\Models\ChatGptAdsEvent;
use App\Models\MemberSource;
use App\Models\PayLink;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\ReferralCampaign;
use App\Models\SavedPaymentMethod;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\UserReferralProfile;
use App\Services\Acquisition\VisitSources;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Auth\MemberSignUp;
use App\Services\Billing\CancellationLog;
use App\Services\Billing\ChatGptAdsConversions;
use App\Services\Billing\PayLinkCheckout;
use App\Services\DemoHistoryImporter;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralService;
use App\Support\Acquisition\Channels;
use App\Support\Acquisition\Touch;
use App\Support\Auth\DeviceCookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Stripe\Event as StripeEvent;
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
        $this->assertSentInOrder(['post /v1/invoices/in_sub_old/void', 'delete /v1/subscriptions/sub_old', 'post /v1/payment_methods/pm_card_x/detach', 'post /v1/customers/cus_pl']);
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
        $this->assertSentInOrder(['post /v1/invoices/in_sub_pl/void', 'delete /v1/subscriptions/sub_pl', 'post /v1/payment_methods/pm_card_x/detach']);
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
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', 'cus_3'), $this->stripeCard('pm_extra', 'cus_3')], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_extra/detach', $this->stripeCard('pm_extra'));
        $result = $this->checkout()->pay($third->fresh(), $request, $input, $this->browser('c'));

        $this->assertSame('declined', $result['status']);
        $this->assertTrue($result['locked']);
        // Every card on the link's customer goes, not only the declined attempt's.
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_extra/detach'));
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

    public function test_the_address_decline_counter_ignores_forwarding_headers(): void
    {
        // A card tester at one address sends a new forwarding header with every press.
        $forwarded = [];
        for ($i = 1; $i <= PayLinkCheckout::IP_DECLINES_DAY; $i++) {
            [$link] = $this->payLink();
            $headers = ['CF-Connecting-IP' => '198.51.100.'.$i, 'True-Client-IP' => '198.51.101.'.$i, 'X-Real-IP' => '198.51.102.'.$i, 'X-Forwarded-For' => '192.0.2.'.$i];
            $forwarded = array_merge($forwarded, array_values($headers));
            $request = $this->visitor('203.0.113.5', [], $headers);
            $this->stripeDeclined($link, 'insufficient_funds', 'cus_'.$i, 'sub_'.$i, 'pi_'.$i);
            $this->assertSame('declined', $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['email' => 'p'.$i.'@example.com']), $this->browser('p'.$i))['status']);
        }

        // Every decline was counted on the address the request came from, none on a header's.
        $this->assertSame(PayLinkCheckout::IP_DECLINES_DAY, (int) Cache::get('pay-link-declines-ip:'.hash('sha256', '203.0.113.5')));
        foreach ($forwarded as $address) {
            $this->assertNull(Cache::get('pay-link-declines-ip:'.hash('sha256', $address)), $address);
        }

        // So the next press, with yet another header, is refused before Stripe is asked anything.
        [$next] = $this->payLink();
        $request = $this->visitor('203.0.113.5', [], ['CF-Connecting-IP' => '198.51.100.99', 'X-Forwarded-For' => '192.0.2.99']);
        $asked = count($this->stripe->requests);
        $this->assertSame(['status' => 'too_many'], $this->checkout()->pay($next, $request, $this->payInput($next, $request, ['email' => 'next@example.com']), $this->browser('n')));
        $this->assertCount($asked, $this->stripe->requests);
        $this->assertSame(PayLink::OPEN, $next->fresh()->status);
    }

    public function test_a_failure_before_the_confirm_lets_the_attempt_go(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPay($link, 'succeeded');
        $this->stripeRetire($link, 'sub_pl', 'pi_pl');
        // The new subscription's payment cannot be read: nothing was confirmed, nothing charged.
        $this->stripe->failNext('get', '/v1/payment_intents/pi_pl');
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'requires_confirmation'));

        $this->assertSame(['status' => 'error'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));

        $this->assertFalse($this->stripe->sent('post', '/v1/payment_intents/pi_pl/confirm'));
        $this->assertSentInOrder(['post /v1/invoices/in_sub_pl/void', 'delete /v1/subscriptions/sub_pl']);
        $link->refresh();
        $this->assertNull($link->stripe_subscription_id);
        $this->assertSame(0, (int) $link->declines, 'not a decline: the bank was never asked');
        $this->assertSame(PayLink::PAYING, $link->status);
        $this->assertSame(0, User::query()->count());
    }

    public function test_after_the_claim_only_the_paid_card_stays(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', 'cus_pl'), $this->stripeCard('pm_other', 'cus_pl')], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_other/detach', $this->stripeCard('pm_other'));

        $this->assertSame('claimed', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_other/detach'));
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertSame([], $this->stripe->missed);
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
        $this->assertSentInOrder(['post /v1/invoices/in_sub_pl/void', 'delete /v1/subscriptions/sub_pl']);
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
        $this->assertSentInOrder([
            'post /v1/invoices/in_sub_pl/void', 'delete /v1/subscriptions/sub_pl',
            'get /v1/payment_methods', 'post /v1/payment_methods/pm_other/detach', 'post /v1/customers/cus_pl',
        ], $before);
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

        // A failure that escapes: the plan check itself throws, after the account was made. The
        // payer came from an ad.
        $this->partialMock(PlanAccessService::class, fn ($mock) => $mock->shouldReceive('resolveActivePlanForUserId')->andThrow(new RuntimeException('Plans could not be read.')));
        [$second] = $this->payLink();
        $this->stripeFirstPayPaid($second, 'cus_2', 'sub_2', 'pi_2');
        $fromAd = $this->visitor(null, [CaptureAdClickId::COOKIE => 'gclid_from_ad']);
        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($second, $fromAd, $this->payInput($second, $fromAd, ['email' => 'second@example.com']), $this->browser('b')));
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
        // What the webhooks dropped is still done at that claim: a claimed row is never finished again.
        $made = User::query()->where('email', 'second@example.com')->sole();
        $this->assertSame(1, Payment::query()->where('user_id', $made->id)->count(), 'the payment in the site\'s own record');
        $this->assertTrue(AdsPurchase::query()->where('user_id', $made->id)->where('reference', 'invoice:in_sub_2')->exists(), 'the ad\'s sale');
        $this->assertTrue(SavedPaymentMethod::query()->where('user_id', $made->id)->where('stripe_payment_method_id', 'pm_card_x')->exists());
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($made), 'the link that confirms the address');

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

    public function test_a_second_browser_never_gets_the_first_payers_money(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser('a'))['status']);
        $captured = $link->fresh()->capture;

        // A's bank check went through at Stripe, but A's page never came back to finish.
        $this->stripeLive($link);
        $this->travel(31)->minutes();

        $other = $this->visitor('198.51.100.20');
        $this->stripe->answer('get', '/v1/payment_methods/pm_b', $this->stripeCard('pm_b'));
        $result = $this->checkout()->pay($link->fresh(), $other, $this->payInput($link, $other, ['email' => 'b@example.com', 'payment_method' => 'pm_b']), $this->browser('b'));

        $this->assertSame(['status' => 'used'], $result);
        $link->refresh();
        $this->assertSame('ali@example.com', $link->email);
        $this->assertSame($this->browser('a'), $link->session_hash);
        $this->assertEquals($captured, $link->capture);
        $this->assertSame(1, (int) $link->attempts);
        $this->assertFalse($this->stripe->sent('post', '/v1/customers/cus_pl'), 'B\'s email never reaches the customer');
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm_b/attach'));

        // The backstop makes the account for A, with A's email.
        $this->checkout()->sweep();
        $this->assertSame(PayLink::CLAIMED, $link->fresh()->status);
        $this->assertSame('ali@example.com', User::query()->sole()->email);
    }

    public function test_a_takeover_that_races_a_bank_check_cancels_nothing_paid(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser('a'))['status']);
        $before = $link->fresh()->only(['email', 'session_hash', 'status', 'attempts', 'stripe_subscription_id', 'stripe_payment_method_id']);

        // 31 quiet minutes, and B presses Pay. A's subscription still reads incomplete with its bank
        // check open, but A completes it just then: Stripe refuses the void, as the invoice is paid.
        $this->travel(31)->minutes();
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));
        $this->stripeRetire($link, 'sub_pl', 'pi_pl');
        $this->stripe->answer('post', '/v1/invoices/in_sub_pl/void', ['error' => ['type' => 'invalid_request_error', 'message' => 'You can only pass in open invoices.']], 400);
        $this->stripe->answer('get', '/v1/invoices/in_sub_pl', ['id' => 'in_sub_pl', 'object' => 'invoice', 'status' => 'paid']);
        $this->stripe->answer('get', '/v1/payment_methods/pm_b', $this->stripeCard('pm_b'));
        $other = $this->visitor('198.51.100.20');

        $result = $this->checkout()->pay($link->fresh(), $other, $this->payInput($link, $other, ['email' => 'b@example.com', 'payment_method' => 'pm_b']), $this->browser('b'));

        $this->assertSame(['status' => 'used'], $result);
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'), 'nothing paid is cancelled');
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertFalse($this->stripe->sent('get', '/v1/payment_methods'), 'A\'s cards stay');
        $this->assertFalse(CancellationLog::siteEnded('sub_pl'));
        $this->assertSame($before, $link->fresh()->only(array_keys($before)));

        // It finishes for A.
        $this->stripeLive($link);
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser('a'), $this->visitorIp)['status']);
        $this->assertSame('ali@example.com', User::query()->sole()->email);
    }

    public function test_a_failed_clean_up_never_lets_a_second_subscription_be_made_while_the_first_can_be_paid(): void
    {
        // The same browser presses Pay again with another card. Its first attempt's bank check is
        // still open (the bank's app can still approve it), and Stripe cannot list its invoices just
        // now, so it cannot be let go.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'bound_at' => now()->subMinutes(3), 'touched_at' => now()->subMinutes(3), 'attempts' => 1,
            'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_old', 'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $request = $this->visitor();
        $amount = $this->expectedCents($link);
        $this->stripeRetryPaid($link);
        $this->stripe->answer('get', '/v1/payment_intents/pi_old', $this->stripeIntent('pi_old', 'requires_action', null, 'pm_card_x', $amount));
        $this->stripe->answer('get', '/v1/invoices', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);
        $before = $link->fresh()->only(['email', 'session_hash', 'status', 'attempts', 'stripe_subscription_id', 'stripe_payment_method_id']);

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['payment_method' => 'pm2']), $this->browser());

        $this->assertSame(['status' => 'busy'], $result);
        $this->assertFalse($this->stripe->sent('post', '/v1/subscriptions'), 'no second subscription');
        $this->assertFalse($this->stripe->sent('post', '/v1/customers/cus_pl'));
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm2/attach'));
        $this->assertSame($before, $link->fresh()->only(array_keys($before)));

        // An attempt nothing can complete without our own confirm (its card was refused) goes on.
        [$second] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'second@example.com', 'session_hash' => $this->browser('b'),
            'bound_at' => now()->subMinutes(3), 'touched_at' => now()->subMinutes(3), 'attempts' => 1,
            'stripe_customer_id' => 'cus_2', 'stripe_subscription_id' => 'sub_old2', 'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $this->stripeRetryPaid($second, 'sub_old2', 'pi_old2', 'sub_2', 'pi_2', 'pm2', 'cus_2');
        $this->stripe->answer('get', '/v1/invoices', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);

        $result = $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com', 'payment_method' => 'pm2']), $this->browser('b'));

        $this->assertSame('claimed', $result['status']);
        $this->assertSame('sub_2', $second->fresh()->stripe_subscription_id);
        $this->assertSame(1, $this->stripe->count('post', '/v1/subscriptions'));
    }

    public function test_two_paid_link_subscriptions_are_claimed_on_the_older_with_both_cards_kept(): void
    {
        Log::spy();
        // The first attempt's bank check was approved late, after a second attempt was paid too.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'touched_at' => now(), 'attempts' => 2, 'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_new',
            'stripe_payment_method_id' => 'pm2',
        ]);
        $this->stripeLive($link, 'cus_pl', 'sub_new', 'pi_new');
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub('sub_new', 'active', $link->id, 'pi_new'),
            $this->stripeSub('sub_old', 'active', $link->id, 'pi_old', 'price_pro_m', 'paid', 'cus_pl', now()->subMinutes(20)->getTimestamp()),
        ], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_old', $this->stripeIntent('pi_old', 'succeeded', null, 'pm_card_x'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_new', $this->stripeIntent('pi_new', 'succeeded', null, 'pm2'));
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([
            $this->stripeCard('pm_card_x', 'cus_pl'), $this->stripeCard('pm2', 'cus_pl'), $this->stripeCard('pm_other', 'cus_pl'),
        ], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_other/detach', $this->stripeCard('pm_other'));

        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp);

        $link->refresh();
        $this->assertSame('sub_old', $link->stripe_subscription_id, 'the older one');
        $this->assertSame('two_subscriptions', $link->reason);
        // Each card that pays a live subscription stays, so neither renewal fails; any other goes.
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_other/detach'));
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm2/detach'));
        // The team is told which ones, once.
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link has two paid subscriptions.'
            && $context === ['pay_link' => $link->id, 'subscriptions' => ['sub_old', 'sub_new']])->once();
    }

    public function test_an_older_attempts_refused_payment_is_not_counted_as_a_decline(): void
    {
        // The row names its newest attempt (at the bank's check); Stripe still lists an older one
        // whose card was refused, the only incomplete one it shows.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'touched_at' => now(), 'attempts' => 2, 'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_new',
            'stripe_payment_method_id' => 'pm2',
        ]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub('sub_old', 'incomplete', $link->id, 'pi_old', 'price_pro_m', 'open', 'cus_pl', now()->subMinutes(20)->getTimestamp()),
        ], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_old', $this->stripeIntent('pi_old', 'requires_payment_method', 'card_declined'));

        $this->assertSame(['status' => 'not_paid'], $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp));

        $link->refresh();
        $this->assertSame(0, (int) $link->declines);
        $this->assertSame('sub_new', $link->stripe_subscription_id);
        $this->assertNull(Cache::get('pay-link-declines-ip:'.hash('sha256', $this->visitorIp)));
        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_sub_old/void'), 'the sweep lets it go, not the page');
    }

    public function test_the_attempts_lock_asks_stripe_first_whether_the_link_was_paid(): void
    {
        // The sixth attempt's confirm timed out after Stripe charged: its subscription is live.
        // The payer presses Pay again.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'bound_at' => now()->subMinutes(2), 'touched_at' => now()->subMinute(), 'attempts' => PayLinkCheckout::MAX_ATTEMPTS,
            'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_pl', 'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $request = $this->visitor();
        $this->stripeLive($link);
        $this->stripe->answer('post', '/v1/payment_methods/pm_card_x/detach', $this->stripeCard('pm_card_x'));

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        // Paid: finished for its payer, and the card that pays it stays.
        $this->assertSame('claimed', $result['status']);
        $this->assertSame(PayLink::CLAIMED, $link->fresh()->status);
        $this->assertFalse($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertFalse($this->stripe->sent('post', '/v1/subscriptions'));

        // Nothing paid: locked, and the cards go.
        [$unpaid] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'second@example.com', 'session_hash' => $this->browser('b'),
            'bound_at' => now()->subMinutes(2), 'touched_at' => now()->subMinute(), 'attempts' => PayLinkCheckout::MAX_ATTEMPTS,
            'stripe_customer_id' => 'cus_2', 'stripe_subscription_id' => null, 'stripe_payment_method_id' => 'pm_card_y',
        ]);
        $this->stripe->answer('get', '/v1/payment_methods/pm_card_y', $this->stripeCard('pm_card_y', 'cus_2'));
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_y', 'cus_2')], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_card_y/detach', $this->stripeCard('pm_card_y'));
        $before = count($this->stripe->requests);

        $result = $this->checkout()->pay($unpaid, $request, $this->payInput($unpaid, $request, ['email' => 'second@example.com', 'payment_method' => 'pm_card_y']), $this->browser('b'));

        $this->assertSame(['status' => 'locked'], $result);
        $unpaid->refresh();
        $this->assertSame(PayLink::LOCKED, $unpaid->status);
        $this->assertSame('attempts', $unpaid->reason);
        $this->assertSame(PayLinkCheckout::MAX_ATTEMPTS, (int) $unpaid->attempts);
        $this->assertSentInOrder(['get /v1/subscriptions', 'get /v1/payment_methods', 'post /v1/payment_methods/pm_card_y/detach'], $before);
        $this->assertFalse($this->stripe->sent('post', '/v1/subscriptions'), 'no attempt is made for this press');
        $this->assertSame([], array_values(array_filter(array_slice($this->stripe->paths(), $before), fn (string $path): bool => str_starts_with($path, 'post /v1/customers'))));
    }

    public function test_an_intent_that_succeeded_before_the_subscription_turned_active_is_paid(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPay($link, 'succeeded');
        // The payment succeeded; the subscription turns active a moment later.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));

        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));

        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'));
        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_sub_pl/void'));
        $this->assertSame(0, (int) $link->fresh()->declines);
        $this->assertSame(0, User::query()->count());

        $this->stripeLive($link);
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
    }

    public function test_a_confirm_that_times_out_leaves_the_subscription_alone(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPay($link, 'succeeded');
        // Stripe charged, but its answer never came back.
        $this->stripe->failNext('post', '/v1/payment_intents/pi_pl/confirm');

        $this->assertSame(['status' => 'pending'], $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser()));

        $link->refresh();
        $this->assertSame(PayLink::PAYING, $link->status);
        $this->assertSame('sub_pl', $link->stripe_subscription_id);
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'));
        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_sub_pl/void'));
        $this->assertFalse($this->stripe->sent('get', '/v1/invoices'));
        $this->assertSame(0, (int) $link->declines);

        $this->stripeLive($link);
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
    }

    public function test_a_paid_subscription_the_row_no_longer_names_is_found(): void
    {
        Log::spy();
        // The row's subscription id was cleared (an earlier decline); a later attempt was paid.
        [$link] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'touched_at' => now(), 'attempts' => 2, 'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => null,
            'stripe_payment_method_id' => 'pm_card_x',
        ]);
        $this->stripeLive($link, 'cus_pl', 'sub_new', 'pi_new');
        $this->travel(6)->minutes();

        $this->checkout()->fromWebhook($this->stripeEvent('invoice.paid', $this->stripeInvoice('in_sub_new', 'sub_new', 'paid', 'pi_new', 'cus_pl')));

        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertSame('webhook', $link->claimed_via);
        $this->assertSame('sub_new', $link->stripe_subscription_id);
        $this->assertSame('cus_pl', User::query()->sole()->stripe_id);

        // Paid, then cancelled (by hand in Stripe): nothing is live, the refund is owed.
        [$second] = $this->payLink([
            'status' => PayLink::PAYING, 'email' => 'second@example.com', 'session_hash' => $this->browser('b'),
            'touched_at' => now()->subMinutes(10), 'attempts' => 1, 'stripe_customer_id' => 'cus_2', 'stripe_subscription_id' => null,
        ]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_2', 'canceled', $second->id, 'pi_2', 'price_pro_m', 'paid', 'cus_2')]));

        $this->checkout()->fromWebhook($this->stripeEvent('invoice.paid', $this->stripeInvoice('in_sub_2', 'sub_2', 'paid', 'pi_2', 'cus_2')));

        $second->refresh();
        $this->assertSame(PayLink::UNCLAIMED, $second->status);
        $this->assertSame('paid_after_cancel', $second->reason);
        $this->assertSame('sub_2', $second->stripe_subscription_id, 'the team refunds the one that was paid');
        $this->assertSame(1, User::query()->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link paid but no account could be made.'
            && $context === ['pay_link' => $second->id, 'reason' => 'paid_after_cancel'])->once();
    }

    public function test_retire_never_cancels_a_paid_subscription(): void
    {
        [$link] = $this->payLink();
        $retire = fn (string $id): string => (fn (string $id): string => $this->retire($id))->call($this->checkout(), $id);

        // Live: never touched.
        $this->stripe->answer('get', '/v1/subscriptions/sub_active', $this->stripeSub('sub_active', 'active', $link->id, 'pi_a'));
        $this->assertSame('paid', $retire('sub_active'));

        // Incomplete, but its payment went through or is on its way.
        $this->stripe->answer('get', '/v1/subscriptions/sub_ok', $this->stripeSub('sub_ok', 'incomplete', $link->id, 'pi_ok'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_ok', $this->stripeIntent('pi_ok', 'succeeded'));
        $this->assertSame('paid', $retire('sub_ok'));
        $this->stripe->answer('get', '/v1/subscriptions/sub_proc', $this->stripeSub('sub_proc', 'incomplete', $link->id, 'pi_proc'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_proc', $this->stripeIntent('pi_proc', 'processing'));
        $this->assertSame('pending', $retire('sub_proc'));

        // Ended after it was paid.
        $this->stripe->answer('get', '/v1/subscriptions/sub_ended', $this->stripeSub('sub_ended', 'incomplete_expired', $link->id, 'pi_e', 'price_pro_m', 'paid'));
        $this->assertSame('paid', $retire('sub_ended'));

        // The bank check completes between the first read and the void: no open invoice is left to
        // void, and the subscription reads live again. Nothing ends, no card goes.
        $this->stripe->queue('get', '/v1/subscriptions/sub_race', $this->stripeSub('sub_race', 'incomplete', $link->id, 'pi_race'));
        $this->stripe->answer('get', '/v1/subscriptions/sub_race', $this->stripeSub('sub_race', 'active', $link->id, 'pi_race'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_race', $this->stripeIntent('pi_race', 'requires_action'));
        $this->stripe->answer('get', '/v1/invoices', $this->stripeList([], '/v1/invoices'));
        $this->assertSame('paid', $retire('sub_race'));
        $this->assertFalse(CancellationLog::siteEnded('sub_race'));

        // No open invoice, and still incomplete: not cancelled blind either; the next run tries again.
        $this->stripe->answer('get', '/v1/subscriptions/sub_blind', $this->stripeSub('sub_blind', 'incomplete', $link->id, 'pi_blind'));
        $this->stripe->answer('get', '/v1/payment_intents/pi_blind', $this->stripeIntent('pi_blind', 'requires_action'));
        $this->assertSame('failed', $retire('sub_blind'));

        foreach ($this->stripe->requests as $request) {
            $this->assertNotSame('delete', $request['method'], 'nothing was cancelled: '.$request['path']);
            $this->assertStringEndsNotWith('/void', $request['path']);
            $this->assertStringEndsNotWith('/detach', $request['path']);
        }

        // An attempt really given up is let go: void first, then cancelled, its card detached.
        $this->stripeRetire($link, 'sub_gone', 'pi_gone');
        $this->stripe->answer('get', '/v1/payment_intents/pi_gone', $this->stripeIntent('pi_gone', 'requires_payment_method', 'card_declined'));
        $this->assertSame('retired', $retire('sub_gone'));
        $this->assertTrue(CancellationLog::siteEnded('sub_gone'));
        $this->assertSentInOrder(['post /v1/invoices/in_sub_gone/void', 'delete /v1/subscriptions/sub_gone', 'post /v1/payment_methods/pm_card_x/detach']);
    }

    public function test_finish_while_the_bank_check_is_open_asks_again(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());
        // The bank window was closed before it was answered.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));

        $this->assertSame(['status' => 'requires_action', 'client_secret' => 'pi_pl_secret_test'], $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp));
        $this->assertSame(['status' => 'pending'], $this->checkout()->finish($link, 'webhook'));

        $link->refresh();
        $this->assertSame(PayLink::PAYING, $link->status);
        $this->assertNull($link->paid_at);
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'));
        $this->assertSame(0, (int) $link->declines);
    }

    public function test_the_account_takes_its_source_referral_and_device_from_the_paying_visit(): void
    {
        Mail::fake();
        ReferralCampaign::forgetCache();
        ReferralCampaign::query()->updateOrCreate(['slug' => 'default'], [
            'name' => 'Default', 'is_active' => true, 'qualification_step' => ReferralCampaign::QUALIFICATION_PAID_PLAN,
            'reward_chars' => 1000, 'visit_window_days' => 30, 'max_conversions_per_referrer_per_day' => 100,
            'max_conversions_per_referrer_total' => 10000,
        ]);
        $referrer = User::factory()->create(['email' => 'friend@example.com']);
        $code = app(ReferralService::class)->ensureProfile($referrer)->referral_code;

        $touch = Touch::fromPage(['r' => 'https://www.google.com/', 'p' => '/ar/pricing', 'q' => ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'gulf']], [])->toArray();
        $device = 'device-from-the-paying-browser-01';
        $request = $this->visitor('203.0.113.9', [
            VisitSources::COOKIE => (string) json_encode(['f' => $touch, 'l' => $touch]),
            CaptureReferralVisit::COOKIE_NAME => $code,
            DeviceCookie::NAME => $device,
        ]);
        [$link] = $this->payLink(['locale' => 'ar']);
        $this->stripeNeedsAction($link);
        $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        // The page was closed after the bank's check: the sweep makes the account, from the capture.
        $this->stripeLive($link);
        $this->travel(6)->minutes();
        $this->checkout()->sweep();

        $user = User::query()->where('email', 'ali@example.com')->sole();
        $this->assertSame('sweep', $link->fresh()->claimed_via);
        $this->assertSame('203.0.113.9', $user->registration_ip);
        $this->assertSame($device, $user->registration_device_id);
        $source = MemberSource::query()->where('user_id', $user->id)->sole();
        $this->assertSame(Channels::classify(Touch::fromStored($touch))['channel'], $source->channel);
        $this->assertSame('gulf', $source->campaign);
        $profile = UserReferralProfile::query()->where('user_id', $user->id)->sole();
        $this->assertSame($referrer->id, (int) $profile->referred_by_user_id);
        $this->assertSame('203.0.113.9', $profile->referral_source_ip);
        $this->assertSame($device, $profile->referral_source_device_id);
        $subject = (string) __('ui.verify_email.mail_subject', [], 'ar');
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('ali@example.com') && str_contains($mail->subjectLine, $subject));

        // A WhatsApp link opened with no visits on the browser: the tap in WhatsApp is the source.
        [$whatsapp] = $this->payLink(['channel' => 'whatsapp']);
        $this->stripeFirstPayPaid($whatsapp, 'cus_w', 'sub_w', 'pi_w');
        $plain = $this->visitor('203.0.113.10');
        $this->assertSame('claimed', $this->checkout()->pay($whatsapp, $plain, $this->payInput($whatsapp, $plain, ['email' => 'wa@example.com']), $this->browser('w'))['status']);
        $source = MemberSource::query()->where('user_id', User::query()->where('email', 'wa@example.com')->value('id'))->sole();
        $this->assertSame([Channels::SOCIAL, 'WhatsApp', 'pay_link'], [$source->channel, $source->detail, $source->campaign]);
    }

    public function test_the_capture_never_holds_the_token(): void
    {
        Http::fake(['bzr.openai.com/*' => Http::response(['ok' => true])]);
        SiteSetting::set(ChatGptAdsConversions::ENABLED, '1', ChatGptAdsConversions::GROUP);
        SiteSetting::set(ChatGptAdsConversions::PIXEL_ID, 'X3wiXsHtetMpUTppXyHw5b', ChatGptAdsConversions::GROUP);
        app(ChatGptAdsConversions::class)->saveApiKey('test-key');

        [$link, $token] = $this->payLink();
        $touch = Touch::fromPage(['p' => '/en/pricing', 'q' => ['utm_source' => 'chatgpt.com']], [])->toArray();
        // The Pay POST's Referer is the page itself, token and all; a forwarding header names another address.
        $request = $this->visitor(null, [
            CaptureAdClickId::PIXEL_OPPREF_COOKIE => 'oppref_from_ad',
            VisitSources::COOKIE => (string) json_encode(['f' => $touch]),
        ], ['Referer' => 'https://listen.example/en/pay/'.$token, 'CF-Connecting-IP' => '198.51.100.99']);
        $this->stripeFirstPayPaid($link);

        $this->assertSame('claimed', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        $link->refresh();
        $user = User::query()->sole();
        $this->assertStringNotContainsString($token, (string) json_encode($link->capture));
        $this->assertStringNotContainsString($token, (string) json_encode($user->fresh()->chatgpt_ads_context));
        $this->assertStringNotContainsString($token, (string) json_encode(MemberSource::query()->where('user_id', $user->id)->sole()->toArray()));
        $this->assertStringNotContainsString($token, (string) json_encode(ChatGptAdsEvent::query()->get()->toArray()));
        $this->assertSame(rtrim((string) config('app.url'), '/').'/en/pay', $link->capture['chatgpt']['source_url']);
        $this->assertSame(rtrim((string) config('app.url'), '/').'/en/pay', $user->fresh()->chatgpt_ads_context['source_url']);
        $this->assertSame($this->visitorIp, $link->capture['ip'], 'the address every guard counts, never a forwarding header');
        $this->assertSame($this->visitorIp, $user->registration_ip);
    }

    public function test_the_payers_browser_signs_in_once_and_only_into_the_account_as_finish_made_it(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());
        // Closed after the bank's check: the sweep makes the account, and signs nobody in.
        $this->stripeLive($link);
        $this->travel(6)->minutes();
        $this->checkout()->sweep();
        $this->assertGuest();
        $link->refresh();
        $user = $link->user;

        $this->assertTrue($this->checkout()->payerMaySignIn($link, $user));

        // Whoever holds the mailbox may have taken it over: a confirmed email, a Google or Apple
        // sign-in joined, another account, or a sign-in already used.
        $this->assertFalse($this->checkout()->payerMaySignIn($link, (clone $user)->forceFill(['email_verified_at' => now()])));
        $this->assertFalse($this->checkout()->payerMaySignIn($link, (clone $user)->forceFill(['google_id' => 'g-1'])));
        $this->assertFalse($this->checkout()->payerMaySignIn($link, (clone $user)->forceFill(['apple_id' => 'a-1'])));
        $this->assertFalse($this->checkout()->payerMaySignIn($link, User::factory()->create()));
        $this->assertFalse($this->checkout()->payerMaySignIn((clone $link)->forceFill(['signed_in_at' => now()]), $user));

        // The mailbox's owner reset the password: the payer's browser no longer signs in.
        $user->forceFill(['password' => Hash::make('the-mailbox-owners-own-password')])->save();
        $this->assertFalse($this->checkout()->payerMaySignIn($link->fresh(), $user->fresh()));

        // Untouched, the one sign-in is used once, within the hour.
        [$second] = $this->payLink();
        $this->stripeFirstPayPaid($second, 'cus_2', 'sub_2', 'pi_2');
        $result = $this->checkout()->pay($second, $request, $this->payInput($second, $request, ['email' => 'second@example.com']), $this->browser('b'));
        $second->refresh();
        $this->assertTrue($this->checkout()->payerMaySignIn($second, $result['user']));
        $this->checkout()->markSignedIn($second);
        $signedAt = $second->fresh()->signed_in_at;
        $this->assertNotNull($signedAt);
        $this->assertFalse($this->checkout()->payerMaySignIn($second->fresh(), $result['user']));
        $this->travel(5)->minutes();
        $this->checkout()->markSignedIn($second);
        $this->assertEquals($signedAt, $second->fresh()->signed_in_at);

        [$third] = $this->payLink();
        $this->stripeFirstPayPaid($third, 'cus_3', 'sub_3', 'pi_3');
        $made = $this->checkout()->pay($third, $request, $this->payInput($third, $request, ['email' => 'third@example.com']), $this->browser('c'))['user'];
        $this->travel(PayLinkCheckout::SIGN_IN_MINUTES + 1)->minutes();
        $this->assertFalse($this->checkout()->payerMaySignIn($third->fresh(), $made), 'an hour after the claim');
    }

    public function test_change_moves_the_address_and_ends_every_other_way_in(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);
        $user = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['user'];
        $this->stripe->answer('post', '/v1/customers/cus_pl', ['id' => 'cus_pl', 'object' => 'customer']);
        $this->actingAs($user);
        $mine = Str::random(40);
        $theirs = Str::random(40);
        foreach ([$mine, $theirs] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }
        $session = app('session')->driver();
        $session->setId($mine);
        $request->setLaravelSession($session);
        $oldPassword = $user->password;
        $oldToken = (string) $user->remember_token;

        // Not for another account, a link not claimed, or once someone else may hold the mailbox.
        $this->assertSame('closed', $this->checkout()->changeEmail($link, User::factory()->create(), 'new@example.com', $request)['status']);
        $this->assertSame('closed', $this->checkout()->changeEmail($link, (clone $user)->forceFill(['email_verified_at' => now()]), 'new@example.com', $request)['status']);
        $this->assertSame('closed', $this->checkout()->changeEmail($link, (clone $user)->forceFill(['google_id' => 'g-1']), 'new@example.com', $request)['status']);
        // Not to an address that has an account, or that another link is paying with.
        User::factory()->create(['email' => 'Taken@Example.com']);
        $this->assertSame('taken', $this->checkout()->changeEmail($link, $user, 'taken@example.com', $request)['status']);
        $this->payLink(['status' => PayLink::PAID, 'email' => 'busy@example.com', 'paid_at' => now()]);
        $this->assertSame('taken', $this->checkout()->changeEmail($link, $user, 'busy@example.com', $request)['status']);
        $this->assertSame('invalid', $this->checkout()->changeEmail($link, $user, 'not-an-email', $request)['status']);
        $this->assertSame('ali@example.com', $user->fresh()->email);

        $result = $this->checkout()->changeEmail($link, $user, 'new@example.com', $request);

        $this->assertSame(['status' => 'changed', 'email' => 'new@example.com'], $result);
        $user->refresh();
        $this->assertSame('new@example.com', $user->email);
        $this->assertNotSame($oldPassword, $user->password);
        $this->assertNotSame($oldToken, (string) $user->remember_token);
        $this->assertTrue(DB::table('sessions')->where('id', $mine)->exists(), 'this browser stays signed in');
        $this->assertFalse(DB::table('sessions')->where('id', $theirs)->exists(), 'every other session ends');
        $link->refresh();
        $this->assertSame('new@example.com', $link->email);
        $this->assertSame(1, (int) $link->email_changes);
        $this->assertSame(hash('sha256', (string) $user->password), $link->password_check);
        $this->assertSame('new@example.com', $this->stripe->last('post', '/v1/customers/cus_pl')['email'] ?? null);
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($user));

        // At most three changes.
        $link->forceFill(['email_changes' => PayLinkCheckout::MAX_EMAIL_CHANGES])->save();
        $this->assertSame('closed', $this->checkout()->changeEmail($link, $user, 'again@example.com', $request)['status']);
    }

    public function test_the_email_step_is_counted_and_hands_an_existing_account_to_sign_in(): void
    {
        User::factory()->create(['email' => 'member@example.com']);
        [$link] = $this->payLink(['billing_cycle' => 'yearly']);

        $this->assertSame('invalid', $this->checkout()->checkEmail($link, 'not-an-email')['status']);
        $this->assertSame('new', $this->checkout()->checkEmail($link, 'ali@example.com')['status']);
        $this->assertSame('existing', $this->checkout()->checkEmail($link, 'MEMBER@example.com')['status']);
        $this->assertSame(3, (int) $link->fresh()->email_checks);

        // A link's email checks are capped: guessing which addresses have accounts stops there.
        $link->forceFill(['email_checks' => PayLinkCheckout::MAX_EMAIL_CHECKS])->save();
        $this->assertSame(['status' => 'too_many'], $this->checkout()->checkEmail($link, 'someone@example.com'));
        $this->assertSame(['status' => 'used'], $this->checkout()->checkEmail($this->payLink(['status' => PayLink::CLAIMED])[0], 'x@example.com'));
        $this->assertSame(['status' => 'expired'], $this->checkout()->checkEmail($this->payLink(['expires_at' => now()->subMinute()])[0], 'x@example.com'));
        config(['listen.pay_links.enabled' => false]);
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->checkEmail($this->payLink()[0], 'x@example.com'));
        config(['listen.pay_links.enabled' => true]);

        // "Sign in to continue": the plan waits on the checkout once they have signed in. (A new
        // count: the hand-over's answer is counted against the same cap.)
        $link->forceFill(['email_checks' => 0])->save();
        $request = $this->visitor();
        $request->setLaravelSession(app('session')->driver());
        $this->assertFalse($this->checkout()->handOver($link, $request, 'nobody@example.com'));
        $this->assertNull($link->fresh()->handed_over_at);
        $this->assertTrue($this->checkout()->handOver($link, $request, 'member@example.com'));
        $this->assertSame(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'yearly']), $request->session()->get('url.intended'));
        $this->assertNotNull($link->fresh()->handed_over_at);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_the_email_cap_holds_for_pay_and_the_hand_over(): void
    {
        User::factory()->create(['email' => 'member@example.com']);
        [$link] = $this->payLink(['email_checks' => PayLinkCheckout::MAX_EMAIL_CHECKS]);
        $request = $this->visitor();
        $request->setLaravelSession(app('session')->driver());

        // Past the cap, Pay answers as the email step does, whether or not the address has an
        // account, and before any card is read.
        foreach (['member@example.com', 'guess@example.com'] as $email) {
            $result = $this->checkout()->pay($link->fresh(), $request, $this->payInput($link, $request, ['email' => $email, 'payment_method' => 'pm_bogus']), $this->browser());
            $this->assertSame(['status' => 'too_many'], $result, $email);
        }
        // "Sign in to continue" tells nobody either.
        $this->assertFalse($this->checkout()->handOver($link->fresh(), $request, 'member@example.com'));
        $this->assertNull($link->fresh()->handed_over_at);
        $this->assertNull($request->session()->get('url.intended'));
        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(PayLinkCheckout::MAX_EMAIL_CHECKS, (int) $link->fresh()->email_checks);
        $this->assertSame(0, (int) $link->fresh()->attempts);

        // Below the cap, each answer is counted: Pay's, then the hand-over's.
        $link->forceFill(['email_checks' => PayLinkCheckout::MAX_EMAIL_CHECKS - 2])->save();
        $this->assertSame(['status' => 'existing'], $this->checkout()->pay($link->fresh(), $request, $this->payInput($link, $request, ['email' => 'member@example.com']), $this->browser()));
        $this->assertSame(PayLinkCheckout::MAX_EMAIL_CHECKS - 1, (int) $link->fresh()->email_checks);
        $this->assertTrue($this->checkout()->handOver($link->fresh(), $request, 'member@example.com'));
        $this->assertSame(PayLinkCheckout::MAX_EMAIL_CHECKS, (int) $link->fresh()->email_checks);
        $this->assertFalse($this->checkout()->handOver($link->fresh(), $request, 'member@example.com'));

        // Pressing Pay again with the email the link is already being paid with is no new guess.
        [$retry] = $this->payLink(['email' => 'ali@example.com', 'email_checks' => PayLinkCheckout::MAX_EMAIL_CHECKS]);
        $this->stripeFirstPayPaid($retry);
        $this->assertSame('claimed', $this->checkout()->pay($retry, $request, $this->payInput($retry, $request, ['email' => 'ALI@example.com']), $this->browser())['status']);
    }

    public function test_the_hand_over_writes_nothing_to_a_link_that_cannot_be_paid(): void
    {
        User::factory()->create(['email' => 'member@example.com']);
        $request = $this->visitor();
        $request->setLaravelSession(app('session')->driver());

        $links = [
            'paid' => $this->payLink(['status' => PayLink::CLAIMED])[0],
            'locked' => $this->payLink(['status' => PayLink::LOCKED, 'reason' => 'declines'])[0],
            'expired' => $this->payLink(['expires_at' => now()->subMinute()])[0],
        ];
        foreach ($links as $state => $link) {
            $this->assertFalse($this->checkout()->handOver($link, $request, 'member@example.com'), $state);
        }
        config(['listen.pay_links.enabled' => false]);
        [$off] = $this->payLink();
        $this->assertFalse($this->checkout()->handOver($off, $request, 'member@example.com'), 'switched off');
        $links['off'] = $off;

        foreach ($links as $state => $link) {
            $this->assertNull($link->fresh()->handed_over_at, $state);
            $this->assertSame(0, (int) $link->fresh()->email_checks, $state);
        }
        $this->assertNull($request->session()->get('url.intended'));
    }

    /**
     * Each call was sent, in this order, from request number $from on: a call never sent fails
     * (a missing call must never pass as "earlier").
     *
     * @param  list<string>  $calls  "method path"
     */
    private function assertSentInOrder(array $calls, int $from = 0): void
    {
        $paths = array_slice($this->stripe->paths(), $from);
        $last = -1;
        foreach ($calls as $call) {
            $at = array_search($call, $paths, true);
            $this->assertIsInt($at, $call." was never sent:\n".implode("\n", $paths));
            $this->assertGreaterThan($last, $at, $call." came too early:\n".implode("\n", $paths));
            $last = $at;
        }
    }

    private function stripeEvent(string $type, array $object): StripeEvent
    {
        return StripeEvent::constructFrom(['id' => 'evt_'.Str::random(8), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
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
