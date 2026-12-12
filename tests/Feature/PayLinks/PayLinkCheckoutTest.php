<?php

namespace Tests\Feature\PayLinks;

use App\Models\PayLink;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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
